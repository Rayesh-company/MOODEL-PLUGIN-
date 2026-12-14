"""Offline controls for Moodle Plus audio normalization and Gemini checkpoints."""

import io
import json
import os
import sys
import tempfile
import unittest
import wave
import zipfile
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "gateway" / "overlay"))
import moodle_media_worker as media


class MediaTest(unittest.IsolatedAsyncioTestCase):
    def test_validate_keeps_original_language_and_absolute_offsets(self):
        result = media.segments({"segments": [{"startMs": 5, "endMs": 500, "text": "متن فارسی", "language": "fa"}]}, 1000, 60000)
        self.assertEqual(result, [{"startMs": 60005, "endMs": 60500, "text": "متن فارسی", "language": "fa"}])
        with self.assertRaises(media.PreparationError):
            media.segments({"segments": [{"startMs": 1, "endMs": 1001, "text": "Test", "language": "en"}]}, 1000, 0)
        self.assertEqual(media.segments({"segments": []}, 1000, 0), [])

    async def test_real_ffmpeg_formats_clip_boundaries_and_silence(self):
        corpus = os.environ.get("MOODLE_PLUS_ASR_FIXTURES")
        if not corpus:
            self.skipTest("Set MOODLE_PLUS_ASR_FIXTURES to the synthetic media archive")
        with zipfile.ZipFile(corpus) as archive, tempfile.TemporaryDirectory() as work:
            names = archive.namelist()
            for kind in (".m4a", ".mp4", ".wav"):
                name = next(name for name in names if "mixed" in name.lower() and name.endswith(kind))
                source = Path(work) / "input"
                output = Path(work) / "normalized"
                source.write_bytes(archive.read(name))
                self.assertEqual(await media.normalize(source, output), 65622)
                first, second = [media.clip_wav(output, offset) for offset in (0, 60000)]
                with wave.open(io.BytesIO(first)) as wav:
                    self.assertEqual((wav.getnchannels(), wav.getframerate(), wav.getnframes()), (1, 16000, 960000))
                self.assertLess(len(second), len(first))
                self.assertLess(len(json.dumps(media.gemini_payload(first))), media.MAX_REQUEST_BYTES)
            name = "silence.wav"
            source.write_bytes(archive.read(name))
            self.assertEqual(await media.normalize(source, output), 2000)
            self.assertTrue(media.digital_silence(media.clip_wav(output, 0)))
            source.write_bytes(archive.read("persian-quiet.wav"))
            self.assertEqual(await media.normalize(source, output), 10835)
            self.assertFalse(media.digital_silence(media.clip_wav(output, 0)))
            source.write_bytes(archive.read("no-audio.mp4"))
            with self.assertRaisesRegex(media.PreparationError, "no-audio"):
                await media.normalize(source, output)

    async def test_checkpoint_remains_immutable_after_failure_and_resume(self):
        with tempfile.TemporaryDirectory() as work:
            directory = Path(work)
            path = directory / "normalized"
            path.write_bytes(b"\x01\x00" * 16000 * 61)
            checkpoint = media.Checkpoints(directory / "transcript.json")
            checkpoint.start(61000)
            calls = []

            async def provider(wav):
                calls.append(len(wav))
                if len(calls) == 2:
                    raise media.PreparationError("provider-temporary", retryable=True)
                return {"segments": [{"startMs": 5, "endMs": 500, "text": "Fixture", "language": "en"}]}

            await checkpoint.transcribe(path, 0, provider)
            with self.assertRaises(media.PreparationError):
                await checkpoint.transcribe(path, 60000, provider)
            resumed = media.Checkpoints(directory / "transcript.json")
            await resumed.transcribe(path, 0, provider)
            await resumed.transcribe(path, 60000, provider)
            self.assertEqual(len(calls), 3)
            self.assertEqual(resumed.manifest()["clips"][1]["segments"][0]["startMs"], 60005)
            self.assertEqual(resumed.manifest()["phase"], "complete")


if __name__ == "__main__":
    unittest.main()
