"""Private Open Notebook routes for protected Moodle media preparation."""

import asyncio
import hashlib
import hmac
import json
import tempfile
from dataclasses import dataclass
from pathlib import Path
from uuid import uuid4

from fastapi import APIRouter, HTTPException, Request
from pydantic import BaseModel, Field

from open_notebook.utils.moodle_gemini import gemini_settings as speech_model, recognize
from open_notebook.utils.moodle_media_worker import (
    CLIP_MS, MAX_BYTES, PROFILE, Checkpoints, PreparationError, normalize,
)
from open_notebook.config import DATA_FOLDER
from open_notebook.utils.encryption import get_secret_from_env


router = APIRouter(prefix="/moodle-internal/media", include_in_schema=False)
checkpoint_root = Path(DATA_FOLDER) / "moodle-media"
worker = asyncio.Lock()
active = None


class Source(BaseModel):
    id: int = Field(gt=0)
    revision: str = Field(pattern=r"^[0-9a-f]{40}$")


class Clip(Source):
    run: str = Field(pattern=r"^[0-9a-f]{64}$")
    lease: str = Field(pattern=r"^[0-9a-f]{32}$")
    startMs: int = Field(ge=0)


@dataclass
class NormalizedMedia:
    run: str
    lease: str
    directory: tempfile.TemporaryDirectory
    expiry: asyncio.TimerHandle

    @property
    def path(self):
        return Path(self.directory.name) / "audio.pcm"


def dispose(lease):
    global active
    if active and active.lease == lease:
        active.expiry.cancel()
        active.directory.cleanup()
        active = None


def keepalive(item):
    item.expiry.cancel()
    item.expiry = asyncio.get_running_loop().call_later(180, dispose, item.lease)


async def gemini_settings(source):
    url, key, model_id, credential_id = await speech_model()
    private = get_secret_from_env("OPEN_NOTEBOOK_PASSWORD")
    if not private:
        raise PreparationError("configuration")
    identity = json.dumps([PROFILE, source.id, source.revision, model_id, credential_id, url, key])
    run = hmac.new(private.encode(), identity.encode(), hashlib.sha256).hexdigest()
    return run, url, key


def ledger(run):
    return Checkpoints(checkpoint_root / f"{run}.json")


@router.post("/status")
async def media_status(source: Source):
    try:
        run, _, _ = await gemini_settings(source)
    except PreparationError as error:
        return {"profile": PROFILE, "phase": "failed", "issue": error.issue, "clips": [], "durationMs": 0, "completedMs": 0}
    return {"profile": PROFILE, "run": run, **ledger(run).manifest()}


@router.post("/open/{source_id}/{revision}")
async def open_media(source_id: int, revision: str, request: Request):
    global active
    source = Source(id=source_id, revision=revision)
    if worker.locked():
        raise HTTPException(503)
    async with worker:
        run, _, _ = await gemini_settings(source)
        checkpoint = ledger(run)
        if active:
            if active.run != run:
                raise HTTPException(503)
            dispose(active.lease)
        directory = tempfile.TemporaryDirectory(prefix="moodle-media-")
        normalized = None
        try:
            original = Path(directory.name) / "source"
            digest = hashlib.sha1(usedforsecurity=False)
            size = 0
            with original.open("wb") as stream:
                async for chunk in request.stream():
                    size += len(chunk)
                    if size > MAX_BYTES:
                        raise HTTPException(413)
                    digest.update(chunk)
                    stream.write(chunk)
            if digest.hexdigest() != source.revision:
                raise HTTPException(409)
            duration = await normalize(original, Path(directory.name) / "audio.pcm")
            original.unlink()
            checkpoint.start(duration)
            lease = uuid4().hex
            expiry = asyncio.get_running_loop().call_later(180, dispose, lease)
            normalized = NormalizedMedia(run, lease, directory, expiry)
            active = normalized
            return {"run": run, "lease": lease, **checkpoint.manifest()}
        except PreparationError as error:
            checkpoint.record_failure(error.issue)
            return {"run": run, **checkpoint.manifest()}
        finally:
            if normalized is None:
                directory.cleanup()


@router.post("/clip")
async def media_clip(clip: Clip):
    async with worker:
        item = active
        if not item or item.lease != clip.lease or item.run != clip.run:
            raise HTTPException(409)
        keepalive(item)
        run, url, key = await gemini_settings(clip)
        if run != clip.run:
            raise HTTPException(409)
        checkpoint = ledger(run)
        if clip.startMs >= checkpoint.data["durationMs"] or clip.startMs % CLIP_MS:
            raise HTTPException(400)
        try:
            await checkpoint.transcribe(item.path, clip.startMs, lambda wav: recognize(wav, url, key))
        except PreparationError as error:
            checkpoint.record_failure(error.issue, clip.startMs)
            return {"ok": False, "retryable": error.retryable}
        return {"ok": True}


@router.post("/close")
async def close_media(clip: Clip):
    async with worker:
        dispose(clip.lease)
    return {}
