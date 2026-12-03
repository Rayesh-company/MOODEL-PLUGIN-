# 37 · Qualify and approve the integrated Phase 1 pilot

Status: done
Phase: 1
Roadmap: [P1-012](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-012--integrated-phase-1-pilot-and-expansion-readiness)

## What to build

Give accountable owners evidence for a limited recording-to-transcript-to-quiz-to-assistant pilot.

## Acceptance criteria

- [x] Run the integrated journey with real Moodle quiz attempts, Gradebook and authorized citations.
- [x] Verify prohibited access, active protected assessments, privacy, outage and restore scenarios.
- [x] Record operational limits, risks, owners, recovery and release decisions.

## Local evidence

- The latest isolated Moodle run graded the native learner attempt at 10/10 and served the exact reviewed citation from 5,138 ms to 8,027 ms after assessment. Out-of-group and active-attempt requests were denied, and the same citation recovered after the simulated processing outage. [Integrated pilot evidence](../../../docs/qualification/phase-one-pilot.md)
- Native course restore and privacy checks passed, including denial of history replay after a mid-request Assistant group change. Persian and English accessibility checks used the synthetic corpus. [Phase 1 qualification](../../../docs/qualification/media/phase-one-results.md)
- The local decision qualifies the synthetic pre-contract environment. Institutional staging, provider terms, representative speech and teaching evaluation, human accessibility observation, and named release owners remain tracked. [Deployability follow-up](../../rayesh-follow-up/issues/02-qualify-university-deployment.md)

## Blocked by

- [Restore and recover the integrated Phase 1 lifecycle](35-restore-phase-one-lifecycle.md)
- [Qualify Persian quality and accessibility](36-qualify-persian-and-accessibility.md)
- [Ratify operational commitments and pilot authority](../../rayesh-platform/issues/12-operations-and-pilot.md)
