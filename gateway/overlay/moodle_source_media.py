"""Prepare directly uploaded and linked recordings using the course speech model."""

import asyncio
import hashlib
import json
import os
import time
import tempfile
from pathlib import Path
from urllib.parse import unquote, urlsplit

from aiohttp import ClientError, ClientTimeout
from content_core.common import ExtractionOutput
from content_core.common.http import guarded_request_url, guarded_session
from content_core.content.identification import get_file_type

from open_notebook.utils.moodle_gemini import gemini_settings, recognize
from open_notebook.utils.moodle_media_worker import CLIP_MS, MAX_BYTES, PreparationError, clip_wav, digital_silence, normalize, segments


MEDIA_EXTENSIONS = frozenset({
    ".aac", ".aif", ".aiff", ".avi", ".flac", ".m4a", ".m4v", ".mkv", ".mov", ".mp3",
    ".mp4", ".mpeg", ".mpg", ".oga", ".ogg", ".opus", ".wav", ".webm", ".wma", ".wmv",
    ".3gp", ".3g2",
})
MEDIA_APPLICATION_TYPES = {"application/ogg", "application/mp4"}
direct_worker = asyncio.Lock()
UPLOAD_BYTES = 512 * 1024**2
UPLOAD_MS = 120 * CLIP_MS


def _is_media(mime: str) -> bool:
    return mime.startswith(("audio/", "video/")) or mime in MEDIA_APPLICATION_TYPES


def _timestamp(milliseconds: int) -> str:
    seconds, ms = divmod(milliseconds, 1_000)
    minutes, s = divmod(seconds, 60)
    h, m = divmod(minutes, 60)
    return f"{h:02}:{m:02}:{s:02}.{ms:03}"


async def _transcript(source: Path, directory: Path, *, direct=True) -> str:
    if source.stat().st_size > (UPLOAD_BYTES if direct else MAX_BYTES):
        raise PreparationError("size-limit")
    url, key, model, _ = await gemini_settings()
    pcm = directory / "audio.pcm"
    duration = await normalize(source, pcm, UPLOAD_MS if direct else 30 * CLIP_MS)
    # Private, short-lived recovery data outside the download directory.
    cache = Path(tempfile.gettempdir()) / "mp-speech-recovery"
    cache.mkdir(mode=0o700, exist_ok=True)
    if cache.is_symlink() or (hasattr(os, 'getuid') and cache.stat().st_uid != os.getuid()):
        raise PreparationError('cache')
    for old in cache.glob('*.json'):
        if old.stat().st_mtime < time.time() - 86400:
            old.unlink(missing_ok=True)
    saved = []
    output = []
    for offset in range(0, duration, CLIP_MS):
        wav = clip_wav(pcm, offset)
        if digital_silence(wav):
            continue
        token = hashlib.sha256(f"{source.resolve()}:{model}:{offset}".encode() + wav).hexdigest()
        checkpoint = cache / (token + ".json")
        saved.append(checkpoint)
        if checkpoint.is_file():
            output.extend(json.loads(checkpoint.read_text(encoding="utf-8")))
            continue
        for attempt in range(3):
            try:
                length = min(CLIP_MS, duration - offset)
                try:
                    values = segments(await recognize(wav, url, key), length, offset)
                except PreparationError as invalid:
                    if invalid.issue != 'provider-invalid':
                        raise
                    # Preserve a clip-level citation when fine timestamps are invalid.
                    text = await recognize(wav, url, key, plain=True)
                    values = [{"startMs": offset, "endMs": offset + length, "text": text}] if text else []
                break
            except PreparationError as error:
                if not error.retryable or attempt == 2:
                    raise
                await asyncio.sleep(2 ** attempt)
        lines = [f"[{_timestamp(value['startMs'])}–{_timestamp(value['endMs'])}] {value['text']}" for value in values]
        tmp = checkpoint.with_suffix('.tmp')
        tmp.write_text(json.dumps(lines), encoding="utf-8")
        tmp.replace(checkpoint)
        output.extend(lines)
    for path in saved:
        path.unlink(missing_ok=True)
    if not output:
        raise PreparationError("no-speech")
    return "\n\n".join(output)


async def _linked_media(url: str, output: Path) -> tuple[str, str] | None:
    parsed = urlsplit(url)
    named_media = Path(unquote(parsed.path)).suffix.lower() in MEDIA_EXTENSIONS
    guarded_url = guarded_request_url(url)
    async with guarded_session(trust_env=False) as session:
        if not named_media:
            try:
                async with session.head(guarded_url, allow_redirects=True, max_redirects=5,
                                        timeout=ClientTimeout(total=5)) as response:
                    mime = response.content_type.lower()
                    if not response.ok or not _is_media(mime):
                        return None
            except (ClientError, TimeoutError):
                return None
        try:
            async with session.get(guarded_url, max_redirects=5, timeout=ClientTimeout(total=90)) as response:
                response.raise_for_status()
                mime = response.content_type.lower()
                if not _is_media(mime) and not (named_media and mime == "application/octet-stream"):
                    return None
                if (response.content_length or 0) > MAX_BYTES:
                    raise PreparationError("size-limit")
                size = 0
                with output.open("wb") as file:
                    async for chunk in response.content.iter_chunked(64 * 1024):
                        size += len(chunk)
                        if size > MAX_BYTES:
                            raise PreparationError("size-limit")
                        file.write(chunk)
                return Path(unquote(response.url.path)).name or parsed.hostname or "Recording", mime
        except (ClientError, TimeoutError) as error:
            raise PreparationError("download") from error


async def extract_source_media(file_path: str | None, url: str | None) -> ExtractionOutput | None:
    """Return a timestamped Source or let Open Notebook handle other input types."""
    messages = {
        "configuration": "An administrator must configure a Gemini Speech-to-Text Model before transcribing recordings.",
        "download": "The recording could not be downloaded. Check the URL and retry.",
        "duration-limit": "Recording too long. Upload up to 120 minutes, or link up to 30 minutes.",
        "provider-invalid": "Speech recognition returned unusable text. Retry to resume.",
        "provider-temporary": "Speech service temporarily unavailable. Retry to resume.",
        "decode-timeout": "Audio extraction timed out. Try a shorter recording.",
        "ffmpeg-unavailable": "Recording preparation requires FFmpeg and FFprobe on the worker.",
        "no-audio": "The recording has no audio track.",
        "no-speech": "No speech was detected in the recording.",
        "provider-rejected": "Gemini rejected the transcription request. Check the Speech-to-Text Model settings.",
        "size-limit": "Recording too large. Upload up to 512 MiB, or link up to 64 MiB.",
        "unreadable": "The recording could not be decoded.",
    }
    try:
        if file_path and not url:
            source = Path(file_path)
            mime = await get_file_type(file_path)
            if not _is_media(mime) and source.suffix.lower() not in MEDIA_EXTENSIONS:
                return None
            async with direct_worker:
                with tempfile.TemporaryDirectory(prefix="notebook-recording-") as directory:
                    text = await _transcript(source, Path(directory))
            return ExtractionOutput(content=text, source_type="file", title=source.name, identified_type=mime)
        if url:
            with tempfile.TemporaryDirectory(prefix="notebook-recording-") as temp:
                directory = Path(temp)
                source = directory / "source"
                linked = await _linked_media(url, source)
                if not linked:
                    return None
                title, mime = linked
                async with direct_worker:
                    text = await _transcript(source, directory, direct=False)
            return ExtractionOutput(content=text, source_type="url", title=title, identified_type=mime)
    except PreparationError as error:
        raise ValueError(messages.get(error.issue, "The transcription could not finish. Retry the recording.")) from error
    return None
