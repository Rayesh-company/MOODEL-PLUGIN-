# 26 · Review and approve a corrected transcript

Status: done
Phase: 1
Roadmap: [P1-003](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-003--build-transcript-review-editing-and-approval-experience)

## What to build

Let a teacher correct and approve a transcript against the original lecture.

## Acceptance criteria

- [x] Allow accessible time navigation and edits to segments, academic terms and mixed-language content.
- [x] Show uncertain or missing spans and preserve progress across reload and second session.
- [x] Require the authorized reviewer to approve the exact corrected revision and test denied actors.

## Blocked by

- [Transcribe one supported recording into validated segments](24-transcribe-recording.md)
- [Recover and isolate transcription processing](25-recover-media-jobs.md)

## Evidence

The Persian mobile browser verified native audio seeking, editable Persian and English language labels, adding text for a missing span, and reloading the saved revision. Moodle denied learner access, served exact byte ranges without caching, and denied repeat audio access after source withdrawal. The independent Moodle roles fixture verified stale saves and approval of the exact corrected revision. [Review fixture](../../../plugins/local/rayeshcore/tests/fixtures/transcript_review.php)
