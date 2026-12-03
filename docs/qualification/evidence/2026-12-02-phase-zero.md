# Phase 0 local qualification

2 December 2026 · Rayesh pre-contract test environment

This evidence covers synthetic courses on the pinned Moodle 5.3.1 qualification stack, with Boost, Topics, PHP 8.3.37, MariaDB 11.4.13, PostgreSQL 17.11, and a detached deterministic quiz worker. Provider terms, representative course data, university role delegation, service objectives and deployment approval remain with the future deployment owner. [Environment and fixture commands](../README.md)

| Area | Observed outcome |
| --- | --- |
| Historical migration | Twenty-four table counts and checksums matched after the full-site recovery rehearsal. The legacy True/False repair moved only the authorized Question Bank records, preserved attempted quiz identities and grades, and restored via native Moodle. [Preservation captures](2026-12-01.md) |
| Provider and job controls | Provider routing denied unsupported configurations and did not fall back after failure. The detached worker and Moodle reconciler verified exact source evidence, lost receipts, idempotency, cancellation and stale Attempt fencing. [Backend verification](../../../backend/README.md) |
| Assessment records | The practice quiz produced native feedback without a Gradebook contribution. The graded fixture recorded 17/20 after native manual essay grading. Native question version pins survived new Question Bank versions. Duplicate or interrupted publication reused the same quiz and refused altered timing and feedback. [Assessment qualification](../README.md#verify-approved-native-publication) |
| Scope and privacy | Moodle enforced learner, marks, responses and group scope. A redacted issue linked a Moodle job to its PostgreSQL Attempt over HTTPS. Privacy requests exported and erased plugin data, retained native attempts and grades, and retried erasure after outage or installation mismatch. [Privacy qualification](../README.md#verify-processing-copy-erasure) |
| Recovery | Restore mapped native IDs into two distinct destination courses and retained the original job scope. A chained restore without users included the Quiz and grade item while omitting student marks and attempts. [Restore qualification](../README.md#verify-rayesh-course-restore) |
| Teacher journey | The synthetic teacher registered a source, edited a draft, approved it and released the native Quiz in English and Persian at 1280 and 390 pixels. The sampled action contrast was 5.36:1. The browser test covered native labels, visible keyboard focus, mixed-script equations, retained invalid input and status markup. [Browser fixture](../../../tests/browser/teacher_accessibility.cjs) |

## Bounded workload and interruption drill

The repeat run accepted 24 quiz jobs across three Moodle courses and rejected a ninth quiz job in the tested course. The queue held 24 jobs through a real API outage and restart. Recovery preserved the installation identity and original receipt. One detached worker generated 24 drafts without duplicate activity or retained queue work. With 100 ms accelerated reconciliation, the observable drain took 1.27 seconds. The median time from worker start to a Moodle terminal result was 0.94 seconds, and the 95th percentile was 1.27 seconds. Sources ranged from 1,360 to 16,494 bytes. These measurements characterize one isolated synthetic load. [Measurements](2026-12-02-phase0-workload.json) · [Rehearsal instructions](../phase0-workload.md)

## Operational stop conditions

Stop new synthetic dispatch on a permission or scope failure, a duplicate native identity, a lost or modified academic record, a processing origin mismatch or an unrecoverable pending Queue. Retain the course data and use the read-only diagnostics in Moodle before rerunning the affected fixture. Publication recovery must leave an unfinished native Quiz hidden and preserve all completed attempts and grades.

## Release scope

This qualification supports continued local Phase 1 development with synthetic data. The local project maintainer owns fixture operation and pause decisions. The university deployment owner must assign operational support and escalation, qualify live providers and budgets, and approve an institutional pilot. [Deployment follow-up](../../../.scratch/rayesh-follow-up/issues/02-qualify-university-deployment.md)
