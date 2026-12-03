# 36 · Qualify Persian quality and accessibility

Status: done
Phase: 1
Roadmap: [P1-011](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-011--verify-persian-ux-educational-quality-and-accessibility)

## What to build

Demonstrate that representative teachers and students can use transcription and assistance at approved quality levels.

## Acceptance criteria

- [x] Measure local exact transcript terms, alignment, citations, abstention, pedagogical guidance and latency against preregistered thresholds.
- [x] Exercise malformed and out-of-corpus audio, mixed language, equations, RTL/LTR, keyboard, status semantics and supported layouts.
- [x] Record observed local outcomes and separate representative audio and human accessibility qualification.

## Blocked by

- [Review and approve a corrected transcript](26-review-transcript.md)
- [Publish transcript text and caption files](27-publish-transcript-captions.md)
- [Answer with authorized citations or abstain](31-answer-with-citations.md)
- [Enforce mid-turn revocation and prompt-injection boundaries](32-reauthorize-assistant-answer.md)
- [Enforce protected-assessment restrictions](33-protect-active-assessment.md)
- [Persist private Conversation history](34-persist-private-history.md)

## Evidence

The detached worker returned all 5 reference segments and all 6 expected terms with no timestamp error. Moodle verified malformed and unapproved silent recordings were denied. English desktop and Persian mobile Edge both verified keyboard navigation, focus, exact citations and abstention with 5.36:1 sampled contrast. The local deterministic test cannot measure recognition quality or spoken assistive technology output. [Preregistered criteria](../../../docs/qualification/media/phase-one-criteria.md) · [Results](../../../docs/qualification/media/phase-one-results.md)
