"""Normalize and checkpoint timestamped speech from Moodle-linked recordings."""

import asyncio
import base64
import io
import json
import os
import re
import tempfile
import wave
from contextlib import suppress
from pathlib import Path

PROFILE = "gemini-wav-v1"
CLIP_MS = 60_000
MAX_MS = 30 * CLIP_MS
MAX_BYTES = 64 * 1024 * 1024
MAX_REQUEST_BYTES = 4 * 1024 * 1024
PCM_BYTES_PER_MS = 32
FORMATS = "aac,aiff,avi,asf,flac,matroska,webm,mov,mp4,m4a,3gp,3g2,mj2,mp3,mpeg,mpegts,ogg,wav"
PROMPT = (
    'Transcribe verbatim in the original spoken language. Preserve switches between languages. '
    'Return relative integer milliseconds for chronological nonoverlapping utterances and lowercase '
    'two- or three-letter ISO language codes. If there is no speech, return an empty segments array.'
)


class PreparationError(Exception):
    def __init__(self, issue, *, retryable=False):
        super().__init__(issue)
        self.issue = issue
        self.retryable = retryable


async def local_command(*args):
    try:
        process = await asyncio.create_subprocess_exec(*args, stdout=asyncio.subprocess.PIPE, stderr=asyncio.subprocess.DEVNULL)
    except FileNotFoundError as error:
        raise PreparationError("ffmpeg-unavailable") from error
    try:
        output, _ = await asyncio.wait_for(process.communicate(), timeout=600 if args[0] == "ffmpeg" else 100)
    except (TimeoutError, asyncio.CancelledError) as error:
        with suppress(ProcessLookupError):
            process.kill()
        await process.wait()
        if isinstance(error, asyncio.CancelledError):
            raise
        raise PreparationError("decode-timeout", retryable=True) from error
    if process.returncode:
        raise PreparationError("unreadable")
    return output


async def normalize(source, output, max_ms=MAX_MS):
    options = ("-v", "error", "-protocol_whitelist", "file", "-format_whitelist", FORMATS)
    probe = await local_command("ffprobe", *options, "-select_streams", "a:0", "-show_entries", "stream=index",
                                "-of", "csv=p=0", str(source))
    if not probe.strip():
        raise PreparationError("no-audio")
    await local_command("ffmpeg", "-nostdin", "-y", *options, "-threads", "2", "-i", str(source), "-map", "0:a:0",
                        "-ac", "1", "-ar", "16000", "-t", str(max_ms / 1000 + 0.01), "-f", "s16le", str(output))
    size = output.stat().st_size
    if size > max_ms * PCM_BYTES_PER_MS:
        raise PreparationError("duration-limit")
    if size < PCM_BYTES_PER_MS:
        raise PreparationError("no-audio")
    return size // PCM_BYTES_PER_MS


def clip_wav(path, offset):
    with path.open("rb") as source:
        source.seek(offset * PCM_BYTES_PER_MS)
        pcm = source.read(CLIP_MS * PCM_BYTES_PER_MS)
    result = io.BytesIO()
    with wave.open(result, "wb") as clip:
        clip.setparams((1, 2, 16000, 0, "NONE", ""))
        clip.writeframes(pcm)
    return result.getvalue()


def digital_silence(wav):
    with wave.open(io.BytesIO(wav), "rb") as clip:
        return not any(clip.readframes(clip.getnframes()))


def gemini_payload(wav):
    return {
        "contents": [{"parts": [{"text": PROMPT}, {
            "inlineData": {"mimeType": "audio/wav", "data": base64.b64encode(wav).decode("ascii")},
        }]}],
        "generationConfig": {"responseMimeType": "application/json", "responseSchema": {
            "type": "OBJECT", "required": ["segments"], "properties": {"segments": {
                "type": "ARRAY", "items": {"type": "OBJECT", "required": ["startMs", "endMs", "text", "language"],
                    "properties": {"startMs": {"type": "INTEGER"}, "endMs": {"type": "INTEGER"},
                                   "text": {"type": "STRING"}, "language": {"type": "STRING"}}},
            }},
        }},
    }


def segments(result, duration, offset):
    entries = result.get("segments") if isinstance(result, dict) else None
    if not isinstance(entries, list) or len(entries) > 160:
        raise PreparationError("provider-invalid", retryable=True)
    output = []
    previous_end = total = 0
    for entry in entries:
        if not isinstance(entry, dict):
            raise PreparationError("provider-invalid", retryable=True)
        start, end, text, language = (entry.get(field) for field in ("startMs", "endMs", "text", "language"))
        if (type(start) is not int or type(end) is not int or not previous_end <= start < end <= duration
                or not isinstance(text, str) or not text.strip() or not isinstance(language, str)
                or not re.fullmatch(r"[a-z]{2,3}", language)):
            raise PreparationError("provider-invalid", retryable=True)
        total += len(text.encode("utf-8", errors="replace"))
        if total > 16384:
            raise PreparationError("provider-invalid", retryable=True)
        output.append({"startMs": offset + start, "endMs": offset + end, "text": text.strip(), "language": language})
        previous_end = end
    return output


class Checkpoints:
    def __init__(self, path):
        self.path = Path(path)
        try:
            self.data = json.loads(self.path.read_text(encoding="utf-8"))
        except FileNotFoundError:
            self.data = {"durationMs": 0, "completed": {}, "failures": {}}

    def save(self):
        self.path.parent.mkdir(mode=0o700, parents=True, exist_ok=True)
        with tempfile.NamedTemporaryFile(mode="w", encoding="utf-8", dir=self.path.parent, delete=False) as out:
            path = Path(out.name)
            json.dump(self.data, out, ensure_ascii=True)
        try:
            os.replace(path, self.path)
        finally:
            path.unlink(missing_ok=True)

    def start(self, duration):
        if self.data["durationMs"] not in (0, duration):
            raise PreparationError("duration-changed")
        self.data["durationMs"] = duration
        self.data.pop("issue", None)
        self.save()

    def record_failure(self, issue, offset=None):
        if offset is None:
            self.data["issue"] = issue
        else:
            self.data["failures"][str(offset)] = issue
        self.save()

    async def transcribe(self, path, offset, provider):
        key = str(offset)
        if key in self.data["completed"]:
            return
        duration = min(CLIP_MS, self.data["durationMs"] - offset)
        if offset % CLIP_MS or duration <= 0:
            raise PreparationError("range-invalid")
        wav = clip_wav(path, offset)
        values = [] if digital_silence(wav) else segments(await provider(wav), duration, offset)
        self.data["completed"][key] = values
        self.data["failures"].pop(key, None)
        self.save()

    def manifest(self):
        duration = self.data["durationMs"]
        clips = []
        for start in range(0, duration, CLIP_MS):
            key = str(start)
            clip = {"startMs": start, "endMs": min(start + CLIP_MS, duration), "state": "pending"}
            if key in self.data["completed"]:
                clip.update(state="complete", segments=self.data["completed"][key])
            elif key in self.data["failures"]:
                clip.update(state="failed", issue=self.data["failures"][key])
            clips.append(clip)
        finished = sum(clip["endMs"] - clip["startMs"] for clip in clips if clip["state"] == "complete")
        phase = "complete" if duration and finished == duration else "partial" if duration else "failed" if "issue" in self.data else "waiting"
        return {"durationMs": duration, "completedMs": finished, "phase": phase, "clips": clips,
                "issue": self.data.get("issue")}
