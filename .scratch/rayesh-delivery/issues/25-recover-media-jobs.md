# 25 · Recover and isolate transcription processing

Status: done
Phase: 1
Roadmap: [P1-002](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-002--add-fenced-transcription-worker-and-candidate-schema)

## What to build

Let a teacher cancel or resume a long media job without starving other work.

## Acceptance criteria

- [x] Allocate bounded media capacity and exercise media, quiz and simulated assistant load.
- [x] Exercise provider failure, crash, cancellation and Attempt takeover through the durable job contract.
- [x] Verify stale outputs are rejected, cleanup follows policy, and operators see redacted outcomes.

## Blocked by

- [Transcribe one supported recording into validated segments](24-transcribe-recording.md)

## Evidence

Real Moodle exercised separate native tasks for quiz and media, a media outage with durable retry timing, resume to the same Job, and cancellation in the media lane. Real PostgreSQL tested media saturation alongside quiz and simulated assistant jobs, simulated provider failure, Attempt takeover after an expired lease, stale output rejection, private WAV removal, and failure correlation without private content. [Scheduled-task setup](../../../docs/qualification/README.md#verify-synthetic-transcription) · [Processing integration tests](../../../backend/test/processing.test.ts)

The PostgreSQL suite also stopped an in-flight detached media process with an active lease. A new process recovered the same Job on Attempt 2 and produced the exact candidate.
