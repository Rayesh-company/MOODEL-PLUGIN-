"""Compare priority pages with the full extraction through the Assistant upload route."""
import asyncio
import hashlib
import json
import os
from pathlib import Path
import sys
import tempfile
import time

source = Path(sys.argv[2]).resolve()
build = Path(sys.argv[1]).resolve()
sys.path.insert(0, str(build))
os.chdir(build)
from open_notebook.utils import moodle_pdf as pdf
from api.moodle_assistant_api import router as assistant_router
from api import moodle_assistant_api as assistant
from api import moodle_assistant_retrieval as retrieval
from api.moodle_pdf_api import router as pdf_router
from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient
from unittest.mock import patch

with source.open("rb") as stream:
    digest = hashlib.file_digest(stream, "sha256").digest()
assert digest.hex() == "79a807927c60143bd4edf43272d7b0efc74f98e0c6204c54b05dc7f29bf8286d"


async def stream_attachment(source):
    with source.open("rb") as stream:
        revision = hashlib.file_digest(stream, "sha1").hexdigest()
    notebook, key = "notebook:benchmark", "file:500"
    headers = {"X-Moodle-Source-Digest": revision,
               "X-Moodle-PDF-Notebook": notebook, "X-Moodle-PDF-Source": key}
    app = FastAPI()
    app.include_router(pdf_router)
    app.include_router(assistant_router)

    async def chunks():
        with source.open("rb") as stream:
            while chunk := stream.read(1024 * 1024):
                yield chunk

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://fixture") as client:
        status = "/moodle-internal/assistant/pdf-status"
        def body(book, source_key, digest):
            return {"notebook": book, "documents": [{"key": source_key, "revision": digest}]}

        payload = body(notebook, key, revision)
        upload = "/moodle-internal/pdf/prepare-stream?assistant_only=1"
        invalid = await client.post(upload, headers={**headers, "X-Moodle-Source-Digest": "0" * 40},
                                    content=chunks())
        assert invalid.status_code == 409
        assert (await client.post(status, json=payload)).json() == {"ready": []}
        started = time.monotonic()
        for attempt in range(1, 4):
            result = await client.post(upload, headers=headers, content=chunks())
            if result.status_code != 503:
                break
        assert result.status_code == 200 and result.json() == {"prepared": True}, result.text
        seconds = time.monotonic() - started
        assert (await client.post(status, json=payload)).json() == {"ready": [key]}
        other_revision = "0" * 40
        for other in (body("notebook:other", key, revision), body(notebook, "file:501", revision),
                      body(notebook, key, other_revision)):
            assert (await client.post(status, json=other)).json() == {"ready": []}
        question = {"notebook": notebook, "question": "موضوع متن در صفحه ۵۰۰ چیست؟",
                    "documents": [{"key": key, "revision": revision, "kind": "prepared_pdf"}]}
        with patch.object(assistant, "rank_passages", side_effect=AssertionError("unexpected retrieval")), \
                patch.object(assistant, "provision_langchain_model",
                             side_effect=AssertionError("unexpected generation")):
            answer = await client.post("/moodle-internal/assistant/ask", json=question)
            contents = await client.post("/moodle-internal/assistant/ask",
                                         json={**question, "question": "فهرست مطالب"})
            assert contents.status_code == 200, contents.text[:250]
            outline = contents.json()
            assert outline["citations"] and not outline["usage"] and "پوشش ناقص" in outline["answer"]
            assert len(outline["answer"]) <= 6000 and len(outline["citations"]) <= 96
            # Checked against the 17 rendered divider pages, including the first
            # two similarly named lessons. Compare title words and numbers
            # independently of typographic elongation and bidi punctuation.
            expected = {
                41: "ایمان 1", 62: "ایمان 2", 88: "ایمان از روی آگاهی",
                111: "ایمان زاینده و همراه با تعهدات عملی", 134: "ایمان و پایبندی به تعهدات",
                162: "نویدها 1", 187: "نویدها 2", 218: "توحید در جهانبینی اسلام",
                243: "توحید در ایدئولوژی اسلام", 272: "عبادت و اطاعت انحصاری خدا",
                297: "روح توحید نفی عبودیت غیر خدا", 326: "توحید و نفی طبقات اجتماعی",
                354: "تأثیرات روانی توحید", 382: "فلسفۀ نبوت", 408: "بعثت در نبوت",
                438: "رستاخیز اجتماعی نبوت", 472: "هدفهای نبوت",
            }
            assert [ref["page"] for ref in outline["citations"]] == list(expected)
            for ref in outline["citations"]:
                title = " ".join(retrieval.tokens(ref["quote"].replace("ـ", "")))
                assert title == expected[ref["page"]], (ref["page"], title)
                assert ref["lineBoxes"] and ref["quote"] in outline["answer"]
            print("500-page outline citations", len(outline["citations"]))
            out_of_range = await client.post("/moodle-internal/assistant/ask",
                                             json={**question, "question": "موضوع متن در صفحه ۵۰۱ چیست؟"})
            range_outside = await client.post("/moodle-internal/assistant/ask",
                                              json={**question, "question": "موضوع صفحات ۴۹۹ تا ۵۰۱ چیست؟"})
        mixed = assistant.Request(**{**question, "question": "موضوع صفحات ۴۹۹ تا ۵۰۰ چیست؟"})
        evidence = await assistant.passages(mixed)
        assert evidence.unreadable_scans == (500,)
        assert {part["page"] for part in evidence.parts} == {499}
        assert evidence.parts == evidence.corpus and len(evidence.parts) == 19
        assert answer.status_code == 200 and answer.json() == {
            "answer": "", "citations": [], "notice": "scan_needs_review", "usage": [],
        }
        for invalid_page in (out_of_range, range_outside):
            assert invalid_page.status_code == 200 and invalid_page.json() == {
                "answer": "", "citations": [], "notice": "page_outside_pdf", "usage": [],
            }
    return pdf.attachment_checkpoint(notebook, key, revision), attempt, seconds


async def benchmark(folder):
    pdf.PAGE_CACHE = folder / "pages.sqlite"
    start = time.monotonic()
    early = []
    for first, last in ((401, 416), (417, 420)):
        result = await pdf._extract(None, (first, last), path=source)
        assert result["pageCount"] == 500 and not result.get("issue")
        early.extend(result["pages"])
    assert [page["number"] for page in early] == list(range(401, 421))
    early_seconds = time.monotonic() - start
    result, attempt, full_seconds = await stream_attachment(source)
    assert result["pageCount"] == 500
    pages = result["pages"]
    assert [p["number"] for p in pages] == list(range(1, 501))
    assert pages[400:420] == early
    assert all(p.get("reason") in (None, "ocr-required") for p in pages)
    text = [p for p in pages if p.get("text")]
    missing = [p["number"] for p in pages if not p.get("text")]
    # Visually checked image-only pages. A count alone can hide a lost page.
    assert missing == [
        2, 60, 61, 87, 109, 110, 132, 133, 160, 161, 185, 186, 215, 216, 241, 242,
        270, 271, 295, 296, 324, 325, 352, 353, 380, 406, 407, 436, 437, 470, 471, 500,
    ]
    assert all(pages[n-1].get("reason") == "ocr-required" for n in missing)
    assert all(p.get("lineBoxes") for p in text)
    warm_start = time.monotonic()
    assert await pdf.extract_verified_file(source, digest) == result
    print(json.dumps({"profile": result["profile"], "early_seconds": round(early_seconds, 3),
                      "complete_seconds": round(full_seconds, 3), "attempts": attempt,
                      "warm_seconds": round(time.monotonic()-warm_start, 3),
                      "located_pages": len(text), "without_native_text": missing}))


with tempfile.TemporaryDirectory() as work, \
        patch.object(retrieval, "semantic_scores", return_value=None) as embeddings, \
        patch.object(assistant, "provision_langchain_model",
                     side_effect=AssertionError("unexpected generation")) as generation:
    asyncio.run(benchmark(Path(work)))
    embeddings.assert_not_awaited()
    generation.assert_not_called()
