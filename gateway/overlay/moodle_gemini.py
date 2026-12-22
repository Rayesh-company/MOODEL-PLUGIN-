"""Resolve the course speech model and request timestamped Gemini transcripts."""

import asyncio
import json
import os
import re

import httpx

from open_notebook.ai.key_provider import get_api_key
from open_notebook.ai.models import Model, model_manager
from open_notebook.exceptions import NotFoundError
from open_notebook.utils.moodle_media_worker import MAX_REQUEST_BYTES, PreparationError, gemini_payload
from open_notebook.utils.url_validation import prepare_pinned_http_target


async def gemini_settings():
    defaults = await model_manager.get_defaults()
    if not defaults.default_speech_to_text_model:
        raise PreparationError("configuration")
    try:
        model = await Model.get(defaults.default_speech_to_text_model)
    except NotFoundError as error:
        raise PreparationError("configuration") from error
    if (not model or model.provider != "google" or model.type != "speech_to_text"
            or not re.fullmatch(r"gemini-[A-Za-z0-9_.-]+", model.name)):
        raise PreparationError("configuration")
    credential = await model.get_credential_obj()
    if model.credential and (not credential or credential.provider != "google"):
        raise PreparationError("configuration")
    if credential:
        key = credential.api_key.get_secret_value() if credential.api_key else None
    else:
        key = await get_api_key("google")
    if not key:
        raise PreparationError("configuration")
    override = credential.base_url if credential else None
    base = (override or os.environ.get("GEMINI_API_BASE_URL") or "https://generativelanguage.googleapis.com").rstrip("/")
    if not base.endswith("/v1beta"):
        base += "/v1beta"
    url = f"{base}/models/{model.name}:generateContent"
    return url, key, str(model.id), str(model.credential)


async def recognize(wav, url, key, *, plain=False):
    payload = gemini_payload(wav)
    if plain:
        payload["contents"][0]["parts"][0]["text"] = (
            "Transcribe only the spoken words verbatim in their original language. "
            "No timestamps, headings or commentary. Return [silence] for no speech.")
        payload["generationConfig"] = {"temperature": 0}
    body = json.dumps(payload).encode()
    if len(body) > MAX_REQUEST_BYTES:
        raise PreparationError("request-limit")
    try:
        async with asyncio.timeout(50), httpx.AsyncClient(timeout=45, trust_env=False) as client:
            target = await prepare_pinned_http_target(url, "google")
            headers = {**target.headers, "x-goog-api-key": key, "content-type": "application/json"}
            async with client.stream("POST", target.url, headers=headers, extensions=target.extensions, content=body) as response:
                if response.status_code != 200:
                    temporary = response.status_code in {408, 429} or response.status_code >= 500
                    raise PreparationError("provider-temporary" if temporary else "provider-rejected", retryable=temporary)
                data = bytearray()
                async for chunk in response.aiter_bytes():
                    if len(data) + len(chunk) > 1024 * 1024:
                        raise PreparationError("provider-invalid", retryable=True)
                    data.extend(chunk)
    except (TimeoutError, httpx.TransportError) as error:
        raise PreparationError("provider-temporary", retryable=True) from error
    except ValueError as error:
        raise PreparationError("configuration") from error
    try:
        candidate = json.loads(data)["candidates"][0]
        if candidate.get("finishReason") not in (None, "STOP"):
            raise ValueError("incomplete Gemini result")
        parts = candidate["content"]["parts"]
        text = "".join(part.get("text", "") for part in parts if not part.get("thought")).strip()
        if plain:
            if not text or len(text.encode()) > 16384:
                raise ValueError("Invalid transcript")
            return "" if text == "[silence]" else text
        return json.loads(text)
    except (ValueError, KeyError, IndexError, TypeError, AttributeError) as error:
        raise PreparationError("provider-invalid", retryable=True) from error
