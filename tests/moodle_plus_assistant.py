"""Run with the Open Notebook environment and the exported application path."""
import hashlib
import json
import os
import sys
import unittest
from unittest.mock import AsyncMock, patch

os.chdir(sys.argv.pop(1))
sys.path.insert(0, os.getcwd())

from api.moodle_assistant_api import (
    CitedReviewPoint, EvidenceSelection, Request, ask, check_review_claims, passages, pdf_chunks, verify,
)
from api import moodle_assistant_retrieval as retrieval
from fastapi import HTTPException
from langchain_core.messages import AIMessage


class StudentAssistantTests(unittest.IsolatedAsyncioTestCase):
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

    async def test_partial_review_discloses_omissions_after_retry(self):
        source = self.review_source()
        model = AsyncMock()
        draft = AIMessage(content=json.dumps({"points": [{
            "explanation": "این قسمت نخست درس را معرفی می‌کند.",
            "citation": {"passage": 1, "quote": "متن شماره"},
        }]}))
        model.ainvoke.side_effect = [
            draft, self.review_audit({1: "supported"}),
            draft,
        ]
        with patch("api.moodle_assistant_api.published_sources", return_value={"source:weather": source}), \
                patch("api.moodle_assistant_api.provision_langchain_model", return_value=model):
            result = await ask(self.request)
        self.assertIn("پوشش داده نشد", result["answer"])
        self.assertIn("این قسمت نخست درس را معرفی می‌کند.", result["answer"])
        self.assertEqual(len(result["citations"]), 1)
        self.assertEqual(len(result["usage"]), 3)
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
        self.assertEqual(len(result["usage"]), 4)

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
        self.assertEqual(result["citations"], [])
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
        self.assertEqual(result["citations"], [])
        self.assertEqual(len(result["usage"]), 2)

    def review_source(self):
        self.request.history = []
        self.request.question = "یک خلاصه از کل جزوه بده"
        pages = [{"number": i, "text": f"متن شماره {i} شامل یک توضیح آموزشی است.", "status": "readable"}
                 for i in range(1, 95)]
        return dict(self.source, pages=pages)

    def setUp(self):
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

    async def test_cross_language_followup_carries_an_authorized_citation(self):
        quote = "The output voltage remains constant at 20 V."
        source = dict(self.source, pages=[
            {"number": n, "status": "readable",
             "text": quote if n == 4 else f"Practice exercise and circuit data {n}"}
            for n in range(1, 101)
        ])
        self.request.question = "تنظیم‌کنندهٔ زنری رو بیشتر توضیح بده"
        for revision, expected in ((self.source["revision"], True), ("0"*64, False)):
            self.request.history = Request.model_validate({
                **self.request.model_dump(), "history": [
                    {"question": "خلاصه درس", "answer": "تنظیم‌کننده زنری خروجی را ثابت می‌کند.",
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

    def test_citations_checked_before_release(self):
        parts = [{"text": self.text, "key": "source:weather", "paragraph": 1, "page": 0}]
        for ref in ({"passage": 1, "quote": "اختراع"}, {"passage": 2, "quote": "بارش"}):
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
