import hashlib
import io
import json
from pathlib import Path
import tempfile
import unittest
from unittest import mock

import pymupdf
import requests

import prepare_media


class PrepareMediaTest(unittest.TestCase):
    def test_image_recognition_requires_structured_text(self):
        response = mock.Mock(status_code=200)
        response.json.return_value = {'candidates': [{'finishReason': 'STOP',
            'content': {'parts': [{'text': '{"text":"Recognized page"}'}]}}]}
        with mock.patch.object(prepare_media.requests, 'post', return_value=response) as post:
            prepare_media.generate('test', 'image/png', b'image', 'Read page')
        schema = post.call_args.kwargs['json']['generationConfig']['responseSchema']
        self.assertIn('text', schema['required'])
        self.assertEqual(schema['properties']['text']['type'], 'STRING')

    def test_sparse_native_text_does_not_hide_vector_content(self):
        with pymupdf.open() as pdf:
            page = pdf.new_page()
            page.insert_text((20, 20), "16")
            page.draw_line((30, 50), (100, 100))
            self.queue(pdf.tobytes(), "pdf")
        # A previous extraction treated the page number as the entire page.
        prepare_media.checkpoint(self.job, 'page-1', self.identity, 1,
                                 lambda: {'text': '16', 'method': 'text'})
        with mock.patch.object(prepare_media, 'generate', return_value={'text': 'Vector formula and explanation'}) as generate:
            prepare_media.prepare(self.job, self.data, 'test')
        self.assertEqual(generate.call_count, 1)
        self.assertIn('Vector formula', self.read('result.json')['pages'][0]['text'])

    def setUp(self):
        temporary = tempfile.TemporaryDirectory()
        self.addCleanup(temporary.cleanup)
        self.data = Path(temporary.name)
        self.job = self.data / "3-9"
        self.job.mkdir()

    def queue(self, content, kind, legacy=False, visual=False):
        digest = hashlib.sha1(content).hexdigest()
        source = self.data / "filedir" / digest[:2] / digest[2:4] / digest
        source.parent.mkdir(parents=True)
        source.write_bytes(content)
        self.identity = {
            "version": 1, "courseid": 3, "sourceid": 9,
            "fingerprint": hashlib.sha256(content).hexdigest(),
            "contenthash": digest, "kind": kind,
        }
        if visual:
            self.identity["visualExtraction"] = True
        request = self.identity
        if legacy:
            request = {key: request[key] for key in ("fingerprint", "contenthash", "kind")}
        prepare_media.write_json(self.job / "request.json", request)

    def read(self, filename):
        return json.loads((self.job / filename).read_text(encoding="utf-8"))

    def test_completes_checkpointed_pdf_during_credential_lookup_failure(self):
        with pymupdf.open() as pdf:
            pdf.new_page()
            self.queue(pdf.tobytes(), "pdf")
        with mock.patch.object(prepare_media, "generate", return_value={"text": "Recognized page"}):
            prepare_media.prepare(self.job, self.data, "test")
        (self.job / "result.json").unlink()
        unavailable = mock.Mock(side_effect=prepare_media.PreparationError("configuration_unavailable", retryable=True))

        prepare_media.process_request(self.job, self.data, unavailable)

        self.assertEqual(self.read("result.json")["pages"][0]["text"], "Recognized page")
        unavailable.assert_not_called()

    def test_versioned_pdf_keeps_legacy_result_and_checkpoint_separate(self):
        with pymupdf.open() as pdf:
            page = pdf.new_page()
            page.insert_text((20, 50), "Native text " * 15, fontsize=6)
            self.queue(pdf.tobytes(), "pdf")

        provider = mock.Mock(side_effect=AssertionError("Native text must not need OCR"))
        prepare_media.process_request(self.job, self.data, provider)
        legacy = self.read("result.json")
        self.assertNotIn("extractorProfile", legacy)

        self.job /= prepare_media.PDF_PROFILE
        self.job.mkdir()
        request = {**self.identity, "extractorProfile": prepare_media.PDF_PROFILE}
        prepare_media.write_json(self.job / "request.json", request)
        prepare_media.process_request(self.job, self.data, provider)

        result = self.read("result.json")
        self.assertEqual(result["extractorProfile"], prepare_media.PDF_PROFILE)
        self.assertEqual(result["pages"], legacy["pages"])
        self.assertEqual(self.read("checkpoints/page-1.json")["identity"], request)
        self.assertEqual(prepare_media.read_json(self.job.parent / "result.json"), legacy)
        provider.assert_not_called()

    def test_sparse_logical_text_replaces_stale_fallback_with_full_page_ocr(self):
        self.assert_full_page_fallback("شماره صفحه", stale_fallback=True)

    def test_blank_logical_text_uses_full_page_ocr(self):
        self.assert_full_page_fallback(" \r\n ")

    def assert_full_page_fallback(self, logical_text, *, stale_fallback=False):
        with pymupdf.open() as pdf:
            page = pdf.new_page(width=300, height=200)
            page.insert_text((20, 50), "Visible body of the page")
            self.queue(pdf.tobytes(), "pdf")
        self.job /= prepare_media.PDF_PROFILE
        self.job.mkdir()
        self.identity["extractorProfile"] = prepare_media.PDF_PROFILE
        prepare_media.write_json(self.job / "request.json", self.identity)

        recognized = "متن کامل صفحه"
        if stale_fallback:
            prepare_media.checkpoint(self.job, "page-1-full-ocr", self.identity, [1, 2],
                                     lambda: {"text": logical_text, "method": "text"})
        logical_document = mock.MagicMock()
        logical_page = logical_document.__enter__.return_value.__getitem__.return_value
        logical_page.get_textpage.return_value.get_text_bounded.return_value = logical_text
        with (mock.patch.object(pymupdf.Page, "get_text", return_value="متن مرتب‌شده " * 20),
              mock.patch.object(prepare_media.pypdfium2, "PdfDocument", return_value=logical_document),
              mock.patch.object(prepare_media, "generate", return_value={"text": recognized}) as generate):
            prepare_media.process_request(self.job, self.data, lambda: "test")

        failure = prepare_media.read_json(self.job / "error.json")
        self.assertIsNone(failure)
        self.assertEqual(self.read("result.json")["pages"], [{"page": 1, "text": recognized, "method": "ocr"}])
        generate.assert_called_once()
        rendered = pymupdf.Pixmap(generate.call_args.args[2])
        self.assertEqual((rendered.width, rendered.height), (600, 400))

        # If the worker stopped before publishing the result, the completed OCR checkpoint is reusable.
        (self.job / "result.json").unlink()
        unavailable = mock.Mock(side_effect=AssertionError("The saved OCR must not need a credential"))
        prepare_media.process_request(self.job, self.data, unavailable)
        self.assertEqual(self.read("result.json")["pages"][0]["text"], recognized)
        unavailable.assert_not_called()

    def test_rejects_mismatched_pdf_profile(self):
        self.queue(b"fixture", "pdf")
        self.job /= prepare_media.PDF_PROFILE
        self.job.mkdir()
        prepare_media.write_json(self.job / "request.json", {**self.identity, "extractorProfile": "other"})
        with self.assertRaisesRegex(prepare_media.PreparationError, "request_invalid"):
            prepare_media.request_identity(self.job)

    def test_scanned_area_does_not_disappear_behind_native_heading(self):
        with pymupdf.open() as pdf, pymupdf.open() as scan:
            scanned = scan.new_page(width=200, height=200)
            scanned.insert_text((20, 50), "Scanned formula")
            page = pdf.new_page(width=400, height=400)
            page.insert_text((20, 20), "Native heading")
            page.insert_image(pymupdf.Rect(20, 40, 350, 370), pixmap=scanned.get_pixmap())
            pdf.new_page(width=400, height=400)
            self.queue(pdf.tobytes(), "pdf", legacy=True)

        with mock.patch.object(prepare_media, "generate", side_effect=[
            {"text": "Scanned formula"}, {"text": ""},
        ]) as generate:
            prepare_media.prepare(self.job, self.data, "test")

        self.assertEqual(generate.call_count, 2)
        result = self.read("result.json")
        for key, value in self.identity.items():
            self.assertEqual(result[key], value)
        self.assertIn("Native heading", result["pages"][0]["text"])
        self.assertIn("Scanned formula", result["pages"][0]["text"])
        self.assertEqual(result["pages"][0]["method"], "mixed")
        self.assertEqual(result["coverage"], {"expectedPages": 2, "readablePages": [1], "unreadablePages": [2]})

    def test_retries_only_the_failed_document_page(self):
        with pymupdf.open() as pdf:
            pdf.new_page()
            pdf.new_page()
            self.queue(pdf.tobytes(), "pdf")

        with mock.patch.object(prepare_media, "generate", side_effect=[
            {"text": "First page"}, requests.exceptions.Timeout(), {"text": "Second page"},
        ]) as generate, mock.patch.object(prepare_media.time, "time", return_value=100) as now:
            prepare_media.process_request(self.job, self.data, lambda: "test")
            retry = self.read("retry.json")
            self.assertEqual(retry["code"], "provider_unreachable")
            self.assertTrue(retry["retryable"])
            self.assertEqual(retry["attempts"], 1)

            prepare_media.process_request(self.job, self.data, lambda: "test")
            self.assertEqual(generate.call_count, 2)

            now.return_value = retry["retryAt"]
            prepare_media.process_request(self.job, self.data, lambda: "test")

        self.assertEqual(generate.call_count, 3)
        self.assertEqual([page["text"] for page in self.read("result.json")["pages"]], ["First page", "Second page"])
        self.assertFalse((self.job / "retry.json").exists())

    def test_resumes_transcription_with_original_timestamps(self):
        self.queue(b"synthetic audio", "media")
        clip = {"segments": [{"startMs": 0, "endMs": 500, "text": "Spoken", "language": "en"}]}

        def decoder(*unused_args, **unused_kwargs):
            process = mock.MagicMock()
            process.__enter__.return_value = process
            process.stdout = io.BytesIO(bytes(61 * 32000))
            process.wait.return_value = 0
            return process

        with mock.patch.object(prepare_media.subprocess, "Popen", side_effect=decoder), mock.patch.object(
            prepare_media, "generate", side_effect=[clip, requests.exceptions.Timeout(), clip],
        ) as generate, mock.patch.object(prepare_media.time, "time", return_value=100) as now:
            prepare_media.process_request(self.job, self.data, lambda: "test")
            now.return_value = self.read("retry.json")["retryAt"]
            prepare_media.process_request(self.job, self.data, lambda: "test")

        self.assertEqual(generate.call_count, 3)
        result = self.read("result.json")
        self.assertEqual(result["durationMs"], 61000)
        self.assertEqual([entry["startMs"] for entry in result["segments"]], [0, 60000])

    def test_terminal_failure_after_bounded_transient_retries(self):
        with pymupdf.open() as pdf:
            pdf.new_page()
            self.queue(pdf.tobytes(), "pdf")

        with mock.patch.object(prepare_media.requests, "post", return_value=mock.Mock(status_code=429)) as post, \
                mock.patch.object(prepare_media.time, "time", return_value=100) as now:
            for attempt in range(1, 4):
                prepare_media.process_request(self.job, self.data, lambda: "test")
                if attempt < 3:
                    now.return_value = self.read("retry.json")["retryAt"]
            prepare_media.process_request(self.job, self.data, lambda: "test")

        self.assertEqual(post.call_count, 3)
        self.assertEqual(self.read("error.json"), {"code": "provider_throttled", "retryable": True, "attempts": 3})

    def test_video_ocr_is_bounded_and_kept_separate_from_audio(self):
        self.queue(b"synthetic video", "media", visual=True)
        sound = [{"startMs": 20, "endMs": 8000, "text": "Spoken", "language": "en"}]
        stream = {"video": 1, "audio": True, "videoStartMs": 0, "videoEndMs": 7200000, "originMs": 0}
        with mock.patch.object(prepare_media, "probe_media", return_value=stream, create=True), mock.patch.object(
            prepare_media, "transcribe", return_value={"segments": sound, "durationMs": 7200000},
        ), mock.patch.object(
            prepare_media, "decode_video_frame", side_effect=lambda *args: (args[-1], b"same frame"), create=True,
        ) as decode, mock.patch.object(
            prepare_media, "generate", return_value={"text": "Slide formula", "language": "en"},
        ) as generate:
            prepare_media.prepare(self.job, self.data, "test")

        result = self.read("result.json")
        self.assertEqual(result["segments"], sound)
        self.assertEqual(result["visualVersion"], 1)
        self.assertTrue(result["visualExtraction"])
        self.assertEqual(decode.call_count, 24)
        self.assertEqual(generate.call_count, 1)
        self.assertEqual(len(result["visualSegments"]), 1)
        self.assertEqual(result["visualSegments"][0]["text"], "Slide formula")
        coverage = result["visualCoverage"]
        self.assertEqual(coverage["plannedSamples"], 24)
        self.assertEqual(coverage["sampledFrames"], 24)
        self.assertEqual(coverage["readableSamples"], 24)
        self.assertEqual(coverage["ocrImages"], 1)

    def test_video_with_no_audio_keeps_independent_point_anchors(self):
        self.queue(b"synthetic silent video", "media", visual=True)
        stream = {"video": 0, "audio": False, "videoStartMs": 0, "videoEndMs": 60000, "originMs": 0}
        with mock.patch.object(prepare_media, "probe_media", return_value=stream, create=True), mock.patch.object(
            prepare_media, "transcribe",
        ) as transcribe, mock.patch.object(
            prepare_media, "decode_video_frame", side_effect=[(15001, b"slide a"), (45001, b"slide b")], create=True,
        ), mock.patch.object(prepare_media, "generate", side_effect=[
            {"text": "First slide", "language": "en"}, {"text": "عنوان", "language": "fa"},
        ]):
            prepare_media.prepare(self.job, self.data, "test")

        transcribe.assert_not_called()
        result = self.read("result.json")
        self.assertEqual(result["segments"], [])
        self.assertEqual(result["durationMs"], 60000)
        self.assertEqual([(segment["startMs"], segment["endMs"]) for segment in result["visualSegments"]],
                         [(15001, 15002), (45001, 45002)])

    def test_completed_legacy_result_requires_explicit_requeue(self):
        self.queue(b"synthetic video", "media", visual=True)
        original = {"segments": [{"text": "Previously prepared"}]}
        prepare_media.write_json(self.job / "result.json", original)
        key_provider = mock.Mock()
        prepare_media.process_request(self.job, self.data, key_provider)

        key_provider.assert_not_called()
        self.assertEqual(self.read("result.json"), original)

    def test_video_retries_only_the_unsaved_sample(self):
        self.queue(b"synthetic retrying video", "media", visual=True)
        stream = {"video": 0, "audio": False, "videoStartMs": 0, "videoEndMs": 60000, "originMs": 0}
        with mock.patch.object(prepare_media, "probe_media", return_value=stream), mock.patch.object(
            prepare_media, "decode_video_frame", side_effect=[(15000, b"slide a"), (45000, b"slide b"), (45000, b"slide b")],
        ) as decode, mock.patch.object(prepare_media, "generate", side_effect=[
            {"text": "First slide", "language": "en"}, requests.exceptions.Timeout(), {"text": "فرمول"},
        ]) as generate, mock.patch.object(prepare_media.time, "time", return_value=100) as now:
            prepare_media.process_request(self.job, self.data, lambda: "test")
            now.return_value = self.read("retry.json")["retryAt"]
            prepare_media.process_request(self.job, self.data, lambda: "test")

        self.assertEqual([call.args[-1] for call in decode.call_args_list], [15000, 45000, 45000])
        self.assertEqual(generate.call_count, 3)
        self.assertEqual([segment["language"] for segment in self.read("result.json")["visualSegments"]], ["en", "fa"])


if __name__ == "__main__":
    unittest.main()
