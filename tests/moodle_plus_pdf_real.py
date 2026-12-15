"""Benchmark the exact electronics attachment against the previous and current workers."""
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
from unittest.mock import patch

build, baseline = [Path(arg).resolve() for arg in sys.argv[1:]]
sys.path.insert(0, str(build))
os.chdir(build)

from api import moodle_assistant_api as assistant
from api import moodle_assistant_retrieval as retrieval
from open_notebook.utils import moodle_pdf

digest = "5e17de2c5e2b6c505ec6cd225ae3f7410b626ae1"
file = subprocess.check_output(["docker", "exec", "moodleplus-entry-web", "cat",
    f"/var/www/moodledata/filedir/{digest[:2]}/{digest[2:4]}/{digest}"])
anchor = "The input and output will continue to duplicate each other until vi reaches 20 V."
assert hashlib.sha1(file).hexdigest() == digest


def metrics(pages):
    texts = [p.get("text", "") for p in pages]
    return {
        "page_count": len(pages),
        "status": dict(collections.Counter(p["status"] for p in pages)),
        "pages_with_text": sum(bool(t) for t in texts),
        "pages_with_locations": sum(bool(p.get("lineBoxes")) for p in pages),
        "pages_with_control_characters": sum(bool(re.search(r"[\x00-\x08\x0b\x0c\x0e-\x1f]", t)) for t in texts),
        "total_chars": sum(map(len, texts)),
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

    # Values and operators transcribed from the rendered page, independent of both workers.
    p4 = " ".join(pages[3]["text"].split())
    gold = ["vo = vi when vi = 10 V.", "at the instant vi = 10 V.", anchor,
            "Z2 will then “turn on” (as a Zener diode)"]
    old_p4 = " ".join(old[3]["text"].split())
    assert all(value in p4 for value in gold)
    assert metrics(pages)["pages_with_control_characters"] == 0
    assert len(pages) == 100 and all(moodle_pdf.usable_page(p) for p in pages)
    assert all(p.get("lineBoxes") for p in pages)
    assert len(p4) > 400 and "\ufffd" in "\n".join(p.get("text", "") for p in pages)
    assert assistant.outline_review(pages, list(assistant.pdf_chunks("file:137", pages)))

    # Verify a legacy index still validates and a changed index cannot validate.
    legacy_text = old[0]["text"]
    legacy_index = {"sha256": hashlib.sha256(file).hexdigest(),
                    "pages": [[old[0]["status"], len(legacy_text), {}]]}
    legacy_index["revision"] = moodle_pdf._revision(legacy_text, legacy_index["sha256"],
                                                   legacy_index["pages"], moodle_pdf.LEGACY_PROFILE)
    assert moodle_pdf.source_pages(legacy_text, legacy_index)[0]["text"] == legacy_text
    try:
        moodle_pdf.source_pages(legacy_text + " altered", legacy_index)
    except ValueError:
        pass
    else:
        raise AssertionError("Tampered legacy source validated")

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
    assert not contents["usage"]

    async def adverse(notebook, question, previous, texts, usage):
        return list(range(len(texts)))

    with patch.object(retrieval, "semantic_scores", side_effect=adverse):
        evidence = await assistant.passages(request)
    assert any(anchor in p["text"] for p in evidence.parts)
    assert 5 in [p["page"] for p in evidence.parts], "The continuation page must be in context"
    print(json.dumps({"pdf_sha1": digest, "contents_citations": len(references), "baseline": metrics(old), "candidate": metrics(pages),
                      "gold_fields_baseline": sum(s in old_p4 for s in gold),
                      "gold_fields_candidate": sum(s in p4 for s in gold),
                      "cold_old_ms": round(old_ms, 1), "cold_new_ms": round(new_ms, 1),
                      "warm_new_ms": round(warm_ms, 1),
                      "followup_pages": [p["page"] for p in evidence.parts]}, ensure_ascii=False, indent=2))


asyncio.run(main())
