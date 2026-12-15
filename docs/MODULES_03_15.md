# Modules 03 and 15: native Moodle integration

This extends the existing local_aiquizgen plugin, preserving its original quiz wizard and component name. Both modules are disabled by default and have independent Moodle course capabilities. The version requirement is unchanged from the existing repository (Moodle 6.0dev build 2026100500; the README's older 4.5+ claim is not verified).

## Installation and on-premises setup

1. Back up the Moodle database and plugin code. Deploy this branch into the existing local/aiquizgen directory (public/local/aiquizgen for Moodle's public web-root layout). Do not install a second copy.
2. Run Moodle's admin/cli/upgrade.php and admin/cli/purge_caches.php using the actual CLI paths for your Moodle distribution; verify scheduled cron and ad hoc task processing.
3. For Module 03, provision Python 3 and faster-whisper in a dedicated local virtual environment. Install a converted multilingual Whisper model on disk ahead of time; no automatic model download is performed. Copy cli/lecture_worker.py outside the web root to an administrator-owned location. Configure a wrapper executable outside Moodle, e.g.:

    #!/bin/sh
    export RAYESH_WHISPER_MODEL=/opt/rayesh/models/whisper
    export RAYESH_WHISPER_DEVICE=cpu
    export RAYESH_WHISPER_COMPUTE=int8
    # Optional: preloaded campus-local, non-cloud Ollama model.
    export RAYESH_OLLAMA_MODEL=qwen2.5:7b
    exec /opt/rayesh/venv/bin/python /opt/rayesh/lecture_worker.py "$@"

   Make the wrapper executable and accessible to the Moodle cron/PHP service account. Use an isolated worker account/container with resource limits and outbound network disabled. Confirm the local model directory and installed dependencies. Do not expose the wrapper to HTTP.
4. In Site administration > Plugins > Local plugins > AI Quiz Generator, set the absolute worker path, enable lecture transcripts and/or student assistant. Leave optional local reranking disabled unless Ollama is installed and a local model is already loaded on the Moodle host (127.0.0.1:11434). Do not configure cloud models. Apply university consent and data-retention policies before processing recordings.
5. For document import, the existing text extractor handles PDF/Office files; its optional local PDF/OCR binaries need to be installed and verified on the cron host. Text extraction quality varies, especially scanned PDFs and Persian OCR. Review and correct every result.

## Module 03 — audio/video transcription

Teacher uploads a File or Folder resource (audio/video <=200 MiB), chooses it from Lecture transcripts, chooses auto/Farsi/English, and queues preparation. Moodle cron sends a temporary local file to the offline Whisper worker. The worker emits timestamped plain text. The teacher reviews or edits the draft and explicitly publishes. Students can expand the approved transcript and search its text. Source link points to the original Moodle resource; timestamps are text, not seek controls. On source replacement, deletion or lost visibility the old transcript is excluded. Failed jobs can be deleted and resubmitted.

## Module 15 — course-grounded student assistant

Visible Moodle Page resources are automatically available; teachers can queue supported PDF, DOCX, PPTX, ODT, ODP, TXT and MD course files (<=10 MiB) for extraction and approve the text. Published Module 03 transcripts are also available while that module is enabled. Students choose all sources or one source and submit a question. Persian/English lexical retrieval ranks overlapping passages; optional loopback-only Ollama selects up to three evidence passages, never generates displayed prose. The result is a verbatim excerpt linked to the source activity; if no matching evidence is found the assistant refuses to invent an answer. Retrieval is not semantic or exhaustive and is bounded to 100 sources and 250,000 characters per source. It may miss synonyms or select irrelevant passages. This is a conservative extractive MVP, not unrestricted generative chat, chat history or a vector database.

## Access, data and operations

- Course login, non-guest access, capabilities, POST sesskeys, current Moodle activity visibility, file area, course and content hash are checked. Hidden/restricted or stale content is not returned. Teachers can delete or unpublish prepared text. Course/module deletion removes prepared text. No private student submissions, external URLs or cross-course retrieval are indexed.
- Questions and local model prompts are transient; this module does not store chat history. Temporary media and worker I/O are cleaned after use. The original course materials and reviewed text remain in Moodle. Moodle, reverse-proxy, OS and local model logs must be independently configured not to retain sensitive prompts.
- The worker executes a trusted administrator-configured executable with no shell interpolation and bounded output and time. The wrapper and model should be immutable to the PHP account, and the worker host must be isolated. Offline model preparation and cron resources are deployment prerequisites.
- Existing plugin's quiz AI backend is separate and not called by either module. Audit its existing credentials, TLS configuration and privacy handling before production.
- Generated source records are not included in Moodle course backup/restore by this MVP; regenerate after a course restore. Full plugin Privacy API support, including existing quiz tables and possible personal information in recordings, is a production-release requirement. Review/restrict file and course sizes; large or malicious files require sandboxed processing.

## Validation checklist

Run phpunit with Moodle's configured test environment for tests/learning_retrieval_test.php and tests/learning_sources_test.php. Verify fresh install and upgrade on a disposable Moodle instance. As editing teacher, queue Farsi audio and a PDF, run cron, check draft visibility, edit/publish, search and ask. As student, verify a published source can be read but draft, hidden, restricted, replaced, and other-course sources cannot. Test disabled flags, missing worker, unsupported media, no evidence, model returning invalid indices, delete/withdraw, and course deletion. Test cron and local worker on real lectures; do not infer transcription accuracy or production readiness from static review.
