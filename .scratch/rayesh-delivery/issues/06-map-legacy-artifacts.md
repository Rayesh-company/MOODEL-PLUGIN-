# 06 · Create shared Artifact records and map legacy metadata

Status: done
Phase: 0
Roadmap: [P0-004](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-004--add-shared-artifact-records-and-migrate-legacy-metadata-safely)

## What to build

Expose historical quiz metadata and the shared records needed to review and publish new Artifacts.

## Acceptance criteria

- [x] Install the additive records for Learning Packages, Artifacts, revisions, Approval and Publication and guard optional legacy and native Quiz tables before import.
- [x] Map valid legacy relationships with an explicit incomplete-provenance state. Preserve native links, assessments and authorized historical access.
- [x] Apply the upgrade twice and check the agreed preservation invariants and recovery procedure.

## Blocked by

- [Repair legacy Question Bank identities](02-repair-legacy-question-banks.md)
- [Register an authorized Source Revision](05-register-source-revision.md)

## Evidence

The Moodle 5.3.1 upgrades completed and a repeat reported no pending upgrade. The fixture verifies immutable content and source history, idempotent native link mapping, excluded cross-course and unrelated question references, current Moodle visibility and capability, and no fabricated Approval. All 24 native table counts and hashes match the pre-upgrade archive. The scheduled importer covers quizzes created by the legacy workflow during the transition. [Artifact Registry fixture](../../../plugins/local/rayeshcore/tests/fixtures/artifact_registry.php)
