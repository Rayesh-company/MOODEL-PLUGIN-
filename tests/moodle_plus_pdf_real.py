"""Benchmark the exact electronics attachment against the previous and current workers."""
import argparse
import asyncio
import base64
import collections
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import time
from tempfile import TemporaryDirectory
from unittest.mock import AsyncMock, patch

parser = argparse.ArgumentParser(description=__doc__)
parser.add_argument("export", type=Path)
parser.add_argument("baseline", type=Path)
parser.add_argument("--pdf", type=Path, help="Local copy of the exact incident PDF")
args = parser.parse_args()
build = args.export.resolve()
baseline = args.baseline.resolve()
local_pdf = args.pdf.resolve() if args.pdf else None
sys.path.insert(0, str(build))
# Locked after checking the equation and its highlighted area on the rendered PDF.
equations = json.loads((Path(__file__).resolve().parent / "fixtures" / "electronics-equations.json").read_text("utf8"))
os.chdir(build)

from api import moodle_assistant_api as assistant
from api import moodle_assistant_retrieval as retrieval
from langchain_core.messages import AIMessage
from open_notebook.utils import moodle_pdf

digest = "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
file = local_pdf.read_bytes() if local_pdf else subprocess.check_output([
    "docker", "exec", "moodleplus-entry-web", "cat",
    f"/var/www/moodledata/filedir/{digest[:2]}/{digest[2:4]}/{digest}",
])
anchor = "The input and output will continue to duplicate each other until vi reaches 20 V."
if hashlib.sha1(file).hexdigest() != digest:
    parser.error("PDF does not match the SHA-1 of the original incident attachment")


def metrics(pages):
    texts = [p.get("text", "") for p in pages]
    return {
        "page_count": len(pages),
        "status": dict(collections.Counter(p["status"] for p in pages)),
        "pages_with_text": sum(bool(t) for t in texts),
        "pages_with_locations": sum(bool(p.get("lineBoxes")) for p in pages),
        "pages_with_control_characters": sum(bool(re.search(r"[\x00-\x08\x0b\x0c\x0e-\x1f]", t)) for t in texts),
        "total_chars": sum(map(len, texts)),
        "missing_symbol_markers": sum(t.count("\ufffd") for t in texts),
        "fraction_separators": sum(t.count(")/(") for t in texts),
    }


async def main():
    before = time.perf_counter()
    _, *old = [json.loads(line) for line in subprocess.check_output(
        [sys.executable, "-B", str(baseline)], input=file).splitlines()]
    old_ms = (time.perf_counter() - before) * 1000
    before = time.perf_counter()
    prepared = await moodle_pdf.extract(file)
    new_ms = (time.perf_counter() - before) * 1000
    before = time.perf_counter()
    assert await moodle_pdf.extract(file) == prepared
    warm_ms = (time.perf_counter() - before) * 1000
    pages = prepared["pages"]
    assert len(equations) == 19
    for number, equation, bounds in equations:
        page = pages[number - 1]
        lines = page["text"].splitlines()
        assert lines.count(equation) == 1, (number, equation)
        line = lines.index(equation) + 1
        assert any(n == line and all(abs(x-y) <= 10 for x, y in zip(coords, bounds))
                   for n, *coords in page["lineBoxes"]), (number, line, bounds)
    assert not any(re.search(r"=\s*=", p["text"]) for p in pages)

    # These manually reviewed graphs and circuits are paths, not embedded bitmaps.
    vector_pages = {28, 32, 35, 43, 44, 45, 55, 61, 76, 77, 78, 84, 85, 92, 93, 95, 100}
    for number in vector_pages:
        page = pages[number-1]
        assert page["status"] == "unprocessed" and page["reason"] == "ocr-required"
        chunks = list(assistant.pdf_chunks("file:137", [page]))
        assert chunks and all(c["partial"] and c["locations"] for c in chunks)
    assert all(pages[n-1]["status"] == "readable" for n in (1, 9, 54, 73, 79))
    focused = assistant.figure_focus("در صفحه ۷۶ شکل ۴٫۳۴ را توضیح بده",
                                     list(assistant.pdf_chunks("file:137", pages)))
    assert focused and all(p["partial"] for p in focused if p["page"] == 76)
    assert any("Figure 4.34" in p["text"] for p in focused)
    choices = assistant.excerpt_options(focused, range(1, len(focused)+1), ["صفحه ۷۶ شکل ۴٫۳۴"])
    quotes = [quote for options in choices.values() for quote in options]
    assert "Figure 4.34 dc bias circuit with voltage feedback." in quotes
    assert any("from collector to base" in quote for quote in quotes)
    assert not any(quote.startswith("34 dc") for quote in quotes)

    question = "در صفحه ۴، در مدار شکل ۲٫۱۱۹، وقتی ورودی به ۲۰ ولت می‌رسد چه اتفاقی می‌افتد؟"
    parts = assistant.figure_focus(question, list(assistant.pdf_chunks("file:137", pages)))
    options = assistant.excerpt_options(parts, range(1, len(parts)+1), [question])
    assert not any("Z1 Z2 0 t" in q for group in options.values() for q in group)
    assert any("Z2 will then" in group[0] and anchor in group[0] for group in options.values())
    assert any("region of conduction" in group[0] for group in options.values())
    outage = assistant.verified_excerpt_fallback(assistant.Request(
        notebook="notebook:benchmark", question=question,
        documents=[dict(key="file:137", kind="pdf", revision=digest)]), parts)
    assert [ref["page"] for ref in outage["citations"]] == [4, 5]
    assert anchor in outage["citations"][0]["quote"] and "Z2 will then" in outage["citations"][0]["quote"]
    assert "region of conduction" in outage["citations"][1]["quote"]

    # Values and operators transcribed from the rendered page, independent of both workers.
    p4 = " ".join(pages[3]["text"].split())
    gold = ["vo = vi when vi = 10 V.", "at the instant vi = 10 V.", anchor,
            "Z2 will then “turn on” (as a Zener diode)"]
    old_p4 = " ".join(old[3]["text"].split())
    assert all(value in p4 for value in gold)
    # Check printed signs and units where the embedded font uses control
    # codes, including ASCII tab, carriage return and newline.
    p59 = " ".join(pages[58]["text"].split())
    for phrase in ("47.08 μA", "12 V − (2.35 mA)(2.2 kΩ)", "0.7 V − 6.83 V", "−6.13 V"):
        assert phrase in p59, phrase
    assert "IC′RC" in pages[75]["text"]
    assert "β" in pages[33]["text"]
    assert "5τ" in pages[20]["text"]
    for phrase in ("(VCC − VBE)/(RB)", "(12 V − 0.7 V)/(240 kΩ)"):
        assert phrase in p59, phrase
    assert "(20 V)/(8 mA)" in pages[85]["text"]
    assert "(10 V)/(8 mA)" in pages[1]["text"]
    assert "(RLVi)/(RL + R)" in " ".join(pages[0]["text"].split())
    assert metrics(pages)["pages_with_control_characters"] == 0
    assert len(pages) == 100 and all(moodle_pdf.usable_page(p) for p in pages)
    assert all(p.get("lineBoxes") for p in pages)
    assert len(p4) > 400
    assert [p["number"] for p in pages if "\ufffd" in p.get("text", "")] == [99]
    assert pages[98]["status"] == "unprocessed"  # Printed equation 4.49 lacks an opening parenthesis.
    assert "(ICsat)/(βdc)" in pages[92]["text"]
    assert "(3.11 V)/(1.2 kΩ)" in pages[74]["text"]
    for page in pages:
        assert all(1 <= box[0] <= len(page["text"].splitlines()) for box in page["lineBoxes"])
    eq_line = next(i for i, line in enumerate(pages[58]["text"].splitlines(), 1) if "(240 kΩ)" in line)
    assert any(n == eq_line and x <= 2840 and y <= 5185 and right >= 4070 and top >= 5380
               for n, x, y, right, top in pages[58]["lineBoxes"])
    # Both rendered comparison tables in Example 4.5, including their separate units.
    rows = pages[66]["text"].splitlines()
    starts = [i for i, line in enumerate(rows) if line == "β IB (μA) IC (mA) VCE (V)"]
    assert [rows[i+1:i+3] for i in starts] == [
        ["50 47.08 2.35 6.83", "100 47.08 4.71 1.64"],
        ["50 40.1 2.01 13.97", "100 36.3 3.63 9.11"],
    ]
    selected, groups = assistant.outline_review(pages, list(assistant.pdf_chunks("file:137", pages)))
    recovery = assistant.review_excerpt_fallback(assistant.EvidenceSelection(selected, "fa", groups))
    excerpts = recovery["citations"]
    assert len(excerpts) == 5 and not recovery["answer"]
    assert "Zener" in excerpts[0]["quote"] and "load resistance" in excerpts[0]["quote"]
    assert "collector current is 200 times the magnitude of the base current" in excerpts[1]["quote"]
    assert "impedance-matching" in excerpts[2]["quote"]
    for entry in excerpts:
        assert entry["lineBoxes"] and not entry["quote"].endswith(("Eq.", "Fig."))
        assert entry["quote"] in " ".join(pages[entry["page"]-1]["text"].split())

    # Verify a legacy index still validates and a changed index cannot validate.
    legacy_text = old[0]["text"]
    legacy_index = {"sha256": hashlib.sha256(file).hexdigest(),
                    "pages": [[old[0]["status"], len(legacy_text), {}]]}
    legacy_index["revision"] = moodle_pdf._revision(legacy_text, legacy_index["sha256"],
                                                   legacy_index["pages"], moodle_pdf.LEGACY_PROFILE)
    for profile in ("pdfium-v2", "pdfium-v3", "pdfium-v4", "pdfium-v5", "pdfium-v6", "pdfium-v7", "pdfium-v8", "pdfium-v9", "pdfium-v10"):
        prior = dict(legacy_index, profile=profile, revision=moodle_pdf._revision(
            legacy_text, legacy_index["sha256"], legacy_index["pages"], profile))
        assert moodle_pdf.source_pages(legacy_text, prior)[0]["text"] == legacy_text
    assert moodle_pdf.PROFILE == "pdfium-v11"
    try:
        moodle_pdf.source_pages(legacy_text + " altered", legacy_index)
    except ValueError:
        pass
    else:
        raise AssertionError("Tampered legacy source validated")

    # Recreate an older direct upload from the prior worker, preserving
    # both the historical extraction and the Moodle publication revision.
    with TemporaryDirectory() as uploads, patch.object(moodle_pdf, "UPLOADS_FOLDER", uploads):
        path = Path(uploads) / "original.pdf"
        path.write_bytes(file)
        previous = moodle_pdf.indexed_extraction(
            moodle_pdf.ExtractionOutput(identified_type="application/pdf", source_type="file"),
            {"pages": old}, hashlib.sha256(file).hexdigest())
        index = previous.metadata["moodle_pdf"]
        index["profile"] = "pdfium-v4"
        index["revision"] = moodle_pdf._revision(previous.content, index["sha256"],
                                                 json.loads(index["pages"]), index["profile"])
        source = {"id": "source:original", "full_text": previous.content,
                  "asset": {"file_path": str(path), "moodle_pdf": index}}
        query = assistant.Request(notebook="notebook:original", question="Table of contents",
                                  documents=[dict(key=source["id"], kind="source", revision=index["revision"])])
        with patch.object(assistant, "repo_query", side_effect=[[{"id": query.notebook}], [{"source": source}]]):
            upgraded = await assistant.passages(query)
        assert len(upgraded.contents["citations"]) == 31
        assert "(12 V − 0.7 V)/(240 kΩ)" not in source["full_text"]
        prior_pages = moodle_pdf.source_pages(previous.content, index)
        assert await moodle_pdf.assistant_upload_pages(prior_pages, str(path), index["sha256"]) == pages
        assert index["profile"] == "pdfium-v4"
        assert "(12 V − 0.7 V)/(240 kΩ)" not in prior_pages[58]["text"]

    history = [{
        "question": "مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن.",
        "answer": "در مدار زنر، خروجی ورودی را دنبال می‌کند.",
        "citations": [{"key": "file:137", "revision": digest, "page": 4, "paragraph": 1, "quote": anchor}],
    }]
    request = assistant.Request(notebook="notebook:benchmark", history=history,
        documents=[dict(key="file:137", kind="pdf", revision=digest, data=base64.b64encode(file).decode())],
        question="تنظیم‌کنندهٔ زنری رو بیشتر توضیح بده")

    contents = await assistant.ask(request.model_copy(update={
        "question": "موضوعات اصلی جزوه را به ترتیب و با شمارهٔ صفحه فهرست کن."}))
    references = contents["citations"]
    assert [r["page"] for r in references] == [
        1, 2, 5, 8, 14, 23, 23, 24, 24, 26, 30, 31, 38, 39, 41, 45, 47, 49, 51, 54,
        54, 55, 57, 64, 68, 76, 79, 85, 91, 96, 99]
    assert [m[1] for r in references if (m := re.match(r"^(\d+\.\d+) ", r["quote"]))] == [
        f"{chapter}.{section}" for chapter, start, end in [(2, 11, 13), (3, 1, 12), (4, 1, 11)]
        for section in range(start, end + 1)]
    assert all(r.get("lineBoxes") and r["quote"] in " ".join(pages[r["page"]-1]["text"].split())
               and r["quote"] in contents["answer"] for r in references)
    # Transcribed from 26 rendered crops. Include the running title for the partial first
    # section and every continuation line, so a truncated heading fails even if its ID matches.
    titles = "\n".join(r["quote"] for r in references if re.match(r"^\d+\.\d+ ", r["quote"]))
    assert hashlib.sha256(titles.encode()).hexdigest() == "ddd54d109d1f6c56434e2c8cdaa635c4e86c5f6d489fcbd2c7ab1f13a2774ede"
    assert not contents["usage"]
    with patch.object(assistant, "provision_langchain_model") as chat, patch.object(retrieval, "semantic_scores") as embed:
        for language, question, warning in [
                ("fa", "رابطهٔ ۴٫۴۹ در صفحهٔ ۹۹ را توضیح بده.", "خوانا نیست"),
                ("en", "Explain Eq. (4.49) on page 99.", "unreadable"),
                ("ar", "اشرح المعادلة ٤٫٤٩ في الصفحة ٩٩", "غير مقروء")]:
            guarded = await assistant.ask(request.model_copy(update={
                "language": language, "question": question, "history": []}))
            assert warning in guarded["answer"] and not guarded["usage"], guarded
            ref, = guarded["citations"]
            assert ref["page"] == 99 and ref["quote"].startswith("(4.49) The resulting equation")
            assert ref.get("lineBoxes") and "\ufffd" not in ref["quote"] and ref["quote"].endswith("VBE.")
        chat.assert_not_called()
        embed.assert_not_called()
    rejected_model = AsyncMock()
    rejected_model.ainvoke.return_value = AIMessage(content="A review without citations.")
    with patch.object(assistant, "provision_langchain_model", return_value=rejected_model):
        failed_review = await assistant.ask(request.model_copy(update={
            "question": "مهم‌ترین نکته‌های درس را برای مرور کوتاه خلاصه کن.", "history": [],
        }))
    assert failed_review["notice"] == "verified_excerpt_only" and not failed_review["answer"]
    assert failed_review["citations"] == excerpts
    for question in ("لطفاً سرفصل‌های جزوه رو با شماره صفحه بنویس.",
                     "Could you list the main sections of the PDF with their page numbers?",
                     "اعرض عناوين الفصول في الملف مع أرقام الصفحات."):
        outline = await assistant.ask(request.model_copy(update={"question": question}))
        assert outline["citations"] == references and not outline["usage"]

    async def adverse(notebook, question, previous, texts, usage):
        return list(range(len(texts)))

    with patch.object(retrieval, "semantic_scores", side_effect=adverse):
        evidence = await assistant.passages(request)
    assert any(anchor in p["text"] for p in evidence.parts)
    fallback = assistant.verified_excerpt_fallback(request, evidence.parts)
    assert [(c["page"], c["quote"]) for c in fallback["citations"]] == [(4, anchor)]
    assert 5 in [p["page"] for p in evidence.parts], "The continuation page must be in context"
    model = AsyncMock()

    async def use_numbered_evidence(messages):
        context = json.loads(messages[-1].content)
        for index in context["prior_cited_passages"]:
            for number, quote in enumerate(context["excerpt_options"].get(str(index), []), 1):
                if anchor in quote:
                    return AIMessage(content=json.dumps({
                        "answer": "تا ورودی به ۲۰ ولت برسد، خروجی ورودی را دنبال می‌کند.",
                        "citations": [{"passage": index, "excerpt": number}],
                    }))
        raise AssertionError("The cited 20 V condition was absent from the first request")

    model.ainvoke.side_effect = use_numbered_evidence
    with patch.object(retrieval, "semantic_scores", side_effect=adverse), \
            patch.object(assistant, "provision_langchain_model", return_value=model):
        followup = await assistant.ask(request)
    model.ainvoke.assert_awaited_once()
    assert followup["citations"][0]["page"] == 4 and followup["citations"][0]["lineBoxes"]
    print(json.dumps({"pdf_sha1": digest, "contents_citations": len(references), "baseline": metrics(old), "candidate": metrics(pages),
                      "gold_fields_baseline": sum(s in old_p4 for s in gold),
                      "gold_fields_candidate": sum(s in p4 for s in gold),
                      "cold_old_ms": round(old_ms, 1), "cold_new_ms": round(new_ms, 1),
                      "warm_new_ms": round(warm_ms, 1),
                      "followup_pages": [p["page"] for p in evidence.parts]}, ensure_ascii=False, indent=2))


with TemporaryDirectory() as work, patch.object(moodle_pdf, "PAGE_CACHE", Path(work) / "pages.sqlite"):
    asyncio.run(main())
