"""Run with the Open Notebook environment and the exported application path."""
import hashlib
import json
import os
import sys
from pathlib import Path
from tempfile import TemporaryDirectory
import unittest
from unittest.mock import AsyncMock, patch

os.chdir(sys.argv.pop(1))
sys.path.insert(0, os.getcwd())

from api.moodle_assistant_api import (
    CitedReviewPoint, EvidenceSelection, Request, ask, check_review_claims, passages, pdf_chunks, verify,
)
from api import moodle_assistant_retrieval as retrieval
from api.moodle_assistant_api import review_excerpt_fallback, verified_excerpt_fallback
from fastapi import HTTPException
from langchain_core.messages import AIMessage


class StudentAssistantTests(unittest.IsolatedAsyncioTestCase):
    async def test_long_pdf_without_page_map_is_available_only_as_bounded_text(self):
        from api.moodle_assistant_api import published_sources, LIMIT, UNINDEXED_PDF_LIMIT
        source = {"id": "source:weather", "asset": {"file_path": "lesson.PDF"}, "full_text": "x" * (LIMIT + 1)}
        async def catalog():
            with patch("api.moodle_assistant_api.repo_query", side_effect=[[{}], [{"source": source}]]):
                return await published_sources("notebook:test")
        entry = (await catalog())["source:weather"]
        self.assertIsNone(entry["pages"])
        self.assertTrue(entry["unindexed_pdf"])
        source["asset"]["file_path"] = "lesson.txt"
        self.assertFalse(await catalog())
        source["asset"]["file_path"] = "lesson.pdf"
        source["full_text"] = "x" * (UNINDEXED_PDF_LIMIT + 1)
        self.assertFalse(await catalog())

    async def test_faq_requires_the_answer_and_independent_verification(self):
        from api.moodle_assistant_api import check_page_answer, faq_options, UnverifiedQuestion
        question = "Must the sample always be filtered?"
        pair = question + " No, filtering is optional."
        part = dict(key="file:3", page=3, paragraph=1,
                    text="FAQ \uf0fc " + pair + " • When can the experiment begin? After calibration.")
        self.assertEqual(faq_options([part])["1"][0], pair)
        req = self.request.model_copy(update={"question": "On page 3, is filtering always required?"})
        model = AsyncMock()
        result = {"answer": "It is required.", "citations": [{"page": 3, "quote": question}]}
        with self.assertRaisesRegex(UnverifiedQuestion, "question_without_answer"):
            await check_page_answer(model, req, [part], result, [])
        model.ainvoke.assert_not_awaited()
        result["citations"][0]["quote"] = pair
        model.ainvoke.return_value = AIMessage(content='{"status":"unsupported"}')
        with self.assertRaisesRegex(UnverifiedQuestion, "unsupported"):
            await check_page_answer(model, req, [part], result, [])
        model.ainvoke.assert_awaited_once()

    def test_slide_definition_retains_agent_term_and_original_spelling_in_citation(self):
        from api.moodle_assistant_api import slide_review_choices, translated_review_output
        quote = "هوش محاسباتي، مطالعه طراحي عامل هاي هوشمند است"
        text = f"مقدمه \uf0fc{quote} مدرس: نمونه"
        parts = [dict(key="file:3", page=3, paragraph=1, text=text, locations=[(0, len(text), [1,2,3,4])])]
        choices = slide_review_choices(EvidenceSelection(parts, "fa", ((1,),)))
        output = translated_review_output('{"1":"هوش محاسباتی مطالعه اجزای هوشمند است."}', choices)
        point, = json.loads(output)["points"]
        self.assertIn("عامل", point["explanation"])
        self.assertEqual(point["citation"]["quote"], quote)
        self.assertEqual(json.loads(translated_review_output('{"1":""}', choices))["points"], [])

    def test_only_the_damaged_numbered_equation_gets_a_warning(self):
        from api.moodle_assistant_api import damaged_equation_answer
        rows = ["P = x + \ufffd", "(7.31)", "Q = a + b", "(7.32)"]
        part = dict(key="file:3", page=6, paragraph=1, text=" ".join(rows), locations=[])
        start = 0
        for i, row in enumerate(rows):
            part["locations"].append((start, start + len(row), [i, 1, 1, 2, 2]))
            start += len(row) + 1
        req = self.request.model_copy(update={"language": "en", "question": "Explain equation 7.31 on page 6"})
        result = damaged_equation_answer(req, [part])
        self.assertIn("unreadable", result["answer"])
        self.assertEqual(result["citations"][0]["quote"], "(7.31)")
        for q in ["Explain equation 7.32 on page 6", "Explain equation 7.31 on page 7",
                  "Explain figure 7.31 on page 6", "Explain equation 7.310 on page 6"]:
            self.assertIsNone(damaged_equation_answer(req.model_copy(update={"question": q}), [part]))
        for changed in [dict(part, reviewed=True), dict(part, locations=[]),
                        dict(part, text=part["text"].replace("\ufffd", "y"))]:
            self.assertIsNone(damaged_equation_answer(req, [changed]))

    def test_explicit_page_ranges_keep_other_numbers_out_of_scope(self):
        samples = {
            "Explain figure 2.119 at 20 V on pages 4–5": {4, 5},
            "صفحات ۴ تا ۶ رو توضیح بده": {4, 5, 6},
            "صفحهٔ ۵ را توضیح بده": {5},
            "اشرح الصفحات ٤ إلى ٦": {4, 5, 6},
            "اشرح المعادلة ٤٫٤٩ في الصفحة ٩٩": {99},
            "راجع صفحة رقم ١٢": {12},
            "صفحهٔ شماره ۵ را توضیح بده": {5},
            "page number 37": {37},
            "What is the 20 V condition on page 4?": {4},
            "page 4.12": set(),
            "pages 1–99999": {1, 99999},
        }
        for question, wanted in samples.items():
            with self.subTest(question=question):
                self.assertEqual(retrieval.explicit_pages(question), wanted)

    def test_outline_intent_accepts_rephrasings_without_capturing_subject_questions(self):
        from api.moodle_assistant_outline import contents_language

        for language, question in (
            ("fa", "لطفاً سرفصل‌های جزوه رو با شماره صفحه بنویس."),
            ("fa", "عنوان‌های اصلی کتاب را همراه با شمارهٔ صفحات فهرست کن."),
            ("fa", "فهرست مطالب جزوه به ترتیب صفحه"),
            ("en", "Could you list the main sections of the PDF with their page numbers?"),
            ("en", "Show me the outline of this handout in page order."),
            ("ar", "اعرض عناوين الفصول في الملف مع أرقام الصفحات."),
        ):
            with self.subTest(question=question):
                self.assertEqual(contents_language(question), language)
        for question in (
            "سرفصل‌های جزوه درباره تنظیم‌کننده زنری رو با شماره صفحه بنویس.",
            "سرفصل های فصل ۴ را بنویس.",
            "فهرست مطالب را نشان بده و شکل ۲٫۱۱۹ را توضیح بده.",
            "List the topics about biasing with page numbers.",
            "List the main sections of chapter 4 with page numbers.",
            "اعرض عناوين الفصل الرابع مع أرقام الصفحات",
        ):
            with self.subTest(question=question):
                self.assertIsNone(contents_language(question))

    async def test_contents_uses_heading_pages_instead_of_top_hits(self):
        source = self.review_source()
        for i, page in enumerate(source["pages"]):
            if i % 10 == 0:
                page["text"] = f"3.{i//10+1} MAIN TOPIC\nAND APPLICATIONS\n" + page["text"]
            else:
                page["text"] += f"\n3.{i//10+1} Main Topic {i+100}"
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch.object(retrieval, "semantic_scores", side_effect=AssertionError("search")):
            for question in ("موضوعات اصلی جزوه را به ترتیب و با شمارهٔ صفحه فهرست کن.",
                             "لطفاً سرفصل‌های جزوه رو با شماره صفحه بنویس.",
                             "List the main topics in order with page numbers.",
                             "اعرض الموضوعات الرئيسية بالترتيب مع أرقام الصفحات."):
                self.request.question = question
                response = await ask(self.request)
                self.assertEqual([c["page"] for c in response["citations"]], list(range(1, 95, 10)))
                self.assertIn("3.10 MAIN TOPIC AND APPLICATIONS", response["answer"])
                self.assertEqual(response["usage"], [])
                Request.model_validate({**self.request.model_dump(), "history": [{
                    "question": question, "answer": response["answer"],
                    "citations": [dict(c, revision=source["revision"]) for c in response["citations"]]}]})

    async def test_contents_bounds_and_discloses_overflow_and_missing_scans(self):
        source = self.review_source()
        source["pages"] = [{"number": i, "status": "readable", "text": f"1.{i} SECTION TITLE"}
                           for i in range(1, 501)]
        self.request.question = "Table of contents"
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}):
            response = await ask(self.request)
            self.assertIn("Coverage is partial", response["answer"])
            self.assertLessEqual(len(response["answer"]), 6000)
            self.assertLessEqual(len(response["citations"]), 96)
            self.assertEqual(response["citations"][0]["page"], 1)
            self.assertEqual(response["citations"][-1]["page"], 500)
            source["pages"] = [source["pages"][0], {"number": 2, "status": "unprocessed",
                                                     "reason": "ocr-required"}]
            response = await ask(self.request)
            self.assertIn("Coverage is partial", response["answer"])
            self.assertEqual(len(response["citations"]), 1)

    async def test_persian_lesson_review_spans_the_pdf_but_not_a_topic_request(self):
        pages = [{"number": i, "status": "readable", "text": f"متن درس بخش {i}"}
                 for i in range(1, 95)]
        parts = list(pdf_chunks("file:4", pages))
        question = "مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن."
        source = self.review_source()
        source["pages"] = pages
        self.request.question = question
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch.object(retrieval, "semantic_scores", return_value=list(range(len(parts)))) as search:
            found = (await passages(self.request)).parts
            self.assertEqual({(p["page"] - 1) // 20 for p in found}, set(range(5)))
            self.assertLessEqual(len(found), retrieval.MAX_RESULTS)
            self.assertLessEqual(sum(len(p["text"]) for p in found), retrieval.CONTEXT_CHARS)
            self.assertTrue(all(p in parts for p in (dict(part, key="file:4") for part in found)))
            search.assert_not_awaited()
            self.request.question = "صفحهٔ ۳۹ را خلاصه کن"
            await passages(self.request)
            search.assert_awaited_once()
            self.assertFalse(retrieval.lesson_review("خلاصه کن", "نورون چیست؟", parts))
            self.assertFalse(retrieval.lesson_review("خلاصه درس", "", parts + [dict(parts[0], key="file:5")]))
            self.assertFalse(retrieval.lesson_review("خلاصه درس درباره کانولوشن", "", parts))

    def test_review_starters_and_paraphrases_stay_in_scope(self):
        parts = [{"page": 1, "key": "file:4", "text": "درس"}]
        for question in (
            "یک خلاصه از کل جزوه بده",
            "همه فصل‌های جزوه را خلاصه کن",
            "Summarise the key ideas for a quick review.",
            "لخص أهم النقاط للمراجعة.",
        ):
            with self.subTest(question=question):
                self.assertTrue(retrieval.lesson_review(question, "", parts))
        for question in ("صفحهٔ ۳۹ را خلاصه کن", "بایاس را خلاصه کن", "Summarize bias in this document"):
            self.assertFalse(retrieval.lesson_review(question, "", parts))
        self.assertFalse(retrieval.lesson_review("خلاصه کن", "بایاس چیست؟", parts))

    def test_review_budget_reserves_evidence_for_later_pages(self):
        for lengths in ([1200] * 94, [1200] * 70 + [400] * 24):
            with self.subTest(last_page_length=lengths[-1]):
                parts = list(pdf_chunks("file:4", [
                    {"number": page, "status": "readable", "text": "x" * size}
                    for page, size in enumerate(lengths, 1)
                ]))
                found = retrieval.overview_passages(parts)
                self.assertGreaterEqual(found[-1]["page"], 84)
                self.assertLessEqual(len(found), 16)
                self.assertLessEqual(sum(len(p["text"]) for p in found), 14000)
                self.assertTrue(all(p in parts for p in found))

    async def test_review_groups_follow_printed_chapters(self):
        pages = []
        starts = (1, 4, 12)
        for number in range(1, 19):
            if number in starts:
                text = f"فصل {starts.index(number) + 1}\nعنوان بخش"
            else:
                text = f"در این صفحه، مفهوم تخصصی شماره {number} تعریف شده و مثال آن توضیح داده می‌شود."
            pages.append({"number": number, "status": "readable", "text": text})
        source = self.review_source()
        source["pages"] = pages
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}):
            selection = await passages(self.request)
        groups = [[selection.parts[i - 1]["page"] for i in ids] for ids in selection.review_groups]
        self.assertEqual(len(groups), 3)
        for group, bounds in zip(groups, [(2, 3), (5, 11), (13, 18)], strict=True):
            self.assertTrue(group and all(bounds[0] <= p <= bounds[1] for p in group), groups)

    async def test_outline_spends_its_section_quota_across_the_whole_section(self):
        pages = []
        for number in range(1, 101):
            chapter, offset = divmod(number - 1, 20)
            text = (f"فصل {chapter + 1}\nعنوان بخش" if offset == 0 else
                    f"متن شماره {number} در این بخش مفهوم جدیدی را همراه با مثال معرفی می‌کند.")
            pages.append({"number": number, "status": "readable", "text": text})
        source = self.review_source()
        source["pages"] = pages
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}):
            selection = await passages(self.request)
        groups = [[selection.parts[i - 1]["page"] for i in ids] for ids in selection.review_groups]
        self.assertEqual(len(groups), 5)
        self.assertEqual(len(selection.parts), 16)
        self.assertTrue(all(max(group) >= index * 20 + 15 for index, group in enumerate(groups)), groups)

    async def test_repeated_agenda_divides_sections_but_cannot_be_cited(self):
        pages = []
        for number in range(1, 16):
            text = "نام دوره و شماره فصل یک\n"
            if number in {1, 5, 11}:
                text += "سرفصل‌ها\nعنوان موضوع اول و موضوع دوم و سوم این درس"
            else:
                text += f"تمرین صفحه {number}، روش کار و تعریف مسئله را با مثال توضیح می‌دهد."
            pages.append({"number": number, "status": "unprocessed", "reason": "ocr-required", "text": text})
        source = self.review_source()
        source["pages"] = pages
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}):
            selection = await passages(self.request)
        groups = [[selection.parts[i - 1]["page"] for i in ids] for ids in selection.review_groups]
        self.assertEqual(len(groups), 3)
        self.assertEqual([min(g) for g in groups], [2, 6, 12])
        self.assertFalse(any(p["page"] in {1, 5, 11} for p in selection.parts))
        self.assertTrue(all(p["partial"] for p in selection.parts))

    async def test_outline_keeps_purpose_evidence_from_a_repeated_heading(self):
        pages = []
        for number in range(1, 41):
            text = f"در این صفحه یک تعریف و چند نکته درباره موضوع شماره {number} بیان شده است."
            if number in {1, 4, 25, 30, 35}:
                text = "سرفصل‌ها\nمقدمه، پیشینه، مسئولیت، ابزار و کاربردهای این درس"
            if number in {11, 12}:
                text = "بحران تحویل سامانه\n" + text
            if number == 12:
                text = ("بحران تحویل سامانه\nلزوم برنامه‌ریزی\n"
                        "پروژه‌ها از زمان و بودجه عبور کردند و نتیجه با نیاز کاربر فرق داشت.")
            pages.append({"number": number, "status": "readable", "text": text})
        source = self.review_source()
        source["pages"] = pages
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}):
            selection = await passages(self.request)
        focus = [part for part in selection.parts if part.get("review_focus")]
        self.assertEqual([part["page"] for part in focus], [12])
        self.assertIn("لزوم برنامه‌ریزی", focus[0]["text"])
        self.assertLessEqual(len(selection.parts), 16)

    async def test_review_repairs_coverage_and_returns_exact_citations(self):
        source = self.review_source()
        model = AsyncMock()
        payloads = []

        def responses(payload, **kwargs):
            context = json.loads(payload[1].content)
            if "review_points" in context:
                return self.review_audit({point["group"]: "supported" for point in context["review_points"]})
            payloads.append(context)
            if len(payloads) == 1:
                return AIMessage(content=json.dumps({
                    "answer": "مرور", "citations": [{"passage": 1, "quote": "متن شماره"}],
                }))
            points = [{
                "explanation": f"این مفهوم در قسمت شماره {index} معرفی می‌شود.",
                "citation": {"passage": ids[0], "quote": "متن شماره"},
            } for index, ids in enumerate(context["review_groups"], 1)]
            return AIMessage(content=json.dumps({"points": points}))

        model.ainvoke.side_effect = responses
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        groups = payloads[0]["review_groups"]
        self.assertEqual(len(groups), 5)
        self.assertEqual(groups, payloads[1]["review_groups"])
        self.assertEqual(payloads[0]["passages"], payloads[1]["passages"])
        self.assertGreater(max(payloads[0]["pages"].values()), 85)
        self.assertEqual(len(result["citations"]), 5)
        self.assertEqual([x["page"] for x in result["citations"]], [payloads[0]["pages"][str(g[0])] for g in groups])
        self.assertIn("گزیده", result["answer"])
        self.assertEqual(len(result["usage"]), 3)

    async def test_review_length_stops_never_release_the_unfinished_draft(self):
        source = self.review_source()
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content="unfinished", response_metadata={"finish_reason": "length"})
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model) as provision:
            response = await ask(self.request)
        self.assertGreater(provision.await_args.kwargs["max_tokens"], 3000)
        self.assertEqual(model.ainvoke.await_count, 2)
        retry = json.loads(model.ainvoke.await_args.args[0][1].content)
        self.assertTrue(retry["excerpt_options"])
        self.assertEqual(response["notice"], "verified_excerpt_only")
        self.assertEqual(response["answer"], "")
        self.assertEqual(len(response["citations"]), 5)
        for cite in response["citations"]:
            self.assertIn(cite["quote"], source["pages"][cite["page"]-1]["text"])

    async def test_rate_limit_during_audit_returns_only_original_evidence(self):
        source = self.review_source()
        model = AsyncMock()
        draft = AIMessage(content=json.dumps({"points": [{
            "explanation": "A claim that still needs checking.",
            "citation": {"passage": 1, "quote": "متن شماره"},
        }]}))
        limited = RuntimeError("sensitive provider message")
        limited.status_code = 429
        limited.code = "insufficient_quota"
        model.ainvoke.side_effect = [draft, limited]
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            response = await ask(self.request)
        self.assertEqual(response["notice"], "provider_quota")
        self.assertEqual(response["answer"], "")
        self.assertEqual(len(response["citations"]), 5)
        self.assertNotIn("sensitive", str(response))
        self.assertNotIn("claim", str(response))

    async def test_partial_review_discloses_omissions_after_retry(self):
        source = self.review_source()
        model = AsyncMock()
        draft = AIMessage(content=json.dumps({"points": [{
            "explanation": "این قسمت نخست درس را معرفی می‌کند.",
            "citation": {"passage": 1, "quote": "متن شماره"},
        }]}))
        model.ainvoke.side_effect = [
            draft, self.review_audit({1: "supported"}),
            draft, draft,
        ]
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertIn("پوشش داده نشد", result["answer"])
        self.assertIn("این قسمت نخست درس را معرفی می‌کند.", result["answer"])
        self.assertEqual(len(result["citations"]), 1)
        self.assertEqual(len(result["usage"]), 4)
        second = json.loads(model.ainvoke.await_args_list[2].args[0][1].content)
        self.assertEqual(second["missing_review_groups"], [2, 3, 4, 5])

    async def test_review_repairs_unsupported_claim_with_an_exact_quote(self):
        source = self.review_source()
        quote = "در این مثال با ورودی صفر و بایاس مثبت، خروجی از صفر متفاوت است."
        source["pages"] = [{"number": 29, "text": quote, "status": "readable"}]
        bad = "بایاس همیشه از صفر شدن خروجی نورون جلوگیری می‌کند."
        repaired = "در این مثال، با ورودی صفر و بایاس مثبت خروجی صفر نیست."
        def draft(text):
            return AIMessage(content=json.dumps({"points": [{"explanation": text,
                "citation": {"passage": 1, "quote": quote}}]}))
        model = AsyncMock()
        model.ainvoke.side_effect = [
            draft(bad), self.review_audit({1: "unsupported"}),
            draft(repaired), self.review_audit({1: "supported"}),
        ]
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertIn(repaired, result["answer"])
        self.assertNotIn(bad, result["answer"])
        self.assertEqual(len(result["usage"]), 4)
        audit = json.loads(model.ainvoke.await_args_list[1].args[0][1].content)
        repair = json.loads(model.ainvoke.await_args_list[2].args[0][1].content)
        self.assertIn(quote, json.dumps(audit, ensure_ascii=False))
        self.assertEqual(repair["review_failures"], {"1": "unsupported"})

    async def test_review_omits_a_side_topic_that_fails_both_checks(self):
        source = self.review_source()
        model = AsyncMock()
        def responses(payload, **kwargs):
            context = json.loads(payload[1].content)
            if "review_points" in context:
                return self.review_audit({point["group"]: "off_topic" if point["group"] == 2 else "supported"
                                          for point in context["review_points"]})
            return AIMessage(content=json.dumps({"points": [
                {"explanation": f"نکته آموزشی برای گروه شماره {i} در توضیحات سند.",
                 "citation": {"passage": ids[0], "quote": "متن شماره"}}
                for i, ids in enumerate(context["review_groups"], 1)]}))
        model.ainvoke.side_effect = responses
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertEqual(len(result["citations"]), 4)
        self.assertIn("پوشش داده نشد", result["answer"])
        self.assertNotIn("گروه شماره 2", result["answer"])
        self.assertEqual(len(result["usage"]), 6)

    async def test_retry_can_replace_one_rejected_point_without_regenerating_checked_points(self):
        source = self.review_source()
        model = AsyncMock()
        def responses(payload, **kwargs):
            context = json.loads(payload[1].content)
            if "review_points" in context:
                return self.review_audit({point["group"]: (
                    "incomplete" if "ناقص" in point["explanation"] else "supported"
                ) for point in context["review_points"]})
            retry = "review_failures" in context
            points = []
            for group, ids in enumerate(context["review_groups"], 1):
                if retry and group != 3:
                    continue
                text = f"در این بخش، نکته آموزشی شماره {group} با جزئیات توضیح داده شد."
                if not retry and group == 3:
                    text = "در این بخش روش محاسبه به شکل ناقص معرفی شده است."
                points.append({"explanation": text, "citation": {"passage": ids[0], "quote": "متن شماره"}})
            return AIMessage(content=json.dumps({"points": points}))
        model.ainvoke.side_effect = responses
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertEqual(len(result["citations"]), 5)
        self.assertNotIn("پوشش داده نشد", result["answer"])
        self.assertNotIn("ناقص", result["answer"])
        last_audit = json.loads(model.ainvoke.await_args_list[3].args[0][1].content)
        self.assertEqual([point["group"] for point in last_audit["review_points"]], [3])

    async def test_review_checks_mixed_claim_against_its_cited_passage_only(self):
        source = self.review_source()
        training = "هدف آموزش، تنظیم وزن و بایاس برای نزدیک کردن پیش‌بینی به مقدار مطلوب است."
        mse = "میانگین مربعات خطا با میانگین‌گیری مربع اختلاف پیش‌بینی و مقدار مطلوب محاسبه می‌شود."
        source["pages"] = [{"number": page, "text": text, "status": "readable"}
                           for page, text in [(34, training), (37, mse)]]
        mixed = training + " " + mse
        model = AsyncMock()
        counts = {"draft": 0}
        def scripted(payload, **kwargs):
            context = json.loads(payload[1].content)
            if "review_points" in context:
                point, = context["review_points"]
                self.assertEqual(point.get("cited_text"), mse)
                self.assertNotIn(training, str({k: v for k, v in point.items() if k != "explanation"}))
                status = "unsupported" if point["explanation"] == mixed else "supported"
                return self.review_audit({1: status})
            counts["draft"] += 1
            if counts["draft"] == 2:
                self.assertEqual(context["review_failures"], {"1": "unsupported"})
            return AIMessage(content=json.dumps({"points": [{"explanation": mixed if counts["draft"] == 1 else mse,
                "citation": {"passage": 2, "quote": mse}}]}))
        model.ainvoke.side_effect = scripted
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertIn(mse, result["answer"])
        self.assertNotIn(training, result["answer"])
        self.assertEqual([citation["page"] for citation in result["citations"]], [37])
        self.assertEqual(len(result["usage"]), 4)

    async def test_focus_group_rejects_a_citation_to_an_unrelated_page_before_calling_model(self):
        parts = [
            {"text": "نرم‌افزار شامل برنامه‌ها و مستندات است."},
            {"text": "تاخیر و هزینهٔ اضافی ضرورت مهندسی نرم‌افزار را نشان می‌دهد.", "review_focus": True},
        ]
        evidence = EvidenceSelection(parts, "fa", ((1, 2),))
        point = CitedReviewPoint(1, parts[0]["text"], 1, {"quote": parts[0]["text"]})
        model = AsyncMock()
        usage = []
        self.assertEqual(await check_review_claims(model, evidence, [point], usage), {1: "off_topic"})
        model.ainvoke.assert_not_awaited()
        self.assertEqual(usage, [])

    def test_focused_followup_renumbers_only_fresh_options_and_keeps_retry_intact(self):
        from api.moodle_assistant_api import focused_followup_payload
        old = "The load resistance can affect the output voltage."
        new = "Current decreases when resistance increases at a fixed voltage."
        previous = {"question": "Review", "answer": "Voltage", "citations": [
            {"key": "file:1", "revision": "a" * 40, "page": 8, "paragraph": 1, "quote": old}]}
        request = Request(notebook="notebook:book", question="ولتاژ را توضیح بده", history=[previous],
                          documents=[{"key": "file:1", "revision": "a" * 40, "kind": "prepared_pdf"}])
        options = {"3": [old, new], "4": [old]}
        parts = [dict(key="file:1", page=8, paragraph=1, text=old)] * 4
        parts[2] = dict(parts[2], text=old + " " + new)
        context = {"excerpt_options": options, "prior_cited_passages": [3, 4]}
        payload, reduced = focused_followup_payload(request, context, [], parts)
        self.assertEqual(reduced, {"3": [new]})
        self.assertNotIn(old, payload[-1].content)
        draft = '{"answer":"پاسخ","citations":[{"passage":3,"excerpt":1}]}'
        self.assertEqual(verify(draft, parts, reduced)["citations"][0]["quote"], new)
        self.assertEqual(verify(draft, parts, options)["citations"][0]["quote"], old)
        parts[2] = parts[3]
        self.assertEqual(focused_followup_payload(request, context, [], parts), ([], None))

    def test_shared_compound_suffix_does_not_match_unrelated_review_points(self):
        from api.moodle_assistant_api import followup_terms
        terms = followup_terms("تنظیم‌کنندهٔ زنری رو بیشتر توضیح بده")
        self.assertIn("زنر", terms & followup_terms("دیود زنر خاموش است"))
        self.assertFalse(terms & followup_terms("تقویت‌کننده الکترونیکی"))

    def test_followup_binds_sentences_to_their_own_excerpts(self):
        from api.moodle_assistant_api import paired_followup_output, UnverifiedQuestion
        choices = {"4": ["First source.", "Second source."]}
        parts = [dict(key="file:1", page=2, paragraph=1, text="First source. Second source.")] * 4
        for raw, expected in [('{"2":"دوم.","1":"اول."}', choices["4"]),
                              ('{"1":"","2":"دوم."}', ["Second source."])]:
            answer = verify(paired_followup_output(raw, choices), parts, choices)
            self.assertEqual([c["quote"] for c in answer["citations"]], expected)
        with self.assertRaises(UnverifiedQuestion):
            paired_followup_output('{"3":"سوم."}', choices)

    def test_followup_relation_requires_a_unique_original_excerpt(self):
        from api.moodle_assistant_api import complete_followup_relations, UnverifiedQuestion
        quote = "At the minimum resistance the voltage satisfies VL = VZ."
        parts = [dict(key="file:1", page=1, paragraph=1, text=quote, locations=[(0, len(quote), [1,2,3,4])])]
        result = {"answer": "در این حالت VL=VZ است.", "citations": [{"quote": "Voltage range."}]}
        for choices in [{}, {"1": [quote, quote]}]:
            with self.assertRaises(UnverifiedQuestion):
                complete_followup_relations(result, parts, choices)
        for _ in range(2):
            complete_followup_relations(result, parts, {"1": [quote]})
        self.assertEqual(len(result["citations"]), 2)
        self.assertEqual(result["citations"][1]["quote"], quote)
        self.assertTrue(result["citations"][1]["lineBoxes"])
        verbal = {"answer": "ولتاژ بار (VL) باید برابر با VZ باشد.", "citations": []}
        complete_followup_relations(verbal, parts, {"1": [quote]})
        self.assertEqual(verbal["citations"][0]["quote"], quote)

    def test_followup_filters_before_ranking_new_explanations(self):
        from api.moodle_assistant_api import excerpt_options
        used = {f"Current falls when the load resistance increases in circuit {n}." for n in range(3)}
        method = "Determine the minimum value by equating the two voltages."
        fragment = "The maximum working value can be found using Eq."
        tail = "(3.14) will ensure the required voltage across the load."
        long_sentence = "Only under this condition " + "the value is fixed " * 20 + "for all inputs."
        parts = [{"text": " ".join([*sorted(used), method, fragment, tail, long_sentence])}]
        focus = sorted(used)
        self.assertNotIn(method, excerpt_options(parts, [1], focus)["1"])
        self.assertEqual(excerpt_options(parts, [1], focus, fresh_prose=used), {"1": [method]})

    async def test_followup_requires_support_in_the_returned_quotes(self):
        from api.moodle_assistant_api import check_translated_followup, UnverifiedQuestion
        response = {"answer": "جریان بار همیشه ثابت است.", "citations": [{"quote": "Current varies."}]}
        model = AsyncMock()
        model.ainvoke.return_value = self.review_audit({1: "unsupported"})
        with self.assertRaisesRegex(UnverifiedQuestion, "unsupported_translation"):
            await check_translated_followup(model, response, [])
        audit = json.loads(model.ainvoke.await_args.args[0][-1].content)
        self.assertEqual(audit["review_points"][0]["cited_text"], "Current varies.")

    def test_translated_review_uses_only_offered_source_ids(self):
        from api.moodle_assistant_api import Citation, InvalidReview, translated_review_output
        choices = {"1": Citation(passage=7, quote="The voltage output falls with this load.")}
        with self.assertRaises(InvalidReview):
            translated_review_output('{"2":"یک ادعای بدون منبع"}', choices)
        for invalid in ("A response in English", "ترجمه मिश्रित", "دیود زенера", {"passage": 12}):
            result = json.loads(translated_review_output(json.dumps({"1": invalid}), choices))
            self.assertEqual(result["points"], [])
        output = translated_review_output('{"1":"در این بار ولتاژ خروجی کاهش می‌یابد."}', choices)
        self.assertEqual(json.loads(output)["points"][0]["citation"], choices["1"].model_dump())

    async def test_partial_audit_rechecks_only_undecided_groups(self):
        parts = [{"text": f"Original statement {i}."} for i in range(1, 4)]
        evidence = EvidenceSelection(parts, "en", ((1,), (2,), (3,)))
        points = [CitedReviewPoint(i, part["text"], i, {"quote": part["text"]})
                  for i, part in enumerate(parts, 1)]
        model = AsyncMock()
        model.ainvoke.side_effect = [self.review_audit({2: "unsupported", 1: "supported"}),
                                     self.review_audit({3: "incomplete"})]
        usage = []
        failures = await check_review_claims(model, evidence, points, usage)
        self.assertEqual(failures, {2: "unsupported", 3: "incomplete"})
        self.assertEqual(len(usage), 2)
        retry = json.loads(model.ainvoke.await_args.args[0][-1].content)
        self.assertEqual([p["group"] for p in retry["review_points"]], [3])

    async def test_incomplete_audit_cannot_release_an_unchecked_point(self):
        source = self.review_source()
        model = AsyncMock()
        draft = AIMessage(content=json.dumps({"points": [{
            "explanation": "این قسمت نخست درس را معرفی می‌کند.",
            "citation": {"passage": 1, "quote": "متن شماره"},
        }]}))
        model.ainvoke.side_effect = [draft, self.review_audit({}), draft, self.review_audit({})]
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertEqual(result["answer"], "")
        self.assertEqual(result["notice"], "verified_excerpt_only")
        self.assertEqual(len(result["citations"]), 5)
        for citation in result["citations"]:
            self.assertIn(citation["quote"], source["pages"][citation["page"] - 1]["text"])
        self.assertEqual(len(result["usage"]), 4)

    @staticmethod
    def review_audit(statuses):
        return AIMessage(content=json.dumps({"checks": [
            {"group": group, "status": status} for group, status in statuses.items()
        ]}))

    async def test_one_invalid_quote_does_not_discard_other_review_points(self):
        source = self.review_source()
        model = AsyncMock()
        def scripted(payload, **kwargs):
            context = json.loads(payload[1].content)
            if "review_points" in context:
                return self.review_audit({point["group"]: "supported" for point in context["review_points"]})
            retry = "review_failures" in context
            points = [{
                "explanation": f"نکته آموزشی در بخش شماره {group} توضیح داده شده است.",
                "citation": {"passage": ids[0], "quote": "نقل‌قول ساختگی" if group == 3 else "متن شماره"},
            } for group, ids in enumerate(context["review_groups"], 1) if not retry or group == 3]
            return AIMessage(content=json.dumps({"points": points}))
        model.ainvoke.side_effect = scripted
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertEqual(len(result["citations"]), 4)
        self.assertNotIn("بخش شماره 3", result["answer"])
        self.assertIn("پوشش داده نشد", result["answer"])
        retry = json.loads(model.ainvoke.await_args_list[2].args[0][1].content)
        self.assertEqual(retry["review_failures"], {"3": "invalid_citation"})

    async def test_invalid_review_quote_is_never_released(self):
        source = self.review_source()
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content=json.dumps({"points": [{
            "explanation": "این قسمت نخست درس را معرفی می‌کند.",
            "citation": {"passage": 1, "quote": "نقل‌قول ساختگی"},
        }]}))
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertEqual(result["answer"], "")
        self.assertEqual(result["notice"], "verified_excerpt_only")
        self.assertEqual(len(result["citations"]), 5)
        for citation in result["citations"]:
            self.assertIn(citation["quote"], source["pages"][citation["page"] - 1]["text"])
        self.assertEqual(len(result["usage"]), 2)

    def review_source(self):
        self.request.history = []
        self.request.question = "یک خلاصه از کل جزوه بده"
        pages = [{"number": i, "text": f"متن شماره {i} شامل یک توضیح آموزشی است.", "status": "readable"}
                 for i in range(1, 95)]
        return dict(self.source, pages=pages)

    def setUp(self):
        store = self.enterContext(TemporaryDirectory())
        self.enterContext(patch.object(retrieval, "VECTOR_STORE", Path(store) / "vectors.sqlite3"))
        self.enterContext(patch.object(retrieval, "_vectors", retrieval.OrderedDict()))
        # Tests may use the deployed export for imports. Stub the provider even if a route regresses.
        self.enterContext(patch.object(retrieval.model_manager, "get_defaults", return_value=None))
        self.enterContext(patch("api.moodle_assistant_api.provision_langchain_model",
                                side_effect=AssertionError("Unmocked chat call")))
        self.text = "باران‌سنج بارش را اندازه می‌گیرد."
        self.source = {"key": "source:weather", "revision": hashlib.sha256(self.text.encode()).hexdigest(),
                       "text": self.text}
        self.request = Request(notebook="notebook:book", question="چه وسیله‌ای؟",
                               documents=[{"key": "source:weather", "kind": "source", "revision": self.source["revision"]}],
                               history=[{"question": "باران؟", "answer": "بارش باران"}])

    async def test_legacy_upload_snapshot_is_bounded_and_preserves_coverage(self):
        from open_notebook.utils import moodle_pdf as pdf
        initial = [{"number": 1, "status": "readable", "text": "Original"},
                   {"number": 2, "status": "blank"}]
        data = b"%PDF-1.6 " + b"x"*2048
        digest = hashlib.sha256(data).hexdigest()
        with TemporaryDirectory() as parent, patch.object(pdf, "MAX_BYTES", 256), \
                patch.object(pdf, "RANGED_MAX_BYTES", len(data)):
            folder = Path(parent) / "uploads"
            folder.mkdir()
            outside = Path(parent) / "outside.pdf"
            outside.write_bytes(data)
            file = folder / "test.pdf"
            file.write_bytes(data)
            async def parse(path, identity):
                self.assertNotEqual(path, file)
                self.assertEqual(identity.hex(), digest)
                self.assertEqual(path.read_bytes(), data)
                return {"profile": pdf.PROFILE, "pages": [initial[0], dict(initial[0], number=2)]}
            with patch.object(pdf, "UPLOADS_FOLDER", folder), \
                    patch.object(pdf, "extract_verified_file", side_effect=parse) as extract:
                self.assertIs(await pdf.assistant_upload_pages(initial, str(file), digest), initial)
                self.assertFalse(extract.await_args.args[0].exists())
                self.assertIs(await pdf.assistant_upload_pages(initial, str(outside), digest), initial)
                file.write_bytes(data + b"x")
                self.assertIs(await pdf.assistant_upload_pages(initial, str(file), digest), initial)
                extract.assert_awaited_once()

    async def test_old_upload_rehydrates_only_after_revision_and_byte_checks(self):
        from open_notebook.utils import moodle_pdf as pdf
        original = b"%PDF-1.6 original test bytes"
        digest = hashlib.sha256(original).hexdigest()
        prior = "1.1 ORIGINAL TITLE"
        entries = [["readable", len(prior), {}]]
        newer = {"profile": pdf.PROFILE, "pages": [
            {"number": 1, "status": "readable", "text": "1.1 IMPROVED TITLE"}]}
        self.request.question = "Table of contents"
        with TemporaryDirectory() as folder, patch.object(pdf, "UPLOADS_FOLDER", folder), \
                patch.object(pdf, "extract", return_value=newer) as extract:
            path = Path(folder) / "original.pdf"
            path.write_bytes(original)
            for profile in ("pdfium-v2", "pdfium-v3", "pdfium-v4", "pdfium-v5", "pdfium-v6", "pdfium-v7", "pdfium-v8", "pdfium-v9", "pdfium-v10", pdf.PROFILE):
                index = {"sha256": digest, "profile": profile, "pages": entries,
                         "revision": pdf._revision(prior, digest, entries, profile)}
                source = dict(self.source, full_text=prior, id="source:weather",
                              asset={"file_path": str(path), "moodle_pdf": index})
                async def query(sql, params):
                    return [{"source": source}] if "reference" in sql else [{"id": self.request.notebook}]
                with patch("api.moodle_assistant_api.repo_query", side_effect=query):
                    self.request.documents[0].revision = index["revision"]
                    answer = await ask(self.request)
                    self.assertIn("ORIGINAL" if profile == pdf.PROFILE else "IMPROVED", answer["answer"])
                    self.assertEqual(source["full_text"], prior)
                    path.write_bytes(b"%PDF-1.6 changed")
                    self.assertIn("ORIGINAL", (await ask(self.request))["answer"])
                    path.write_bytes(original)
                    source["asset"]["file_path"] = str(path.parent.parent / "untrusted.pdf")
                    self.assertIn("ORIGINAL", (await ask(self.request))["answer"])
                    source["asset"]["file_path"] = str(path)
                    source["full_text"] = "Edited source"
                    with self.assertRaises(HTTPException) as error:
                        await ask(self.request)
                    self.assertEqual(error.exception.status_code, 409)
            self.assertEqual(extract.await_count, 1 + len(pdf.PRIOR_RANGE_PROFILES))

    async def test_cross_language_followup_carries_an_authorized_citation(self):
        quote = "The output voltage remains constant at 20 V."
        source = dict(self.source, pages=[
            {"number": n, "status": "readable",
             "text": quote if n == 4 else f"Practice exercise and circuit data {n}"}
            for n in range(1, 101)
        ])
        self.request.question = "تنظیم‌کنندهٔ زنری رو بیشتر توضیح بده"
        for spelling, revision, expected in (("زنر", self.source["revision"], True),
                                             ("زینر", self.source["revision"], True),
                                             ("زینر", "0"*64, False), ("زنر", "0"*64, False)):
            self.request.history = Request.model_validate({
                **self.request.model_dump(), "history": [
                    {"question": "خلاصه درس", "answer": f"دیود {spelling} خروجی را ثابت می‌کند.",
                     "citations": [{"key": "source:weather", "revision": revision, "page": 4,
                                    "paragraph": 1, "quote": quote}]},
                    {"question": "توضیح بده", "answer": ""},
                ],
            }).history
            with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                    patch.object(retrieval, "semantic_scores",
                                 side_effect=lambda *args: list(range(len(args[3])))):
                result = await passages(self.request)
            self.assertEqual(any(quote in part["text"] for part in result.parts), expected)
            if expected:
                model = AsyncMock()
                async def respond(payload, **_):
                    context = json.loads(payload[1].content)
                    passage = str(context["prior_cited_passages"][0])
                    self.assertIn(quote, context["excerpt_options"][passage])
                    return AIMessage(content=json.dumps({
                        "answer": "ولتاژ خروجی در ۲۰ ولت ثابت می‌ماند.",
                        "citations": [{"passage": int(passage), "excerpt": 1}],
                    }))
                model.ainvoke.side_effect = respond
                with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                        patch("api.moodle_assistant_api.provision_langchain_model", return_value=model), \
                        patch.object(retrieval, "semantic_scores",
                                     side_effect=lambda *args: list(range(len(args[3])))):
                    reply = await ask(self.request)
                self.assertEqual(reply["citations"][0]["quote"], quote)
                model.ainvoke.assert_awaited_once()

    async def test_only_selected_source_and_private_followup(self):
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content=json.dumps({
            "answer": "باران‌سنج", "citations": [{"passage": 1, "quote": "باران‌سنج"}]}))
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}) as read, \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        read.assert_awaited_once_with("notebook:book", ["source:weather"])
        context = json.loads(model.ainvoke.call_args.args[0][1].content)
        self.assertEqual(context["passages"], {"1": self.text})
        self.assertEqual(context["history"][0]["answer"], "بارش باران")
        self.assertEqual(result["citations"][0]["key"], "source:weather")

    async def test_adaptive_material_is_labeled_and_respects_source_only(self):
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content=json.dumps({
            "answer": "باران‌سنج بارش را اندازه می‌گیرد.",
            "citations": [{"passage": 1, "quote": "باران‌سنج"}],
            "supplement": [{"kind": "example", "text": "دو ظرف یکسان را در دو محل قرار دهید."}],
        }, ensure_ascii=False))
        self.request.answer_policy = "adaptive"
        self.request.language = "fa"
        self.request.question = "یک مثال دربارهٔ باران‌سنج بگو."
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
            self.assertIn("مثال فرضی", result["answer"])
            self.assertEqual(len(result["citations"]), 1)
            for restricted in (
                self.request.model_copy(update={"question": "فقط طبق جزوه توضیح بده."}),
                self.request.model_copy(update={"instructions": "Only use the handout."}),
                self.request.model_copy(update={"answer_policy": "source_only"}),
            ):
                answer = await ask(restricted)
                self.assertNotIn("مثال فرضی", answer["answer"])
                self.assertEqual(answer["citations"], result["citations"])

    def test_partial_text_and_location_mapping(self):
        pages = [
            {"number": 1, "status": "unprocessed", "reason": "ocr-required"},
            {"number": 2, "status": "unprocessed", "reason": "interrupted", "text": "lost"},
            {"number": 3, "status": "unreadable", "text": "discard"},
            {"number": 4, "status": "unprocessed", "reason": "ocr-required",
             "text": "A\n\n\nB\nC", "lineBoxes": [[4, 1, 2, 3, 4], [5, 1, 3, 3, 5]]},
        ]
        parts = list(pdf_chunks("file:4", pages))
        self.assertEqual([p["text"] for p in parts], ["A", "B C"])
        ref = verify('{"answer":"ok","citations":[{"passage":2,"quote":"B C"}]}', parts)["citations"][0]
        self.assertEqual(ref["page"], 4)
        self.assertTrue(ref["partial"])
        self.assertEqual(ref["lineBoxes"], pages[-1]["lineBoxes"])

    def test_printed_substitution_requires_unique_equation_and_context(self):
        from api.moodle_assistant_api import substitution_answer
        formula = "RX = (VA − VB)/(I) = (18 V − 3 V)/(5 mA)"
        result = "≅ 3 kΩ"
        text = f"{formula} {result} EXAMPLE 7.3"
        boxes = [(0, len(formula), [1, 10, 20, 70, 50]),
                 (len(formula)+1, len(formula)+1+len(result), [2, 10, 5, 40, 18])]
        part = dict(text=text, locations=boxes, page=8, key="file:1", paragraph=1)
        question = "Which values are substituted for RX in example 7.3 on page 8?"
        self.request.instructions = ""
        self.request.language = "en"
        self.request.question = question
        response = substitution_answer(self.request, [part])
        self.assertIn("18 V − 3 V", response["answer"])
        self.assertIn("5 mA", response["answer"])
        self.assertIn("RX ≅ 3 kΩ", response["answer"])
        self.assertEqual(len(response["citations"][0]["lineBoxes"]), 2)
        for parts in ([part, part], [dict(part, locations=[])], [dict(part, text=text.replace("3 kΩ", "x kΩ"))]):
            self.assertIsNone(substitution_answer(self.request, parts))
        for changed in (question.replace("7.3", "7.4"), question + " Use 6 mA.", question.replace("RX", "RY"),
                        question.replace("8?", "9?"), "Why " + question):
            self.request.question = changed
            self.assertIsNone(substitution_answer(self.request, [part]))
        self.request.question = question
        self.request.instructions = "Give only a hint."
        self.assertIsNone(substitution_answer(self.request, [part]))

    def test_caption_and_decimal_boundaries(self):
        from api.moodle_assistant_api import excerpt_options, exact_source_quote
        caption = "Figure 4.34 dc bias circuit with voltage feedback."
        measurement = "At −6.13 V the measurement shown in Fig. 4.34 is stable."
        text = f"{caption} {measurement}"
        choices = excerpt_options([{"text": text, "figure_match": True}], [1])["1"]
        self.assertIn(caption, choices)
        self.assertIn(measurement, choices)
        for fragment in ("34 dc bias circuit", "6.13 V", "13 V", "At −6", "Figure 4.3"):
            self.assertIsNone(exact_source_quote(fragment, text))
        self.assertIsNone(exact_source_quote("۷۵۸۰", "۰/۷۵۸۰"))
        self.assertEqual(exact_source_quote("−6.13 V", text), "−6.13 V")

    async def test_negligible_cannot_be_translated_as_comparable(self):
        from api.moodle_assistant_api import check_page_answer, UnverifiedQuestion
        text = "The change is sufficiently small compared to the reference value."
        request = self.request.model_copy(update={"question": "On page 6 in Fig. 3.2 what happens?"})
        parts = [{"page": 6, "text": text, "figure_match": True}]
        response = {"answer": "تغییر با مقدار مرجع قابل مقایسه است.", "citations": [{"page": 6, "quote": text}]}
        model = AsyncMock()
        with self.assertRaisesRegex(UnverifiedQuestion, "inverted_comparison"):
            await check_page_answer(model, request, parts, response, [])
        model.ainvoke.assert_not_awaited()

    async def test_diagram_labels_cannot_support_a_component_action(self):
        from api.moodle_assistant_api import check_page_answer, excerpt_options, UnverifiedQuestion
        labels = "Q3 Q4 0 t vo + - 8 V 0 (a) V 0 0 T 8 V Q3 Q4 4 kΩ V"
        request = self.request.model_copy(update={"question": "On page 6 in Fig. 3.2 what happens at 8 V?"})
        parts = [{"page": 6, "text": labels, "figure_match": True}]
        response = {"answer": "Q3 starts conducting.", "citations": [{"page": 6, "quote": labels}]}
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content='{"status":"supported"}')
        with self.assertRaises(UnverifiedQuestion):
            await check_page_answer(model, request, parts, response, [])
        model.ainvoke.assert_not_awaited()
        self.assertFalse(excerpt_options(parts, [1], [request.question]))

    def test_figure_prefers_the_requested_measurement_over_other_cases(self):
        from api.moodle_assistant_api import diagram_labels_only, excerpt_options, figure_numbers
        self.assertFalse(diagram_labels_only("V1 = 2 V + 3 V = 5 V and I = 1 A"))
        self.assertEqual(figure_numbers("Page 8 Figure 4.12 at −۸٫۵ V and ۱۸ V."), {"-8.5", "18"})
        action = "The output responds when the threshold reaches 8 V."
        text = ("Figure 3.2 Input response for the test with an initial supply of 18 V. "
                "The voltage on the second terminal reaches a low level at 8.5 V. " + action)
        options = excerpt_options([{"figure_match": True, "text": text}], [1],
                                  ["در صفحه ۶ شکل ۳٫۲ در ۸ ولت چه رخ می‌دهد؟"])
        self.assertIn(action, options["1"][0])

    async def test_incomplete_figure_verdict_rechecks_identical_evidence_once(self):
        from api.moodle_assistant_api import check_page_answer, UnverifiedQuestion
        request = self.request.model_copy(update={"question": "Explain Figure 4.34 on page 76."})
        quote = "The feedback path runs from collector to base."
        parts = [{"page": 76, "text": quote, "figure_match": True}]
        response = {"answer": "Collector to base.", "citations": [{"page": 76, "quote": quote}]}
        cut = AIMessage(content="supported", response_metadata={"finish_reason": "length"})
        for verdict in (AIMessage(content="supported"), cut, AIMessage(content="unsupported")):
            usage = []
            model = AsyncMock()
            model.ainvoke.side_effect = [cut, verdict]
            check = check_page_answer(model, request, parts, response, usage)
            if verdict is not cut and verdict.content == "supported":
                await check
            else:
                with self.assertRaises(UnverifiedQuestion):
                    await check
            first, second = model.ainvoke.await_args_list
            self.assertEqual(first.args, second.args)
            self.assertGreater(second.kwargs["max_tokens"], first.kwargs["max_tokens"])
            self.assertEqual(len(usage), 2)

    async def test_table_priority_preserves_physical_page_and_full_id(self):
        parts = [{"page": 2, "text": "جدول :۲ داده"} for _ in range(50)]
        parts += [{"page": 17, "text": "جدول ۲.۱ مورد دیگر"},
                  {"page": 17, "text": "در جدول ۲ توضیح دادیم"},
                  {"page": 17, "text": "جدول ۲۰ مورد دیگر"}]
        target = {"page": 17, "text": "متن جدول :2 مقدار", "locations": [(4, 17, [])]}
        with patch.object(retrieval, "semantic_scores", return_value=list(range(54, 0, -1))):
            ranked = await retrieval.rank_passages("notebook:test", "جدول شماره ۲ صفحه ۱۷", "", parts + [target])
        self.assertIs(ranked[0], target)
        self.assertEqual(len(ranked), retrieval.MAX_RESULTS)
        self.assertEqual(retrieval.table_priority("Table 2.1", parts, set()), [50])
        self.assertEqual(retrieval.table_priority("الجدول رقم ٢", [target], set()), [0])
        self.assertEqual(retrieval.table_priority("table 2", [target], {18}), [])

    async def test_fused_heading_survives_conflicting_semantic_ranking(self):
        parts = [{"text": f"متن شماره {i}"} for i in range(60)]
        target = {"text": "تستتورينگ"}
        with patch.object(retrieval, "semantic_scores", return_value=list(range(60, -1, -1))):
            ranked = await retrieval.rank_passages("notebook:test", "تست تورینگ", "", parts + [target])
        self.assertIn(target, ranked)
        self.assertEqual(len(ranked), retrieval.MAX_RESULTS)

    async def test_missing_and_replaced_material(self):
        for rows in ({}, {"source:weather": {**self.source, "revision": "0"*64}}):
            with patch("api.moodle_assistant_api.published_sources", return_value=rows), self.assertRaises(HTTPException):
                await passages(self.request)

    async def test_retries_validation_with_same_passages(self):
        model = AsyncMock()
        model.ainvoke.side_effect = [
            AIMessage(content='{"answer":"unsupported","citations":[{"passage":1,"quote":"bad quote"}]}',
                      usage_metadata={"input_tokens": 130, "output_tokens": 14, "total_tokens": 144}),
            AIMessage(content='{"answer":"باران‌سنج","citations":[{"passage":1,"quote":"باران‌سنج"}]}',
                      response_metadata={"token_usage": {"prompt_tokens": 138, "completion_tokens": 24}}),
        ]
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            outcome = await ask(self.request)
        first, retry = [json.loads(c.args[0][1].content) for c in model.ainvoke.await_args_list]
        self.assertEqual(first["passages"], retry["passages"])
        self.assertIn("format_retry", retry)
        self.assertEqual(outcome["answer"], "باران‌سنج")
        self.assertEqual(outcome["usage"], [{"kind": "chat", "input": 130, "output": 14},
                                            {"kind": "chat", "input": 138, "output": 24}])

    async def test_nonnumeric_page_answer_must_cite_the_requested_page(self):
        from api.moodle_assistant_api import check_page_answer, UnverifiedQuestion

        request = self.request.model_copy(update={"question": "What does the circuit do on page 4?"})
        parts = [{"page": 4, "text": "The circuit limits the output."},
                 {"page": 5, "text": "The circuit filters noise."}]
        response = {"answer": "It filters noise.", "citations": [{"page": 5, "quote": parts[1]["text"]}]}
        model = AsyncMock()
        with self.assertRaisesRegex(UnverifiedQuestion, "missing_page_citation"):
            await check_page_answer(model, request, parts, response, [])
        with self.assertRaisesRegex(UnverifiedQuestion, "missing_page_citation"):
            await check_page_answer(model, request, parts[1:], response, [])
        response["citations"] = [{"page": 4, "quote": parts[0]["text"]}]
        response["answer"] = "It limits the output."
        await check_page_answer(model, request, parts, response, [])
        model.ainvoke.assert_not_awaited()

    async def test_page_answer_is_retried_when_two_examples_are_conflated(self):
        quote = "In Fig. 2.119, Z2 will turn on when the input reaches 20 V."
        different = "In Fig. 2.115 the fixed output is 20 V for input from 23.67 V to 36.87 V."
        self.source["pages"] = [{"number": 4, "status": "readable", "text": different + "\n\n" + quote}]
        self.request.question = "در صفحه ۴، در ۲۰ ولت چه رخ می‌دهد؟"
        model = AsyncMock()
        seen = []
        async def answer(payload, **_):
            context = json.loads(payload[1].content)
            if "requested_page_passages" in context:
                self.assertEqual(context["requested_page_passages"], [different, quote])
                seen.append(context["answer"])
                return AIMessage(content=json.dumps({"status": "ambiguous" if len(seen) == 1 else "supported"}))
            if "answer_review" in context:
                return AIMessage(content=json.dumps({
                    "answer": "در ورودی ۲۰ ولت، Z2 روشن می‌شود.", "citations": [{"passage": 2, "quote": quote}]}))
            return AIMessage(content=json.dumps({
                "answer": "در ۲۰ ولت روشن نمی‌شود.", "citations": [{"passage": 1, "quote": different}]}))
        model.ainvoke.side_effect = answer
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertIn("Z2 روشن", result["answer"])
        self.assertEqual(result["citations"][0]["quote"], quote)
        self.assertEqual(len(result["usage"]), 4)

    async def test_explicit_figure_uses_the_matching_case_on_the_requested_page(self):
        target = "In Fig. 2.119, Z2 will turn on when the input reaches 20 V."
        wrong_case = "In Fig. 2.115, the output is fixed at 20 V when the input reaches 23.67 V."
        self.source["pages"] = [{"number": 4, "status": "readable", "text": wrong_case + "\n\n" + target},
                                {"number": 5, "status": "readable", "text": target}]
        self.request.question = "در صفحهٔ ۴، در شکل ۲٫۱۱۹ چه اتفاقی می‌افتد؟"
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}):
            evidence = await passages(self.request)
        self.assertEqual([(p["page"], p["text"]) for p in evidence.parts], [(4, target)])

    async def test_figure_retains_cross_page_continuation_with_its_own_page(self):
        target = "Fig. 3.12 shows a switch with a very small"
        next_line = "series resistance as in Fig. 3.12(a)."
        self.source["pages"] = [{"number": 8, "status": "readable", "text": target},
                                {"number": 9, "status": "readable", "text": next_line}]
        self.request.question = "What happens in figure 3.12 on page 8?"
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}):
            evidence = await passages(self.request)
        self.assertEqual([(p["page"], p["text"]) for p in evidence.parts], [(8, target), (9, next_line)])

    async def test_unfinished_figure_quote_includes_verified_continuation_once(self):
        from api.moodle_assistant_api import check_page_answer, complete_figure_citations
        start = "Figure 5.2 shows a loop with a small"
        end = "resistance compared with the connected load."
        part = dict(key="file:3", page=6, paragraph=1, text=start, figure_match=True)
        continuation = dict(key="file:3", page=7, paragraph=1, text=end, continuation=True)
        refs = [dict(key="file:3", page=6, paragraph=1, quote=start)]
        for other in (dict(continuation, key="file:4"), dict(continuation, page=8)):
            complete_figure_citations([part, other], refs, 5)
            self.assertEqual(len(refs), 1)
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content='{"status":"supported"}')
        req = self.request.model_copy(update={"question": "Explain Fig. 5.2 on page 6"})
        await check_page_answer(model, req, [part, continuation],
                                {"answer": "The resistance is relatively small.", "citations": refs}, [])
        self.assertEqual(json.loads(model.ainvoke.await_args.args[0][1].content)["citations"], [start, end])
        complete_figure_citations([part, continuation], refs, 5)
        self.assertEqual([c["page"] for c in refs], [6, 7])

    async def test_figure_answer_must_cite_the_component_and_its_action(self):
        condition = "The input and output duplicate each other until the input reaches 20 V."
        event = "Z2 will then turn on."
        evidence = f"Figure 2.119. {condition} {event}"
        self.source["pages"] = [{"number": 4, "status": "readable", "text": evidence}]
        self.request.question = "در صفحه ۴، شکل ۲٫۱۱۹، در ۲۰ ولت چه رخ می‌دهد؟"
        model = AsyncMock()

        async def answer(payload, **_):
            context = json.loads(payload[1].content)
            if "requested_page_passages" in context:
                self.assertEqual(context["citations"], [f"{condition} {event}"])
                return AIMessage(content='{"status":"supported"}')
            citation = {"passage": 1, "quote": condition}
            if "answer_review" in context:
                options = context["excerpt_options"]["1"]
                citation = {"passage": 1, "excerpt": options.index(f"{condition} {event}") + 1}
            return AIMessage(content=json.dumps({"answer": "در ورودی ۲۰ ولت، Z2 روشن می‌شود.",
                                                 "citations": [citation]}))

        model.ainvoke.side_effect = answer
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertEqual([cite["quote"] for cite in result["citations"]], [f"{condition} {event}"])
        self.assertEqual(len(result["usage"]), 3)

    async def test_figure_retry_checks_adjacent_evidence_even_when_model_repeats_short_quote(self):
        condition = "The input increases until the threshold of 8 V."
        event = "D3 starts conducting."
        self.source["pages"] = [{"number": 7, "status": "readable",
                                 "text": f"Figure 5.12. {condition} {event}"}]
        self.request.question = "On page 7, what happens at 8 V in Fig. 5.12?"
        draft = AIMessage(content=json.dumps({"answer": "At 8 V, D3 conducts.",
                                              "citations": [{"passage": 1, "quote": condition}]}))
        model = AsyncMock()
        model.ainvoke.side_effect = [draft, draft, AIMessage(content='{"status":"supported"}')]
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertIn("D3 conducts", result["answer"])
        self.assertEqual(result["citations"][0]["quote"], condition + " " + event)
        self.assertEqual(model.ainvoke.await_count, 3)

    def test_intermediate_chunk_does_not_continue_on_the_next_page(self):
        from api.moodle_assistant_api import complete_figure_citations, chunks
        paragraph = "A" * 1250 + " The interrupted sentence belongs to the rest of the same paragraph."
        parts = list(chunks("file:3", paragraph, page=7))
        self.assertTrue(parts[0]["continues_in_paragraph"])
        parts[0]["figure_match"] = True
        parts.append(dict(key="file:3", page=8, paragraph=1, continuation=True,
                          text="a different region of operation on the following page."))
        refs = [dict(key="file:3", page=7, paragraph=1, quote=parts[0]["text"][-42:])]
        complete_figure_citations(parts, refs, 5)
        self.assertEqual(len(refs), 1)

    async def test_wrong_figure_case_requires_unique_same_paragraph_evidence(self):
        from api.moodle_assistant_api import check_page_answer, UnverifiedQuestion
        lead = "At 1 V the input and output are the same."
        condition = "The output follows the input until it reaches 8 V."
        action = "D3 starts conducting while D4 is in a"
        parts = [dict(key="file:3", page=7, paragraph=1, figure_match=True, text=lead),
                 dict(key="file:3", page=7, paragraph=1, figure_match=True, text=f"{condition} {action}"),
                 dict(key="file:3", page=8, paragraph=1, continuation=True, text="region with a very low resistance.")]
        self.request.question = "What happens at 8 V on page 7 in figure 3.14?"
        draft = json.dumps({"answer": "At 8 V D3 conducts and D4 has low resistance.",
                            "citations": [{"passage": 1, "quote": lead}]})
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content='{"status":"supported"}')
        for other in (dict(parts[1], key="file:4"), dict(parts[1], paragraph=2)):
            with self.assertRaises(UnverifiedQuestion):
                await check_page_answer(model, self.request, [parts[0], other, parts[2]], verify(draft, parts), [])
        competing = dict(parts[1], text=f"{condition} D4 starts conducting while D3 is in a")
        with self.assertRaises(UnverifiedQuestion):
            await check_page_answer(model, self.request, [*parts, competing], verify(draft, parts), [])
        model.ainvoke.assert_not_awaited()
        result = verify(draft, parts)
        await check_page_answer(model, self.request, parts, result, [])
        self.assertEqual(result["citations"][0]["quote"], parts[1]["text"])
        self.assertEqual(len(result["citations"]), 2)
        model.ainvoke.assert_awaited_once()

    async def test_overlapping_figure_sentences_keep_the_threshold_and_continuation(self):
        from api.moodle_assistant_api import check_page_answer
        lead = "The initial reading is 1 V."
        condition = "The output follows the input until it reaches 8 V."
        action = "D3 starts conducting while D4 is in a"
        continuation = "region with a very low resistance."
        parts = [dict(key="file:3", page=7, paragraph=1, figure_match=True,
                      text=f"{lead} {condition} {action}"),
                 dict(key="file:3", page=8, paragraph=1, continuation=True, text=continuation)]
        self.request.question = "What happens at 8 V on page 7 in figure 3.14?"
        result = verify(json.dumps({"answer": "At 8 V D3 conducts and D4 has low resistance.",
                                   "citations": [{"passage": 1, "quote": f"{lead} {condition}"}]}), parts)
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content='{"status":"supported"}')
        await check_page_answer(model, self.request, parts, result, [], retry=True)
        self.assertEqual([r["quote"] for r in result["citations"]], [f"{condition} {action}", continuation])
        self.assertIn(continuation, model.ainvoke.await_args.args[0][-1].content)

    async def test_figure_format_recovery_uses_verified_excerpt_ids(self):
        quote = "In Fig. 3.14, D3 conducts above the threshold of 8 V."
        self.source["pages"] = [{"number": 7, "status": "readable", "text": quote}]
        self.request.question = "What happens at 8 V on page 7 in figure 3.14?"
        for reply, verdict, expected in [
            ("EVIDENCE 1.1\nD3 conducts above 8 V.", "supported", True),
            ("EVIDENCE 1.1\nD3 conducts below 8 V.", "unsupported", False),
            ("EVIDENCE 1.9\nD3 conducts above 8 V.", "supported", False),
        ]:
            model = AsyncMock()
            async def answer(payload, **_):
                context = json.loads(payload[1].content)
                if "requested_page_passages" in context:
                    self.assertIn("D3 conducts", context["citations"][0])
                    self.assertGreaterEqual(_["max_tokens"], 1000)
                    return AIMessage(content=verdict)
                if "evidence_choices" in context:
                    return AIMessage(content=reply)
                return AIMessage(content='{"answer":"broken')
            model.ainvoke.side_effect = answer
            with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                    patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
                result = await ask(self.request)
            self.assertEqual(bool(result["answer"]), expected)
            if expected:
                self.assertEqual(result["answer"], "D3 conducts above 8 V.")
                self.assertIn(result["citations"][0]["quote"], quote)
                self.assertEqual(len(result["usage"]), 3)

    async def test_prepared_pdf_requires_exact_notebook_source_and_revision(self):
        from api.moodle_assistant_api import PdfStatusRequest, pdf_status
        document = {"key": "file:42", "kind": "prepared_pdf", "revision": "a" * 40}
        request = Request(notebook="notebook:book", question="What unit is mentioned?", documents=[document])
        page = {"number": 170, "status": "readable", "text": "The grade of this device is measured in volts."}
        allowed = ("notebook:book", "file:42", "a" * 40)

        def checkpoint(notebook, key, revision, status_only=False):
            return (True if status_only else {"pages": [page]}) if (notebook, key, revision) == allowed else None

        with patch("api.moodle_assistant_api.attachment_checkpoint", side_effect=checkpoint):
            result = await passages(request)
            self.assertEqual([(p["page"], p["text"]) for p in result.parts], [(170, page["text"])])
            status = await pdf_status(PdfStatusRequest(notebook=request.notebook, documents=[document]))
            self.assertEqual(status["ready"], [document["key"]])
            for update in ({"notebook": "notebook:other"}, {"documents": [
                    request.documents[0].model_copy(update={"revision": "b" * 40})]}):
                with self.assertRaises(HTTPException) as error:
                    await passages(request.model_copy(update=update))
                self.assertEqual(error.exception.status_code, 409)

    async def test_sparse_lesson_pages_use_visual_order_and_skip_footers(self):
        source = self.review_source()
        source["pages"] = [
            {"number": n, "status": "readable", "text": f"Footer\n{label}\n{title}",
             "lineBoxes": [[1, 50, 20, 120, 35], [2, 45, 815, 135, 835], [3, 35, 766, 155, 790]]}
            for n, label, title in [(1, "Lesson 1", "Wave motion"), (2, "Lesson 2", "Resonance")]
        ]
        self.request.question = "Table of contents"
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}):
            outline = await ask(self.request)
        self.assertEqual([ref["quote"] for ref in outline["citations"]], ["Wave motion", "Resonance"])
        self.assertTrue(all(ref["lineBoxes"][0][0] == 3 for ref in outline["citations"]))

    async def test_reviewed_scan_headings_keep_physical_order_and_original_manifest(self):
        reviewed = [{"page": 2, "text": "1.2 REVERSE BIAS"}, {"page": 2, "text": "1.3 BREAKDOWN"}]
        document = {"key": "file:42", "kind": "prepared_pdf", "revision": "a" * 40, "reviewed": reviewed}
        request = Request(notebook="notebook:book", question="Table of contents", documents=[document])
        pages = [{"number": 1, "status": "readable", "text": "1.1 FORWARD BIAS"},
                 {"number": 2, "status": "unprocessed", "reason": "ocr-required"},
                 {"number": 3, "status": "readable", "text": "1.4 APPLICATIONS"}]
        with patch("api.moodle_assistant_api.attachment_checkpoint", return_value={"pages": pages}):
            outline = await ask(request)
            self.assertEqual([r["page"] for r in outline["citations"]], [1, 2, 2, 3])
            self.assertEqual([r["paragraph"] for r in outline["citations"] if r.get("reviewed")], [1, 2])
            self.assertIn("Coverage is partial", outline["answer"])
            request.question = "What is reverse bias?"
            evidence = await passages(request)
            self.assertEqual([p["page"] for p in evidence.parts], [1, 2, 2, 3])
            self.assertNotIn("text", pages[1])
            request.documents[0].reviewed.clear()
            request.question = "Table of contents"
            self.assertEqual([r["page"] for r in (await ask(request))["citations"]], [1, 3])

    async def test_scan_requires_review_before_excerpts_are_used(self):
        document = {"key": "file:42", "kind": "prepared_pdf", "revision": "a" * 40}
        request = Request(notebook="notebook:book", question="What unit is mentioned?", documents=[document])
        page = {"number": 2, "status": "unprocessed", "reason": "ocr-required"}
        with patch("api.moodle_assistant_api.attachment_checkpoint", return_value={"pages": [page]}):
            missing = await ask(request)
            self.assertEqual(missing["notice"], "scan_needs_review")
            self.assertFalse(missing["citations"])
            self.assertFalse(missing["usage"])
            request = Request.model_validate({**request.model_dump(), "documents": [
                {**document, "reviewed": [{"page": 2, "text": "The original says the unit is volts."}]}]})
            evidence = await passages(request)
            result = verify('{"answer":"Volts","citations":[{"passage":1,"quote":"unit is volts"}]}', evidence.parts)
            self.assertEqual(result["citations"], [{"key": "file:42", "page": 2, "paragraph": 1,
                "quote": "unit is volts", "reviewed": True, "partial": True}])

    async def test_multisource_review_samples_each_readable_document(self):
        digest = "d" * 40
        docs = [
            {"key": f"file:{n}", "kind": "prepared_pdf", "revision": digest} for n in (1, 2, 3)
        ]
        request = Request(notebook="notebook:book", question="مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن.",
                          documents=docs)
        def cache(_, key, revision):
            return {"pages": [{"number": 1, "status": "unprocessed", "reason": "ocr-required"}]} if key == "file:3" else {
                "pages": [{"number": 1, "status": "readable", "text": "Overview of " + key}]}
        with patch("api.moodle_assistant_api.attachment_checkpoint", side_effect=cache):
            evidence = await passages(request)
        self.assertTrue(evidence.missing_sources)
        self.assertEqual(len(evidence.review_groups), 2)
        self.assertEqual([p["key"] for p in evidence.parts], ["file:1", "file:2"])

    async def test_large_cross_language_search_preserves_an_otherwise_skipped_passage(self):
        parts = [{"key": "file:1", "page": (i // 3) + 1, "text": f"Laboratory example {i}"}
                 for i in range(1300)]
        missed = next(i for i in range(1300) if i not in retrieval.shortlist([0] * 1300))
        target = parts[missed]
        target["text"] = "The inductive sample uses a tungsten wire."
        async def semantic(book, question, previous, values, usage):
            self.assertLessEqual(len(values), retrieval.MAX_CANDIDATES)
            return [1 if target["text"] in group else 0 for group in values]
        with patch.object(retrieval, "semantic_scores", side_effect=semantic):
            picked = await retrieval.rank_passages("notebook:test", "سیم نمونه از چیست؟", "", parts)
        self.assertIn(target, picked)

    def test_followup_keeps_the_matched_quote_when_points_share_a_passage(self):
        quotes = ["Temperature increases as the air warms.", "A barometer measures atmospheric pressure."]
        part = dict(key="source:weather", page=1, paragraph=1, text=" ".join(quotes))
        refs = [dict(key=part["key"], page=1, paragraph=1, revision=self.source["revision"],
                     quote=q) for q in quotes]
        request = Request(notebook="notebook:book", question="Explain pressure",
                          documents=self.request.documents, history=[dict(question="Review",
                          answer="1. Temperature\n2. Pressure", citations=refs)])
        result = verified_excerpt_fallback(request, [part])
        self.assertEqual([c["quote"] for c in result["citations"]], [quotes[1]])
        request.history[0].citations[1].revision = "f" * 40
        self.assertIsNone(verified_excerpt_fallback(request, [part]))

    def test_stopped_json_can_still_contain_an_unfinished_answer(self):
        from api.moodle_assistant_api import UnverifiedQuestion
        part = dict(key="source:book", page=1, paragraph=1, text="The device remains on.")
        draft = {"answer": "مقاومت بار باید در محدوده مشخصی باشد تا مطمئن شود زنری در حالت",
                 "citations": [{"passage": 1, "quote": part["text"]}]}
        with self.assertRaisesRegex(UnverifiedQuestion, "unfinished_answer"):
            verify(json.dumps(draft), [part])
        draft["answer"] += " روشن باقی می‌ماند"
        self.assertEqual(verify(json.dumps(draft), [part])["answer"], draft["answer"])

    def test_review_prefers_explanations_to_longer_anecdotes(self):
        examples = [
            ("It was on the morning of that day that the team finally presented the first working prototype.",
             "The pressure doubles because the volume halves."),
            ("در همان روز گروه پژوهش برای اولین بار نمونه آزمایشی دستگاه را در آزمایشگاه دانشگاه معرفی کرد.",
             "فشار دو برابر می‌شود زیرا حجم نصف می‌شود."),
        ]
        for anecdote, explanation in examples:
            part = dict(key="source:gas", page=1, paragraph=1, text=anecdote + " " + explanation)
            result = review_excerpt_fallback(EvidenceSelection([part], "fa", ((1,),)))
            self.assertEqual(result["citations"][0]["quote"], explanation)

    def test_review_avoids_partial_equations_and_diagram_labels(self):
        quote = "A loss of pressure reduces the boiling point of water."
        text = ("A B C D E F G H Figure 1.2 Nodes of the diagram showing each element. "
                "The calculation uses the formula in Eq. (3.4) and the samples in Fig. 2. "
                + quote)
        part = dict(key="source:weather", page=1, paragraph=1, text=text)
        result = review_excerpt_fallback(EvidenceSelection([part], "en", ((1,),)))
        self.assertEqual(result["citations"][0]["quote"], quote)

    async def test_failed_answer_still_exposes_an_attested_followup_excerpt(self):
        quote = "The galvanometer measures current."
        self.source["text"] = quote
        request = Request(notebook="notebook:book", question="گالوانومتر را بیشتر توضیح بده.",
                          documents=self.request.documents, history=[{"question": "خلاصه", "answer": "گالوانومتر",
                          "citations": [{"key": "source:weather", "revision": self.source["revision"],
                                         "page": 0, "paragraph": 1, "quote": quote}]}])
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content="No parsable model response.")
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(request)
        self.assertEqual(result["notice"], "verified_excerpt_only")
        self.assertEqual(result["answer"], "")
        self.assertEqual(result["citations"][0]["quote"], quote)
        self.assertEqual(len(result["usage"]), 2)

    async def test_mixed_scan_range_keeps_readable_answer_and_names_unread_page(self):
        quote = "A thermistor changes resistance with temperature."
        source = dict(self.source, pages=[
            {"number": 1, "status": "readable", "text": "Other unrelated content."},
            {"number": 2, "status": "readable", "text": quote},
            {"number": 3, "status": "unprocessed", "reason": "ocr-required"},
        ])
        model = AsyncMock()
        model.ainvoke.return_value = AIMessage(content=json.dumps({
            "answer": quote, "citations": [{"passage": 1, "quote": quote}]}))
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            for language, question, warning in [
                ("en", "Explain pages 2–3", "scan"),
                ("fa", "صفحات ۲ تا ۳ را توضیح بده", "اسکن"),
                ("ar", "اشرح الصفحات ٢ إلى ٣", "مسح"),
            ]:
                self.request.question = question
                self.request.language = language
                response = await ask(self.request)
                self.assertIn(quote, response["answer"])
                self.assertIn(warning, response["answer"])
                self.assertIn("3", response["answer"])
                self.assertEqual([c["page"] for c in response["citations"]], [2])
                context = json.loads(model.ainvoke.await_args.args[0][-1].content)
                self.assertEqual(context["unreadable_scan_pages"], [3])
        self.assertEqual(model.ainvoke.await_count, 3)

    async def test_unreviewed_scan_page_inside_searchable_pdf_returns_scan_notice(self):
        source = dict(self.source, pages=[
            {"number": 1, "status": "readable", "text": "The input voltage measures 10 volts."},
            {"number": 2, "status": "unprocessed", "reason": "ocr-required"},
        ])
        self.request.question = "What is the input voltage on page 2?"
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch.object(retrieval, "semantic_scores", side_effect=AssertionError("unexpected embedding")), \
                patch("api.moodle_assistant_api.provision_langchain_model",
                      side_effect=AssertionError("unexpected generation")):
            response = await ask(self.request)
        self.assertEqual(response, {"answer": "", "citations": [], "notice": "scan_needs_review", "usage": []})

    async def test_provider_timeout_can_show_checked_excerpts_for_the_requested_scan_page(self):
        quote = "Forward bias gives the junction low resistance."
        document = {"key": "file:42", "kind": "prepared_pdf", "revision": "a" * 40,
                    "reviewed": [{"page": 2, "text": quote}]}
        request = Request(notebook="notebook:book", question="What is the junction resistance on page 2?",
                          documents=[document])
        page = {"number": 2, "status": "unprocessed", "reason": "ocr-required"}
        model = AsyncMock()
        model.ainvoke.side_effect = TimeoutError
        with patch("api.moodle_assistant_api.attachment_checkpoint", return_value={"pages": [page]}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(request)
            with self.assertRaises(HTTPException) as error:
                await ask(request.model_copy(update={"question": "What is the battery voltage on page 2?"}))
            self.assertEqual(error.exception.status_code, 504)
            calls = model.ainvoke.await_count
            missing = await ask(request.model_copy(update={"question": "What is the junction resistance on page 3?"}))
            self.assertEqual(missing, {"answer": "", "citations": [], "notice": "page_outside_pdf", "usage": []})
            self.assertEqual(model.ainvoke.await_count, calls)
        self.assertEqual(result["notice"], "verified_excerpt_only")
        self.assertEqual(result["answer"], "")
        self.assertEqual([p["quote"] for p in result["citations"]], [quote])
        self.assertTrue(result["citations"][0]["reviewed"])

    async def test_invalid_quote_can_recover_with_a_verified_excerpt(self):
        quote = "A stable regulator maintains the output within its operating range."
        self.source["text"] = quote
        model = AsyncMock()
        async def answer(payload):
            context = json.loads(payload[1].content)
            if "excerpt_options" in context:
                self.assertEqual(context["excerpt_options"], {"1": [quote]})
                return AIMessage(content='{"answer":"The output is stable within that range.",'
                                         '"citations":[{"passage":1,"excerpt":1}]}')
            return AIMessage(content='{"answer":"Stable output.","citations":[{"passage":1,"quote":"bad"}]}')
        model.ainvoke.side_effect = answer
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": self.source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertEqual(result["citations"][0]["quote"], quote)
        self.assertEqual(model.ainvoke.await_count, 2)

    def test_citations_checked_before_release(self):
        parts = [{"text": self.text, "key": "source:weather", "paragraph": 1, "page": 0}]
        for ref in ({"passage": 1, "quote": "اختراع"}, {"passage": 2, "quote": "بارش"},
                    {"passage": 1, "excerpt": 1}):
            with self.assertRaises(ValueError):
                verify(json.dumps({"answer": "test", "citations": [ref]}), parts)
        self.assertEqual(verify('{"answer":"unsupported","citations":[]}', parts)["answer"], "")

    async def test_semantic_paraphrase_and_reused_passage_vectors(self):
        lesson = [{"text": f"تمرین رسم شکل شمارهٔ {i}", "key": "file:1", "paragraph": i, "page": 0}
                  for i in range(24)]
        target = {"text": "آغاز شیفت صبح با ناقوس مسی اعلام می‌شود.", "key": "file:2", "paragraph": 27, "page": 3}
        model = AsyncMock()
        model.config = {}
        model.model_name = "test"

        def fake_embedding(texts):
            return [[1., 0.] if text == target["text"] or "نوبت" in text else [0., 1.] for text in texts]

        model.aembed.side_effect = fake_embedding
        defaults = type("Defaults", (), {"default_embedding_model": "model:test"})()
        notebook = "notebook:test-semantic"
        with patch.object(retrieval.model_manager, "get_defaults", return_value=defaults), \
                patch.object(retrieval.model_manager, "get_model", return_value=model):
            result = await retrieval.rank_passages(notebook, "نشانه شروع نوبت کاری چیست؟", "", lesson + [target])
            retrieval._vectors.clear()  # Simulate another worker with only the persistent cache.
            again = await retrieval.rank_passages(notebook, "نوبت اول چطور اعلام می‌شد؟", "", lesson + [target])
        self.assertEqual(result[0], target)
        self.assertEqual(again[0], target)
        self.assertEqual(model.aembed.await_count, 3)
        self.assertEqual(model.aembed.await_args.args[0], ["نوبت اول چطور اعلام می‌شد؟"])

    async def test_fallback_matches_persian_digit_and_spelling_variants(self):
        lesson = [{"text": f"فرم پیگیری شماره {i}"} for i in range(30, 55)]
        target = {"text": "ويژگي آزمايش شماره ۲۲"}
        with patch.object(retrieval, "semantic_scores", side_effect=TimeoutError):
            result = await retrieval.rank_passages("notebook:test", "ویژگی آزمایش 22", "", lesson + [target])
        self.assertEqual(result[0], target)
        self.assertLessEqual(len(result), retrieval.MAX_RESULTS)

    async def test_short_context_uses_all_passages_without_embedding(self):
        parts = [{"text": "مقدمه"}, {"text": "نتیجه"}]
        with patch.object(retrieval, "semantic_scores") as embed:
            self.assertEqual(await retrieval.rank_passages("notebook:test", "نتیجه؟", "", parts), parts)
        embed.assert_not_awaited()


if __name__ == "__main__":
    unittest.main()
