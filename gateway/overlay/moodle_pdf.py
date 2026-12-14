"""Use the bounded PDFium worker for Moodle files and logical PDF text."""

import asyncio
import hashlib
import json
import re
import sys
from contextlib import suppress
from pathlib import Path

from content_core.common import ExtractionOutput
from loguru import logger

from open_notebook.utils.moodle_pdf_worker import MAX_BYTES, MAX_PAGES


WORKER_PATH = Path(__file__).with_name("moodle_pdf_worker.py")
PROFILE = "pdfium-v2"
RTL_LETTER = re.compile(r"[\u0620-\u064a\u066e-\u06d3\u0750-\u077f\u08a0-\u08c9]")


async def extract(content):
    process = await asyncio.create_subprocess_exec(
        sys.executable, "-B", str(WORKER_PATH),
        stdin=asyncio.subprocess.PIPE, stdout=asyncio.subprocess.PIPE,
        stderr=asyncio.subprocess.DEVNULL,
    )
    completed = asyncio.create_task(process.communicate(content))
    try:
        stdout, _ = await asyncio.wait_for(asyncio.shield(completed), timeout=20)
    except (TimeoutError, asyncio.CancelledError) as error:
        with suppress(ProcessLookupError):
            process.kill()
        stdout, _ = await completed
        if isinstance(error, asyncio.CancelledError):
            raise

    lines = stdout.splitlines(keepends=True)
    records = [json.loads(line) for line in lines if line.endswith(b"\n")]
    if not records:
        return {"profile": PROFILE, "issue": "interrupted", "pages": []}
    header, *pages = records
    if "issue" not in header:
        pages.extend({"number": number, "status": "unprocessed", "reason": "interrupted"}
                     for number in range(len(pages) + 1, header["pageCount"] + 1))
    return {"profile": PROFILE, **header, "pages": pages}


def _read_pdf(file_path: str) -> bytes:
    with open(file_path, "rb") as file:
        return file.read(MAX_BYTES + 1)


def usable_page(page):
    return bool((page.get("text") or "").strip()) and (
        page["status"] == "readable" or
        (page["status"] == "unprocessed" and page.get("reason") == "ocr-required")
    )


def _revision(text, digest, entries):
    data = json.dumps([PROFILE, digest, entries, text], sort_keys=True, ensure_ascii=False, separators=(",", ":"))
    return hashlib.sha256(data.encode()).hexdigest()


def source_pages(text, index):
    """Reconstruct pages only from the same extraction. Never infer them from prose."""
    if index is None:
        return None
    if not isinstance(index, dict) or not re.fullmatch("[0-9a-f]{64}", str(index.get("sha256"))):
        raise ValueError("Invalid PDF identity")
    entries = index.get("pages")
    if (not isinstance(entries, list) or not 1 <= len(entries) <= MAX_PAGES or
            index.get("revision") != _revision(text, index["sha256"], entries)):
        raise ValueError("PDF text or page boundaries changed")
    pages = []
    offset = 0
    for number, entry in enumerate(entries, 1):
        if not isinstance(entry, list) or len(entry) != 3 or not isinstance(entry[2], dict):
            raise ValueError("Invalid PDF page entry")
        status, size, details = entry
        if details.keys() - {"lineBoxes", "orderEdits", "symbolChecks", "recovered"}:
            raise ValueError("Invalid PDF location data")
        if (type(size) is not int or size < 0 or status not in ("readable", "unprocessed", "blank")
                or (status == "blank" and size) or (status == "readable" and not size)):
            raise ValueError("Invalid PDF page coverage")
        page = {"number": number, "status": status, **details}
        if status == "unprocessed":
            page["reason"] = "ocr-required"
        if size:
            if offset:
                if text[offset:offset+2] != "\n\n":
                    raise ValueError("Invalid PDF page separator")
                offset += 2
            page["text"] = text[offset:offset+size]
            offset += size
        pages.append(page)
    if offset != len(text):
        raise ValueError("Invalid PDF text length")
    return pages


def _literal_lines(text):
    # Keep in sync with literalLines in moodle-transformations.mjs. A printed
    # heading, file label or timestamp cannot change the source location.
    for line in text.splitlines():
        if line.lstrip().startswith(("Page", "File:", "[", "---", "\\")):
            yield "\\" + line.lstrip()
        else:
            yield line


def page_lengths(source):
    """Expose verified boundaries in JavaScript string units, without duplicating document text."""
    index = getattr(getattr(source, "asset", None), "moodle_pdf", None)
    if not index or not source.full_text:
        return None
    try:
        pages = source_pages(source.full_text, index)
    except ValueError:
        return None
    return [len(page.get("text", "").encode("utf-16-le")) // 2 for page in pages]


def source_input(source):
    text = source.full_text
    index = getattr(getattr(source, "asset", None), "moodle_pdf", None)
    if index is None:
        return text
    pages = source_pages(text, index)
    sections = []
    for page in pages:
        if usable_page(page):
            warning = " (partial text)" if page["status"] == "unprocessed" else ""
            body = "\n".join(_literal_lines(page["text"]))
            sections.append(f"Page {page['number']}{warning}:\n\n{body}")
    return "\n\n".join(sections)


async def prefer_logical_pdf_text(output: ExtractionOutput, file_path: str | None) -> ExtractionOutput:
    """Attach the verified page boundaries without duplicating text in storage."""
    if "moodle_pdf" in output.metadata:
        metadata = dict(output.metadata)
        del metadata["moodle_pdf"]
        output = output.model_copy(update={"metadata": metadata})
    if (
        not file_path
        or output.identified_type != "application/pdf"
        or "docling_format" in output.metadata
    ):
        return output
    try:
        content = await asyncio.to_thread(_read_pdf, file_path)
        if len(content) > MAX_BYTES:
            return output
        prepared = await extract(content)
    except (OSError, ValueError):
        logger.warning("PDFium could not read the uploaded PDF; retaining the original extraction")
        return output
    if "issue" in prepared or any(page.get("reason") in {"interrupted", "text-limit", "page-error"}
                                  for page in prepared["pages"]):
        return output
    pages = prepared["pages"]
    text = "\n\n".join(page["text"] for page in pages if usable_page(page))
    if text and (RTL_LETTER.search(text) or not output.content.strip() or text.split() == output.content.split()):
        entries = [[p["status"], len(p.get("text", "")),
                    {k: p[k] for k in ("lineBoxes", "orderEdits", "symbolChecks", "recovered") if k in p}]
                   for p in pages]
        digest = hashlib.sha256(content).hexdigest()
        index = {"sha256": digest, "pages": entries, "revision": _revision(text, digest, entries)}
        return output.model_copy(update={"content": text, "metadata": {**output.metadata, "moodle_pdf": index}})
    return output
