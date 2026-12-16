"""Use the bounded PDFium worker for Moodle files and logical PDF text."""

import asyncio
import hashlib
import json
import os
import re
import sqlite3
import sys
import time
import zlib
from collections import OrderedDict
from contextlib import closing, suppress
from copy import deepcopy
from pathlib import Path
from tempfile import TemporaryDirectory

from content_core.common import ExtractionOutput
from loguru import logger

from open_notebook.config import DATA_FOLDER, UPLOADS_FOLDER
from open_notebook.utils.moodle_pdf_worker import MAX_BYTES, MAX_PAGES, PAGES_PER_RANGE, RANGED_MAX_BYTES, RANGED_MAX_PAGES


WORKER_PATH = Path(__file__).with_name("moodle_pdf_worker.py")
PROFILE = "pdfium-v11"
PRIOR_RANGE_PROFILES = {"pdfium-v3", "pdfium-v4", "pdfium-v5", "pdfium-v6", "pdfium-v7", "pdfium-v8", "pdfium-v9", "pdfium-v10"}
LEGACY_PROFILE = "pdfium-v2"
_prepared = OrderedDict()
_pending = {}
_pdf_slots = asyncio.Semaphore(2)
CACHE_BYTES = 16 * 1024 * 1024
PAGE_CACHE = Path(DATA_FOLDER) / "sqlite-db" / "pdf-page-ranges.sqlite3"
PAGE_CACHE_BYTES = 64 * 1024 * 1024
PAGE_CACHE_TTL = 7 * 86400
ATTACHMENT_CACHE_BYTES = 64 * 1024 * 1024


async def extract(content):
    digest = hashlib.sha256(content).digest()
    if digest in _prepared:
        _prepared.move_to_end(digest)
        return deepcopy(_prepared[digest][0])
    if digest not in _pending:
        _pending[digest] = asyncio.create_task(prepare_revision(digest, content))
    return deepcopy(await asyncio.shield(_pending[digest]))


async def prepare_revision(digest, content):
    try:
        async with _pdf_slots:
            return await prepare_and_cache(digest, content)
    finally:
        _pending.pop(digest, None)


async def prepare_and_cache(digest, content):
    result = await _extract(content)
    if result.get("issue") == "page-limit" and result["pageCount"] <= RANGED_MAX_PAGES:
        result = await extract_large_pdf(content, result["pageCount"], digest)
    if "issue" not in result and not any(p.get("reason") in {"interrupted", "page-error"}
                                        for p in result["pages"]):
        size = len(json.dumps(result, ensure_ascii=False).encode())
        if size <= CACHE_BYTES:
            _prepared[digest] = (result, size)
            while len(_prepared) > 16 or sum(item[1] for item in _prepared.values()) > CACHE_BYTES:
                _prepared.popitem(last=False)
    return result


def range_checkpoint(key, first, last, manifest=None):
    """Reuse completed native ranges only after the caller has the verified source bytes."""
    try:
        PAGE_CACHE.parent.mkdir(parents=True, exist_ok=True)
        with closing(sqlite3.connect(PAGE_CACHE, timeout=1)) as db, db:
            db.execute("CREATE TABLE IF NOT EXISTS page_range (file BLOB, first INTEGER, last INTEGER, "
                       "manifest BLOB NOT NULL, created INTEGER NOT NULL, PRIMARY KEY(file, first, last))")
            now = int(time.time())
            db.execute("DELETE FROM page_range WHERE created < ?", (now - PAGE_CACHE_TTL,))
            if manifest is not None:
                packed = zlib.compress(json.dumps(manifest, ensure_ascii=False).encode(), level=3)
                db.execute("INSERT OR REPLACE INTO page_range VALUES (?, ?, ?, ?, ?)", (key, first, last, packed, now))
                db.execute("DELETE FROM page_range WHERE rowid IN (SELECT rowid FROM (SELECT rowid, "
                           "SUM(length(manifest)) OVER (ORDER BY created DESC, rowid DESC) AS bytes "
                           "FROM page_range) WHERE bytes > ?)", (PAGE_CACHE_BYTES,))
                return None
            row = db.execute("SELECT manifest FROM page_range WHERE file=? AND first=? AND last=?",
                             (key, first, last)).fetchone()
            if row:
                return json.loads(zlib.decompress(row[0]))
    except (OSError, sqlite3.Error, ValueError, zlib.error):
        logger.warning("PDF range cache unavailable")
    return None


def attachment_checkpoint(notebook, source, revision, manifest=None, *, status_only=False):
    """Reuse prepared bytes only within their authenticated notebook and source binding."""
    # Older attachment snapshots could include transient page errors. Keep the
    # independent successful page ranges so the next request can reuse them.
    namespace = (os.environ.get("SURREAL_NAMESPACE", ""), os.environ.get("SURREAL_DATABASE", ""),
                 "attachment-v2", PROFILE, notebook, source, revision)
    key = hashlib.sha256(json.dumps(namespace).encode()).digest()
    try:
        PAGE_CACHE.parent.mkdir(parents=True, exist_ok=True)
        with closing(sqlite3.connect(PAGE_CACHE, timeout=1)) as db, db:
            db.execute("CREATE TABLE IF NOT EXISTS attachment (identity BLOB PRIMARY KEY, "
                       "manifest BLOB NOT NULL, created INTEGER NOT NULL)")
            now = int(time.time())
            db.execute("DELETE FROM attachment WHERE created < ?", (now - PAGE_CACHE_TTL,))
            if manifest is not None:
                packed = zlib.compress(json.dumps(manifest, ensure_ascii=False).encode(), level=3)
                if len(packed) > ATTACHMENT_CACHE_BYTES:
                    return False
                db.execute("INSERT OR REPLACE INTO attachment VALUES (?, ?, ?)", (key, packed, now))
                db.execute("DELETE FROM attachment WHERE rowid IN (SELECT rowid FROM (SELECT rowid, "
                           "SUM(length(manifest)) OVER (ORDER BY created DESC, rowid DESC) AS bytes "
                           "FROM attachment) WHERE bytes > ?)", (ATTACHMENT_CACHE_BYTES,))
                return True
            if status_only:
                return db.execute("SELECT 1 FROM attachment WHERE identity = ?", (key,)).fetchone() is not None
            row = db.execute("SELECT manifest FROM attachment WHERE identity = ?", (key,)).fetchone()
            return json.loads(zlib.decompress(row[0])) if row else None
    except (OSError, sqlite3.Error, ValueError, zlib.error):
        logger.warning("PDF attachment cache unavailable")
        return None


async def extract_large_pdf(content, page_count, digest, path=None):
    pages = []
    namespace = (os.environ.get("SURREAL_NAMESPACE", ""), os.environ.get("SURREAL_DATABASE", ""), PROFILE)
    key = hashlib.sha256(json.dumps(namespace).encode() + digest).digest()
    try:
        # The synchronous workspace API has a separate transport deadline.
        # Each range still has isolated parsing, location and text limits.
        async with asyncio.timeout(32):
            for first in range(1, page_count + 1, PAGES_PER_RANGE):
                last = min(first + PAGES_PER_RANGE - 1, page_count)
                chunk = await asyncio.to_thread(range_checkpoint, key, first, last)
                if chunk is None:
                    chunk = await _extract(content, (first, last), path=path) if path else await extract_range(content, first, last)
                    if chunk.get("issue"):
                        break
                    if not any(p.get("reason") in {"interrupted", "page-error", "text-limit"} for p in chunk["pages"]):
                        await asyncio.to_thread(range_checkpoint, key, first, last, chunk)
                pages.extend(chunk["pages"])
                if any(page.get("reason") == "interrupted" for page in chunk["pages"]):
                    break
    except TimeoutError:
        pass
    pages.extend({"number": number, "status": "unprocessed", "reason": "interrupted"}
                 for number in range(len(pages) + 1, page_count + 1))
    return {"profile": PROFILE, "pageCount": page_count, "pages": pages}


async def extract_range(content, first_page, last_page):
    """Prepare a bounded lease using original page numbers and a per-range deadline."""
    if not (1 <= first_page <= last_page <= RANGED_MAX_PAGES and last_page - first_page < PAGES_PER_RANGE):
        return {"profile": PROFILE, "issue": "range-limit", "pages": []}
    return await _extract(content, (first_page, last_page))


async def extract_verified_file(path, digest):
    """Use a protected API-owned file for large inputs and checkpoint by its verified digest."""
    async with _pdf_slots:
        inventory = await _extract(None, path=path, inventory=True)
        if "issue" in inventory:
            return inventory
        return await extract_large_pdf(None, inventory["pageCount"], digest, path)


async def _extract(content, page_range=None, path=None, inventory=False):
    options = ["--pages", *map(str, page_range)] if page_range else []
    if inventory:
        options.append("--inventory")
    if path:
        options.extend(["--file", str(path)])
    process = await asyncio.create_subprocess_exec(
        sys.executable, "-B", str(WORKER_PATH), *options,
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
    if "issue" not in header and not inventory:
        first = header.get("firstPage", 1)
        last = header.get("lastPage", header["pageCount"])
        pages.extend({"number": number, "status": "unprocessed", "reason": "interrupted"}
                     for number in range(first + len(pages), last + 1))
    return {"profile": PROFILE, **header, "pages": pages}


def _read_pdf(file_path: str) -> bytes:
    with open(file_path, "rb") as file:
        return file.read(MAX_BYTES + 1)


def usable_page(page):
    return bool((page.get("text") or "").strip()) and (
        page["status"] == "readable" or
        (page["status"] == "unprocessed" and page.get("reason") == "ocr-required")
    )


def _revision(text, digest, entries, profile=PROFILE):
    data = json.dumps([profile, digest, entries, text], sort_keys=True, ensure_ascii=False, separators=(",", ":"))
    return hashlib.sha256(data.encode()).hexdigest()


def source_pages(text, index):
    """Reconstruct pages only from the same extraction. Never infer them from prose."""
    if index is None:
        return None
    if not isinstance(index, dict) or not re.fullmatch("[0-9a-f]{64}", str(index.get("sha256"))):
        raise ValueError("Invalid PDF identity")
    profile = index.get("profile", LEGACY_PROFILE)
    if profile not in {PROFILE, *PRIOR_RANGE_PROFILES, LEGACY_PROFILE}:
        raise ValueError("Unknown PDF extraction profile")
    entries = index.get("pages")
    if isinstance(entries, str):
        entries = json.loads(entries)
        if not isinstance(entries, list) or type(index.get("page_count")) is not int or index["page_count"] != len(entries):
            raise ValueError("Invalid PDF page count")
    if (not isinstance(entries, list) or not 1 <= len(entries) <= (MAX_PAGES if profile == LEGACY_PROFILE else RANGED_MAX_PAGES) or
            index.get("revision") != _revision(text, index["sha256"], entries, profile)):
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


def indexed_extraction(output, prepared, digest):
    if "issue" in prepared or any(page.get("reason") in {"interrupted", "text-limit", "page-error"}
                                  for page in prepared["pages"]):
        return None
    pages = prepared["pages"]
    text = "\n\n".join(page["text"] for page in pages if usable_page(page))
    if not text:
        return None
    entries = [[p["status"], len(p.get("text", "")),
                {k: p[k] for k in ("lineBoxes", "orderEdits", "symbolChecks", "recovered") if k in p}]
               for p in pages]
    # Store coordinates as a scalar to avoid a database schema walk over every
    # position. Revision identity is based on the decoded entries for both formats.
    index = {"profile": PROFILE, "sha256": digest, "page_count": len(entries),
             "pages": json.dumps(entries, ensure_ascii=False, separators=(",", ":")),
             "revision": _revision(text, digest, entries)}
    return output.model_copy(update={"content": text, "metadata": {**output.metadata, "moodle_pdf": index}})


def _snapshot_upload(filename, expected_digest, snapshot):
    """Read only a bounded local upload. Bind the exact bytes passed to PDFium."""
    path = Path(filename).resolve(strict=True)
    if not path.is_relative_to(Path(UPLOADS_FOLDER).resolve(strict=True)) or not path.is_file():
        return None
    if path.stat().st_size > RANGED_MAX_BYTES:
        return None
    with path.open("rb") as source:
        data = source.read(MAX_BYTES + 1)
        if b"%PDF-" not in data[:1024]:
            return None
        digest = hashlib.sha256(data)
        if len(data) <= MAX_BYTES:
            return data if digest.hexdigest() == expected_digest else None
        size = len(data)
        with snapshot.open("xb") as target:
            target.write(data)
            while chunk := source.read(1024 * 1024):
                size += len(chunk)
                if size > RANGED_MAX_BYTES:
                    return None
                digest.update(chunk)
                target.write(chunk)
        return snapshot if digest.hexdigest() == expected_digest else None


async def assistant_upload_pages(previous, filename, digest):
    """Re-read an older validated index without rewriting notebook history or vectors."""
    try:
        with TemporaryDirectory() as folder:
            snapshot = await asyncio.to_thread(_snapshot_upload, filename, digest, Path(folder) / "input.pdf")
            if snapshot is None:
                return previous
            result = (await extract(snapshot) if isinstance(snapshot, bytes)
                      else await extract_verified_file(snapshot, bytes.fromhex(digest)))
    except (OSError, ValueError, RuntimeError):
        return previous
    pages = result.get("pages", [])
    if result.get("issue") or result.get("profile") != PROFILE or len(pages) != len(previous):
        return previous
    # Keep blank and withheld pages excluded, even if a newer parser finds text.
    if any(old["number"] != new["number"] or usable_page(old) != usable_page(new)
           for old, new in zip(previous, pages)):
        return previous
    return pages


def native_pdf_identity(path):
    if not path.is_file() or path.stat().st_size > RANGED_MAX_BYTES:
        return None
    with path.open("rb") as stream:
        if b"%PDF-" not in stream.read(1024):
            return None
        stream.seek(0)
        if path.stat().st_size <= MAX_BYTES:
            data = stream.read(MAX_BYTES + 1)
            return hashlib.sha256(data).digest(), data
        return hashlib.file_digest(stream, "sha256").digest(), None


async def native_pdf_upload(file_path):
    """Use the same page manifest as Moodle attachments for ordinary PDF uploads."""
    if not file_path:
        return None
    path = Path(file_path)
    try:
        identified = await asyncio.to_thread(native_pdf_identity, path)
        if identified is None:
            return None
        digest, data = identified
        prepared = await extract(data) if data is not None else await extract_verified_file(path, digest)
    except (OSError, ValueError):
        return None
    indexed = indexed_extraction(ExtractionOutput(identified_type="application/pdf", source_type="file"),
                                 prepared, digest.hex())
    if indexed is not None:
        logger.info("Prepared native notebook PDF with {} pages ({})", prepared["pageCount"], PROFILE)
    return indexed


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
    digest = hashlib.sha256(content).hexdigest()
    return indexed_extraction(output, prepared, digest) or output
