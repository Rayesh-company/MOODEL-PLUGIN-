"""Private route for the Moodle Plus gateway inside a course's Open Notebook API."""

import asyncio
import hashlib
import hmac
import re
from pathlib import Path
from tempfile import TemporaryDirectory

from fastapi import APIRouter, Header, HTTPException, Request

from open_notebook.utils.moodle_pdf import attachment_checkpoint, extract, extract_verified_file
from open_notebook.utils.moodle_pdf_worker import MAX_BYTES, RANGED_MAX_BYTES


router = APIRouter()
worker_slot = asyncio.Lock()


@router.post("/moodle-internal/pdf/prepare", include_in_schema=False)
async def prepare_moodle_pdf(request: Request):
    if worker_slot.locked():
        raise HTTPException(503)
    async with worker_slot:
        content = bytearray()
        async for chunk in request.stream():
            if len(content) + len(chunk) > MAX_BYTES:
                raise HTTPException(413)
            content.extend(chunk)
        return await extract(content)


@router.post("/moodle-internal/pdf/prepare-stream", include_in_schema=False)
async def prepare_moodle_pdf_stream(
    request: Request,
    x_moodle_source_digest: str = Header(),
    x_moodle_pdf_notebook: str | None = Header(default=None),
    x_moodle_pdf_source: str | None = Header(default=None),
    assistant_only: bool = False,
):
    """Admit chunks from the private gateway without allocating a second copy of the PDF."""
    if not re.fullmatch(r"[a-f0-9]{40}", x_moodle_source_digest):
        raise HTTPException(400)
    if x_moodle_pdf_notebook is not None or x_moodle_pdf_source is not None:
        if (not re.fullmatch(r"notebook:[a-zA-Z0-9_-]{1,112}", x_moodle_pdf_notebook or "")
                or not re.fullmatch(r"file:[1-9]\d{0,18}", x_moodle_pdf_source or "")):
            raise HTTPException(400)
    if worker_slot.locked():
        raise HTTPException(503)
    async with worker_slot:
        with TemporaryDirectory(prefix="moodle-pdf-") as directory:
            path = Path(directory) / "source.pdf"
            revision = hashlib.sha1()
            content_digest = hashlib.sha256()
            length = 0
            with path.open("wb") as target:
                async for chunk in request.stream():
                    length += len(chunk)
                    if length > RANGED_MAX_BYTES:
                        raise HTTPException(413)
                    revision.update(chunk)
                    content_digest.update(chunk)
                    await asyncio.to_thread(target.write, chunk)
            if not hmac.compare_digest(revision.hexdigest(), x_moodle_source_digest):
                raise HTTPException(409)
            manifest = await extract_verified_file(path, content_digest.digest())
            if (x_moodle_pdf_notebook is not None and not manifest.get("issue")
                    and not any(p.get("reason") == "interrupted" for p in manifest["pages"])):
                cached = await asyncio.to_thread(attachment_checkpoint, x_moodle_pdf_notebook,
                                                 x_moodle_pdf_source, x_moodle_source_digest, manifest)
                manifest["preparedForAssistant"] = bool(cached)
            if assistant_only:
                if not manifest.get("preparedForAssistant"):
                    interrupted = (manifest.get("issue") == "interrupted" or
                                   any(p.get("reason") == "interrupted" for p in manifest["pages"]))
                    raise HTTPException(503 if interrupted else 422)
                return {"prepared": True}
            return manifest
