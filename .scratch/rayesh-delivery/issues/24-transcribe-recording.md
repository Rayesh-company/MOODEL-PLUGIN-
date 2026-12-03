# 24 · Transcribe one supported recording into validated segments

Status: done
Phase: 1
Roadmap: [P1-002](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-002--add-fenced-transcription-worker-and-candidate-schema)

## What to build

Let a teacher obtain a validated transcript candidate for one supported lecture recording.

## Acceptance criteria

- [x] Bind the candidate to its exact Source Revision and covered ranges, text and optional uncertainty or speaker metadata.
- [x] Validate ordered timestamps, overlapping segments where supported, missing ranges and partial coverage.
- [x] Verify status and limits in Moodle using a permitted recording and keep processing copies private.

## Blocked by

- [Qualify and approve the Phase 0 pilot](22-approve-phase-zero-pilot.md)
- [Qualify media sources and transcription evaluation](23-qualify-media-and-provider.md)

## Evidence

The local Moodle and PostgreSQL HTTPS fixture exercised a complete synthetic mixed-language recording and a clipped range. It verified exact Source Revision and hash, the expected uncovered range, Moodle owner and site restrictions, and rejection of an unapproved recording, overlapping segments and mismatched coverage. PostgreSQL verified exact-digest admission, private binary storage, detached completion and terminal removal of audio bytes. [Transcription setup and checks](../../../docs/qualification/README.md#verify-synthetic-transcription)

In the Persian mobile browser, an editing teacher submitted an invalid range, retained their inputs, and corrected the request. The detached worker completed it. The resulting page showed Persian and English segments and the exact missing range. A learner could not open the private transcript candidate.
