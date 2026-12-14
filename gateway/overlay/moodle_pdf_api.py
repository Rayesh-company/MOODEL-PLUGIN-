"""Private route for the Moodle Plus gateway inside a course's Open Notebook API."""

import asyncio

from fastapi import APIRouter, HTTPException, Request

from open_notebook.utils.moodle_pdf import extract
from open_notebook.utils.moodle_pdf_worker import MAX_BYTES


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
