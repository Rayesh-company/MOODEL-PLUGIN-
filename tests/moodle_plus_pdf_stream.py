"""Verify the exact production stream reader with real PDF bytes and a synthetic byte boundary."""
import asyncio
import hashlib
import json
import os
from pathlib import Path
import subprocess
import sys
import time
from tempfile import TemporaryDirectory
from unittest.mock import patch

sys.path.insert(0, sys.argv[1])
os.chdir(sys.argv[1])
from fastapi import FastAPI
from httpx import ASGITransport, AsyncClient
from api.moodle_pdf_api import router, RANGED_MAX_BYTES
from api.moodle_assistant_api import router as assistant_router
from open_notebook.utils import moodle_pdf
from open_notebook.utils.moodle_pdf_worker import PAGES_PER_RANGE

app = FastAPI()
app.include_router(router)
app.include_router(assistant_router)
route = "/moodle-internal/pdf/prepare-stream"
digest = "2cbe57b7d5140dce94815e5c441a80c8aae6d99e"
def parts(size, original):
    """Add an unreferenced PDF stream with a valid length and cross-reference."""
    if size == len(original):
        yield original
        return
    prefix = b"%PDF-1.4\n"
    offsets = []
    objects = [
        b"<< /Type /Catalog /Pages 2 0 R >>",
        b"<< /Type /Pages /Kids [3 0 R] /Count 1 >>",
        b"<< /Type /Page /Parent 2 0 R /MediaBox [0 0 300 300] >>",
    ]
    for number, value in enumerate(objects, 1):
        offsets.append(len(prefix))
        prefix += f"{number} 0 obj\n".encode() + value + b"\nendobj\n"
    offsets.append(len(prefix))

    def envelope(payload_size):
        head = prefix + f"4 0 obj\n<< /Length {payload_size:010} >>\nstream\n".encode()
        tail = b"\nendstream\nendobj\n"
        xref = len(head) + payload_size + len(tail)
        tail += b"xref\n0 5\n0000000000 65535 f \n"
        tail += b"".join(f"{offset:010} 00000 n \n".encode() for offset in offsets)
        tail += f"trailer\n<< /Size 5 /Root 1 0 R >>\nstartxref\n{xref:010}\n%%EOF\n".encode()
        return head, tail

    head, tail = envelope(0)
    left = size - len(head) - len(tail)
    head, tail = envelope(left)
    yield head
    chunk = b"x" * (1024 * 1024)
    while left > 0:
        yield chunk[:left]
        left -= len(chunk)
    yield tail


async def run(original):
    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://fixture") as client:
        for length, expected in ((len(original), 409), (len(original), 200), (RANGED_MAX_BYTES, 200), (RANGED_MAX_BYTES + 1, 413)):
            raw = parts(length, original) if length else [original]
            actual = hashlib.sha1()
            if expected == 200:
                for piece in parts(length, original):
                    actual.update(piece)
            async def body():
                for piece in raw:
                    yield piece
            start = time.perf_counter()
            result = await client.post(route, content=body(), headers={"X-Moodle-Source-Digest": actual.hexdigest()})
            assert result.status_code == expected, result.status_code
            if expected == 200:
                manifest = result.json()
                expected_pages = 200 if length == len(original) else 1
                assert manifest.get("pageCount") == expected_pages, manifest.get("issue")
                if expected_pages == 200:
                    assert sum(bool(p.get("text")) for p in manifest["pages"]) == 200
                else:
                    assert manifest["pages"][0]["status"] == "blank"
            print(json.dumps({"bytes": length or len(original), "status": expected,
                              "s": round(time.perf_counter() - start, 2)}), flush=True)
async def retry_failed_page(original, directory):
    moodle_pdf.PAGE_CACHE = directory / "retry.sqlite"
    notebook, key = "notebook:retry", "file:21"
    headers = {"X-Moodle-Source-Digest": digest, "X-Moodle-PDF-Notebook": notebook,
               "X-Moodle-PDF-Source": key}
    payload = {"notebook": notebook, "documents": [{"key": key, "revision": digest}]}
    prepare = route + "?assistant_only=1"
    status = "/moodle-internal/assistant/pdf-status"
    extract = moodle_pdf._extract
    ranges = []

    async def fail_once(content, page_range=None, **options):
        manifest = await extract(content, page_range, **options)
        if page_range:
            ranges.append(page_range[0])
            if len(ranges) == 1:
                manifest["pages"][0] = {"number": 1, "status": "unreadable", "reason": "page-error"}
        return manifest

    async with AsyncClient(transport=ASGITransport(app=app), base_url="http://fixture") as client:
        with patch.object(moodle_pdf, "_extract", fail_once):
            first = await client.post(prepare, content=original, headers=headers)
            assert first.status_code == 503, first.text
            assert (await client.post(status, json=payload)).json() == {"ready": []}
            ranges.clear()
        async def track(content, page_range=None, **options):
            if page_range:
                ranges.append(page_range[0])
            return await extract(content, page_range, **options)
        with patch.object(moodle_pdf, "_extract", track):
            second = await client.post(prepare, content=original, headers=headers)
        assert second.status_code == 200 and second.json() == {"prepared": True}
        assert (await client.post(status, json=payload)).json() == {"ready": [key]}
    assert ranges == [1], ranges
    print(json.dumps({"phase": "page-error retry", "initial": first.status_code,
                      "retry": second.status_code, "extracted_starts": ranges}))


async def checkpoint_phase(phase, document):
    moodle_pdf.PAGE_CACHE = document.parent / "test-ranges.sqlite3"
    with document.open("rb") as stream:
        file_key = hashlib.file_digest(stream, "sha256").digest()
    actual_extract = moodle_pdf._extract
    attempts = []

    async def tracked(content, page_range=None, **options):
        if page_range:
            first, _ = page_range
            attempts.append(first)
            if phase == "interrupt" and len(attempts) == 3:
                raise TimeoutError
            if phase == "restart":
                assert first > PAGES_PER_RANGE * 2, "A committed range was extracted again"
        return await actual_extract(content, page_range, **options)

    moodle_pdf._extract = tracked
    result = await moodle_pdf.extract_verified_file(document, file_key)
    pages = result["pages"]
    if phase == "restart":
        assert "RF = (VF)/(IF) = (0 V)/(2, 3, mA, . . . , or any positive value) = 0 Ω" in pages[12]["text"]
        assert "(−5, −20, or any reverse-bias potential)/(0 mA) = ∞Ω" in pages[12]["text"]
        assert "(10 V + 5 V − 0.7 V)/(4.7 kΩ + 2.2 kΩ) = (14.3 V)/(6.9 kΩ)" in pages[74]["text"]
        assert "vo = vR = iRR = idR = (0)R = 0 V" in pages[88]["text"]
        assert "Substituting id = 0 at vd = 0" in pages[88]["text"]
        assert all(pages[i]["lineBoxes"] for i in (12, 74, 88))
    assert [page["number"] for page in pages] == list(range(1, 201))
    ready = sum(bool(page.get("text")) for page in pages)
    if phase == "interrupt":
        assert ready == PAGES_PER_RANGE * 2
        assert all(page["reason"] == "interrupted" for page in pages[ready:])
    else:
        assert ready == 200 and attempts[0] == PAGES_PER_RANGE * 2 + 1
    print(json.dumps({"phase": phase, "ready_pages": ready, "extracted_starts": attempts}))


if len(sys.argv) > 2:
    asyncio.run(checkpoint_phase(sys.argv[2], Path(sys.argv[3])))
else:
    original = subprocess.check_output(["docker", "exec", "moodleplus-entry-web", "cat",
        f"/var/www/moodledata/filedir/{digest[:2]}/{digest[2:4]}/{digest}"])
    assert hashlib.sha1(original).hexdigest() == digest
    with TemporaryDirectory() as work:
        moodle_pdf.PAGE_CACHE = Path(work) / "stream.sqlite"
        asyncio.run(run(original))
        asyncio.run(retry_failed_page(original, Path(work)))
        document = Path(work) / "original.pdf"
        document.write_bytes(original)
        script = str(Path(__file__).resolve())
        for phase in ("interrupt", "restart"):
            subprocess.run([sys.executable, "-B", script, sys.argv[1], phase, str(document)], check=True)
