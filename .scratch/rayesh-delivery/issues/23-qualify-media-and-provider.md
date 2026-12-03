# 23 · Qualify media sources and transcription evaluation

Status: done
Phase: 1
Roadmap: [P1-001](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-001--qualify-media-sources-and-transcription-provider)

## What to build

Establish a synthetic media corpus, transfer contract and test provider route for pre-contract transcription.

## Acceptance criteria

- [x] Record supported formats and ranges, size and duration limits, classification and storage/transfer permissions.
- [x] Exercise Persian and mixed-language synthetic media for terminology, coverage, alignment and privacy. Record the limitations of the local quality and cost measurements.
- [x] Verify transfer denial for unauthorized media and record the local acceptance criteria and chosen route.

## Blocked by

- [Qualify and approve the Phase 0 pilot](22-approve-phase-zero-pilot.md)
- [Qualify media sources and transcription evaluation](../../rayesh-platform/issues/08-media-and-transcription.md)

## Evidence

Two offline generators produced identical Persian and Persian–English WAVs and manifest values. Moodle validated the exact sample duration, byte count and hash for both. The receive counter recorded no transfer after denial for cross-course access, learner access, native visibility and group restrictions, withdrawal, malformed audio, excess size or duration, or embedded metadata. The deterministic route qualifies contract and timing behavior. Recognition quality, cost and provider approval require representative deployment evidence. [Corpus and transfer contract](../../../docs/qualification/media/README.md) · [Moodle fixture](../../../plugins/local/rayeshcore/tests/fixtures/media_source.php)
