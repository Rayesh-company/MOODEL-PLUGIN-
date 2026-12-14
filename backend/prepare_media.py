import argparse
import base64
import hashlib
import io
import json
import logging
import math
import os
from pathlib import Path
import re
import subprocess
import threading
import time
import wave
from contextlib import closing, ExitStack
from functools import cache
from itertools import chain

from filelock import FileLock, Timeout
import pymupdf
import pypdfium2
import requests

MODEL = "gemini-3.8-flash"
URL = f"https://api.avalai.ir/v1beta/models/{MODEL}:generateContent"
RETIRED = "47a812f770f2b1b745f092fd6b707fddb0352251caa3a0d498ed1598317037db"
VERSION = 1
PDF_PROFILE = "pdfium-v1"
VISUAL_VERSION = 1
RETRY_DELAYS = (5, 15)
CLIP_BYTES = 60 * 32000
FRAME_INTERVAL_MS = 30_000
MAX_FRAME_SAMPLES = 24
MAX_SLIDE_TEXT_BYTES = 12_000


class PreparationError(Exception):
    def __init__(self, code, retryable=False):
        super().__init__(code)
        self.code = code
        self.retryable = retryable


def api_key():
    try:
        result = subprocess.run(["docker", "exec", "-w", "/var/www/html", "moodle-dev-web-1", "php",
                                 "admin/cli/cfg.php", "--component=local_aiquizgen", "--name=avalai_api_key"],
                                capture_output=True, timeout=60, check=True)
    except (subprocess.SubprocessError, OSError) as exc:
        raise PreparationError("configuration_unavailable", retryable=True) from exc
    key = result.stdout.decode().strip()
    if not key or hashlib.sha256(key.encode()).hexdigest() == RETIRED:
        raise PreparationError("provider_unconfigured")
    return key


def generate(key, mime, content, prompt):
    if callable(key):
        key = key()
    payload = {"contents": [{"parts": [{"text": prompt}, {"inlineData": {
        "mimeType": mime, "data": base64.b64encode(content).decode("ascii")}}]}],
        "generationConfig": {"temperature": 0, "responseMimeType": "application/json"}}
    if mime.startswith("audio/"):
        fields = {"startMs": {"type": "INTEGER"}, "endMs": {"type": "INTEGER"},
                  "text": {"type": "STRING"}, "language": {"type": "STRING"}}
        payload["generationConfig"]["responseSchema"] = {
            "type": "OBJECT", "required": ["segments"], "properties": {"segments": {
                "type": "ARRAY", "items": {"type": "OBJECT", "properties": fields, "required": list(fields)}}}}
    elif mime.startswith("image/"):
        payload["generationConfig"]["responseSchema"] = {
            "type": "OBJECT", "required": ["text"], "properties": {
                "text": {"type": "STRING"}, "language": {"type": "STRING"}}}
    response = requests.post(URL, headers={"x-goog-api-key": key}, json=payload, timeout=(10, 180), allow_redirects=False)
    status = response.status_code
    if status == 429:
        raise PreparationError("provider_throttled", retryable=True)
    if status in (408, 425) or 500 <= status < 600:
        raise PreparationError("provider_unavailable", retryable=True)
    if status in (401, 403):
        raise PreparationError("provider_unauthorized")
    if status != 200:
        raise PreparationError("provider_rejected")
    try:
        candidate = response.json()["candidates"][0]
        if candidate.get("finishReason") != "STOP":
            raise PreparationError("provider_incomplete", retryable=True)
        raw = "".join(p.get("text", "") for p in candidate["content"]["parts"] if not p.get("thought")).strip()
        if raw.startswith("```"):
            raw = re.sub(r"^`{3}(?:json)?\s*|\s*`{3}$", "", raw, flags=re.IGNORECASE)
        result = json.loads(raw)
        if mime.startswith("audio/") and isinstance(result, list):
            return {"segments": result}
        if not isinstance(result, dict):
            raise TypeError("Expected a JSON object")
        return result
    except (ValueError, KeyError, IndexError, AttributeError, TypeError) as exc:
        raise PreparationError("provider_invalid_result", retryable=True) from exc


def write_json(path, value):
    temporary = path.with_suffix(".partial")
    temporary.write_text(json.dumps(value, ensure_ascii=False), encoding="utf-8")
    os.replace(temporary, path)


def read_json(path):
    try:
        return json.loads(path.read_text(encoding="utf-8"))
    except (FileNotFoundError, UnicodeError, json.JSONDecodeError):
        return None


def request_identity(directory):
    request = read_json(directory / "request.json")
    versioned = directory.name == PDF_PROFILE
    source_directory = directory.parent if versioned else directory
    location = re.fullmatch(r"([1-9][0-9]*)-([1-9][0-9]*)", source_directory.name)
    if not isinstance(request, dict) or not location:
        raise PreparationError("request_invalid")
    courseid, sourceid = map(int, location.groups())
    kind, digest, fingerprint = (request.get(key) for key in ("kind", "contenthash", "fingerprint"))
    if (kind not in ("pdf", "media") or not isinstance(digest, str) or not re.fullmatch(r"[a-f0-9]{40}", digest)
            or not isinstance(fingerprint, str) or not re.fullmatch(r"[a-f0-9]{64}", fingerprint)):
        raise PreparationError("request_invalid")
    if "version" in request and (
        type(request["version"]) is not int or request["version"] != VERSION
        or type(request.get("courseid")) is not int or request["courseid"] != courseid
        or type(request.get("sourceid")) is not int or request["sourceid"] != sourceid
    ):
        raise PreparationError("request_invalid")
    identity = dict(version=VERSION, courseid=courseid, sourceid=sourceid, kind=kind,
                    contenthash=digest, fingerprint=fingerprint)
    if versioned:
        if kind != "pdf" or request.get("extractorProfile") != PDF_PROFILE or request.get("version") != VERSION:
            raise PreparationError("request_invalid")
        identity["extractorProfile"] = PDF_PROFILE
    elif "extractorProfile" in request:
        raise PreparationError("request_invalid")
    if "visualExtraction" in request:
        if kind != "media" or request["visualExtraction"] is not True:
            raise PreparationError("request_invalid")
        identity["visualExtraction"] = True
    return identity


def checkpoint(directory, name, identity, position, produce, *, accept_cached=None):
    path = directory / "checkpoints" / f"{name}.json"
    expected = {"identity": identity, "model": MODEL, "position": position}
    saved = read_json(path)
    if (isinstance(saved, dict) and "value" in saved and all(saved.get(key) == value for key, value in expected.items())
            and (accept_cached is None or accept_cached(saved["value"]))):
        return saved["value"]
    value = produce()
    path.parent.mkdir(exist_ok=True)
    write_json(path, {**expected, "value": value})
    return value


def transcribe_clip(key, pcm, duration, offset):
    data = io.BytesIO()
    with wave.open(data, "wb") as wav:
        wav.setparams((1, 2, 16000, 0, "NONE", ""))
        wav.writeframes(pcm)
    output = generate(key, "audio/wav", data.getvalue(),
        'Transcribe speech verbatim in its original language. Return JSON {"segments":[{"startMs":0,'
        '"endMs":1000,"text":"...","language":"fa"}]}. Use integer milliseconds relative to this clip, '
        'chronological nonoverlapping utterances and lowercase ISO language codes. Silence yields an empty list.')
    segments = output.get("segments")
    if not isinstance(segments, list):
        raise PreparationError("provider_invalid_result", retryable=True)
    entries = []
    previous_end = 0
    for segment in segments:
        if not isinstance(segment, dict):
            raise PreparationError("provider_invalid_result", retryable=True)
        start, end, text, language = (segment.get(field) for field in ("startMs", "endMs", "text", "language"))
        if (type(start) is not int or type(end) is not int or not previous_end <= start < end <= duration
                or not isinstance(text, str) or not text.strip() or len(text.encode("utf-8", errors="replace")) > 4000
                or not isinstance(language, str) or not re.fullmatch("[a-z]{2,3}", language)):
            raise PreparationError("provider_invalid_result", retryable=True)
        entries.append(dict(startMs=start + offset, endMs=end + offset, text=text.strip(), language=language))
        previous_end = end
    return entries


def transcribe(source, key, directory, identity, allow_silent=False):
    command = ["ffmpeg", "-nostdin", "-v", "error", "-i", str(source), "-map", "0:a:0", "-ac", "1",
               "-ar", "16000", "-f", "s16le", "pipe:1"]
    entries = []
    offset = 0
    clip = 0
    try:
        with subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as decoder:
            try:
                while pcm := decoder.stdout.read(CLIP_BYTES):
                    duration = len(pcm) * 1000 // 32000
                    if duration < 1:
                        break
                    clip += 1
                    entries.extend(checkpoint(directory, f"clip-{clip}", identity, [offset, duration],
                                              lambda: transcribe_clip(key, pcm, duration, offset)))
                    offset += duration
                    write_json(directory / "processed-ms.json", offset)
            except BaseException:
                decoder.kill()
                raise
            finally:
                decoder.stdout.close()
            if decoder.wait() != 0:
                raise PreparationError("media_unreadable")
    except FileNotFoundError as exc:
        raise PreparationError("ffmpeg_unavailable") from exc
    if not entries and not allow_silent:
        raise PreparationError("media_no_speech")
    return dict(segments=entries, durationMs=offset)


def extract_page(page, key, open_logical_document=None):
    text = page.get_text(sort=True).strip()
    region = page.rect if needs_full_page_ocr(page, text) else pymupdf.Rect()
    if text:
        for info in page.get_image_info():
            bounds = pymupdf.Rect(info["bbox"]) & page.rect
            if min(bounds.width, bounds.height) >= 32 and bounds.get_area() >= 0.05 * page.rect.get_area():
                region |= bounds
    if region.is_empty:
        if open_logical_document is not None and re.search(r"[\u0600-\u06ff]", text):
            with closing(open_logical_document()[page.number]) as logical_page, closing(logical_page.get_textpage()) as layer:
                text = layer.get_text_bounded().replace("\r\n", "\n").strip()
        return {"text": text, "method": "text"}
    return ocr_page_region(page, key, region, text)


def ocr_page_region(page, key, region, native_text):
    scale = min(2, 2200 / max(region.width, region.height))
    image = page.get_pixmap(matrix=pymupdf.Matrix(scale, scale), clip=region, alpha=False).tobytes("png")
    scanned = generate(key, "image/png", image,
        'Read this image verbatim in its original language, preserving reading order. '
        'Return JSON {"text":"..."} with an empty string when there is no readable text.').get("text")
    if not isinstance(scanned, str):
        raise PreparationError("provider_invalid_result", retryable=True)
    if not native_text:
        return {"text": scanned.strip(), "method": "ocr"}
    native_lines = {" ".join(line.split()) for line in native_text.splitlines()}
    extra = "\n".join(line for line in scanned.splitlines() if " ".join(line.split()) not in native_lines).strip()
    return {"text": native_text + ("\n\n" + extra if extra else ""), "method": "mixed"}


def needs_full_page_ocr(page, text):
    # Page numbers and short labels do not establish that the body is extractable.
    # Handwriting and equations may also be encoded as vector drawing paths.
    return len(text.strip()) < 120 or bool(page.get_drawings())


def extract_document(source, key, directory, identity):
    try:
        pages = []
        with ExitStack() as stack:
            document = stack.enter_context(pymupdf.open(source))

            @cache
            def open_logical_document():
                return stack.enter_context(pypdfium2.PdfDocument(source))

            logical_document = open_logical_document if identity.get("extractorProfile") == PDF_PROFILE else None
            for number, page in enumerate(document, start=1):
                prepared = checkpoint(directory, f"page-{number}", identity, number,
                                      lambda: extract_page(page, key, logical_document))
                if prepared.get('method') == 'text' and needs_full_page_ocr(page, prepared['text']):
                    # Preserve the legacy native/OCR merge. The PDFium fallback uses full-page OCR in place of sparse text.
                    prepared = checkpoint(
                        directory, f"page-{number}-full-ocr", identity, [number, 2],
                        lambda: ocr_page_region(page, key, page.rect, prepared['text'] if logical_document is None else ''),
                        accept_cached=lambda saved: isinstance(saved, dict) and saved.get('method') in ('ocr', 'mixed'),
                    )
                pages.append({"page": number, **prepared})
                write_json(directory / "progress.json", int(number * 99 / len(document)))
    except (pymupdf.FileDataError, pypdfium2.PdfiumError) as exc:
        raise PreparationError("document_unreadable") from exc
    readable = [page["page"] for page in pages if page["text"].strip()]
    if not readable:
        raise PreparationError("document_no_text")
    return {"pages": pages, "coverage": {"expectedPages": len(pages), "readablePages": readable,
                                         "unreadablePages": [page["page"] for page in pages if not page["text"].strip()]}}


def parse_milliseconds(value, default):
    try:
        seconds = float(value)
    except (TypeError, ValueError):
        return default
    return round(seconds * 1000) if math.isfinite(seconds) else default


def probe_media(source):
    try:
        response = subprocess.run([
            "ffprobe", "-v", "error", "-show_entries",
            "format=start_time,duration:stream=index,codec_type,start_time,duration:stream_disposition=attached_pic",
            "-of", "json", str(source),
        ], capture_output=True, timeout=20, check=True)
    except FileNotFoundError as exc:
        raise PreparationError("ffprobe_unavailable") from exc
    except subprocess.TimeoutExpired as exc:
        raise PreparationError("media_probe_timeout", retryable=True) from exc
    except subprocess.CalledProcessError as exc:
        raise PreparationError("media_unreadable") from exc
    try:
        metadata = json.loads(response.stdout)
        streams = metadata["streams"]
        format_info = metadata.get("format", {})
        origin = parse_milliseconds(format_info.get("start_time"), 0)
        duration = parse_milliseconds(format_info.get("duration"), 0)
        video = next((stream for stream in streams if stream["codec_type"] == "video"
                      and not stream.get("disposition", {}).get("attached_pic")), None)
        audio = any(stream["codec_type"] == "audio" for stream in streams)
        if video is None:
            return {"video": None, "audio": audio, "originMs": origin, "videoStartMs": 0, "videoEndMs": 0}
        start = max(0, parse_milliseconds(video.get("start_time"), origin) - origin)
        length = parse_milliseconds(video.get("duration"), 0)
        end = start + length if length > 0 else duration
        if duration > 0:
            end = min(end, duration)
        return {"video": int(video["index"]), "audio": audio, "originMs": origin,
                "videoStartMs": start, "videoEndMs": end}
    except (ValueError, KeyError, TypeError, AttributeError) as exc:
        raise PreparationError("media_unreadable") from exc


def decode_video_frame(source, stream, target):
    # Keep the presentation timestamp so the citation identifies the decoded frame, even in a variable frame rate source.
    command = [
        "ffmpeg", "-hide_banner", "-nostdin", "-loglevel", "info", "-copyts", "-ss", f"{target / 1000:.3f}",
        "-i", str(source), "-map", f"0:{stream['video']}", "-frames:v", "1",
        "-vf", "showinfo,scale=w='min(iw,1600)':h='min(ih,1200)':force_original_aspect_ratio=decrease:force_divisible_by=2",
        "-pix_fmt", "rgb24", "-threads", "1", "-f", "image2pipe", "-vcodec", "png", "pipe:1",
    ]
    try:
        result = subprocess.run(command, capture_output=True, timeout=25, check=True)
    except FileNotFoundError as exc:
        raise PreparationError("ffmpeg_unavailable") from exc
    except subprocess.TimeoutExpired as exc:
        raise PreparationError("visual_decode_timeout", retryable=True) from exc
    except subprocess.CalledProcessError as exc:
        raise PreparationError("visual_decode_failed") from exc
    timestamp = re.search(rb"n:\s*0\s+pts:.*?\bpts_time:([^\s]+)", result.stderr)
    if not result.stdout or not timestamp:
        return None
    actual = parse_milliseconds(timestamp.group(1), None)
    if actual is None:
        return None
    actual -= stream["originMs"]
    if not stream["videoStartMs"] <= actual < stream["videoEndMs"]:
        return None
    return actual, result.stdout


def recognize_slide(key, frame):
    response = generate(key, "image/png", frame,
        'Transcribe visible instructional slide, blackboard or whiteboard text verbatim, including readable '
        'formulas and labels. Keep the original language and reading order. Ignore watermarks and interface chrome. '
        'Do not describe the image or infer unreadable text. Return JSON {"text":"...","language":"fa"} '
        'with a lowercase two- or three-letter ISO language code. Use an empty text string and language "und" '
        'if there is no readable instructional text.')
    text = response.get("text")
    language = response.get("language")
    if not isinstance(text, str):
        raise PreparationError("provider_invalid_result", retryable=True)
    try:
        if len(text.encode("utf-8")) > MAX_SLIDE_TEXT_BYTES:
            raise PreparationError("provider_invalid_result", retryable=True)
    except UnicodeEncodeError as exc:
        raise PreparationError("provider_invalid_result", retryable=True) from exc
    if not isinstance(language, str) or not re.fullmatch("[a-z]{2,3}", language):
        language = "fa" if re.search(r"[\u0600-\u06ff\u0750-\u077f\u08a0-\u08ff]", text) else "und"
    return {"text": text.strip(), "language": language}


def extract_visuals(source, key, directory, identity, stream):
    start, end = stream["videoStartMs"], stream["videoEndMs"]
    has_video = stream["video"] is not None
    samples = min(MAX_FRAME_SAMPLES, max(0, math.ceil((end - start) / FRAME_INTERVAL_MS))) if has_video else 0
    coverage = {
        "status": "sampled" if samples else ("duration_unavailable" if has_video else "no_video"),
        "strategy": "uniform", "videoStartMs": start, "videoEndMs": end, "plannedSamples": samples,
        "sampledFrames": 0, "readableSamples": 0, "unavailableFrames": 0, "ocrImages": 0, "sampledAtMs": [],
    }

    def prepare_sample(target):
        frame = decode_video_frame(source, stream, target)
        if frame is None:
            return None
        actual, image = frame
        digest = hashlib.sha256(image).hexdigest()
        reading = checkpoint(directory, f"frame-{digest}", identity, VISUAL_VERSION, lambda: recognize_slide(key, image))
        return {"atMs": actual, "digest": digest, **reading}

    found = []
    for sample in range(samples):
        target = start + (end - start) * (2 * sample + 1) // (2 * samples)
        reading = checkpoint(directory, f"visual-sample-{sample}", identity, [VISUAL_VERSION, stream, target],
                             lambda: prepare_sample(target))
        if reading is not None:
            found.append(reading)

    coverage["sampledFrames"] = len(found)
    coverage["unavailableFrames"] = samples - len(found)
    coverage["sampledAtMs"] = sorted(reading["atMs"] for reading in found)
    coverage["ocrImages"] = len({reading["digest"] for reading in found})
    coverage["readableSamples"] = sum(bool(reading["text"]) for reading in found)
    previous_text = ""
    previous_time = -1
    segments = []
    for reading in sorted(found, key=lambda item: item["atMs"]):
        at = reading["atMs"]
        text = reading["text"]
        normalized = " ".join(text.split())
        if normalized and normalized != previous_text and at != previous_time:
            segments.append({"startMs": at, "endMs": at + 1, "text": text, "language": reading["language"]})
            previous_time = at
        previous_text = normalized
    return {"visualSegments": segments, "visualVersion": VISUAL_VERSION, "visualCoverage": coverage}


def prepare_media(source, key, directory, identity):
    if not identity.get("visualExtraction"):
        return transcribe(source, key, directory, identity)
    stream = probe_media(source)
    has_video = stream["video"] is not None
    if stream["audio"]:
        result = transcribe(source, key, directory, identity, allow_silent=has_video)
    else:
        result = {"segments": [], "durationMs": 0}
    if has_video and stream["videoEndMs"] <= stream["videoStartMs"] < result["durationMs"]:
        stream["videoEndMs"] = result["durationMs"]
    result["durationMs"] = max(result["durationMs"], stream["videoEndMs"])
    result.update(extract_visuals(source, key, directory, identity, stream))
    if not result["segments"] and not result["visualSegments"]:
        raise PreparationError("media_no_evidence")
    return result


def prepare(directory, data, key):
    identity = request_identity(directory)
    digest = identity["contenthash"]
    source = data / "filedir" / digest[:2] / digest[2:4] / digest
    try:
        with source.open("rb") as stream:
            if hashlib.file_digest(stream, "sha256").hexdigest() != identity["fingerprint"]:
                raise PreparationError("source_changed")
    except FileNotFoundError as exc:
        raise PreparationError("source_missing") from exc
    if identity["kind"] == "pdf":
        result = extract_document(source, key, directory, identity)
    else:
        result = prepare_media(source, key, directory, identity)
    write_json(directory / "result.json", {**identity, **result, "provider": "avalai", "model": MODEL})


def process_request(directory, data, key_provider=api_key):
    if any((directory / filename).exists() for filename in ("result.json", "error.json")):
        return
    retrypath = directory / "retry.json"
    retry = read_json(retrypath)
    if (not isinstance(retry, dict) or type(retry.get("attempts")) is not int
            or not 1 <= retry["attempts"] <= len(RETRY_DELAYS)
            or type(retry.get("retryAt")) not in (int, float) or not math.isfinite(retry["retryAt"])):
        retry = {}
    if time.time() < retry.get("retryAt", 0):
        return
    try:
        if not (directory / "progress.json").exists():
            write_json(directory / "progress.json", 0)
        prepare(directory, data, cache(key_provider))
    except (requests.Timeout, requests.ConnectionError):
        failure = PreparationError("provider_unreachable", retryable=True)
    except PreparationError as exc:
        failure = exc
    except OSError:
        failure = PreparationError("storage_unavailable", retryable=True)
    except Exception as exc:
        logging.error("Unexpected preparation failure for %s (%s)", directory.name, type(exc).__name__)
        failure = PreparationError("preparation_failed")
    else:
        retrypath.unlink(missing_ok=True)
        return
    attempts = retry.get("attempts", 0) + 1
    result = {"code": failure.code, "retryable": failure.retryable, "attempts": attempts}
    logging.warning("Preparation attempt %s for %s failed (%s)", attempts, directory.name, failure.code)
    if failure.retryable and attempts <= len(RETRY_DELAYS):
        result["retryAt"] = time.time() + RETRY_DELAYS[attempts - 1]
        write_json(retrypath, result)
    else:
        write_json(directory / "error.json", result)
        retrypath.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("dataroot", type=Path)
    args = parser.parse_args()
    spool = args.dataroot / "temp" / "rayesh-avalai-preparation"
    spool.mkdir(parents=True, exist_ok=True)
    def heartbeat():
        while True:
            (spool / "heartbeat").touch()
            time.sleep(15)
    threading.Thread(target=heartbeat, daemon=True).start()
    while True:
        requests_to_process = chain(spool.glob("*/request.json"), spool.glob(f"*/{PDF_PROFILE}/request.json"))
        for request in requests_to_process:
            directory = request.parent
            try:
                with FileLock(str(directory / "worker.lock"), timeout=0):
                    process_request(directory, args.dataroot)
            except Timeout:
                continue
            except OSError:
                logging.warning("Preparation files are unavailable for %s", directory.name)
        time.sleep(2)


if __name__ == "__main__":
    main()
