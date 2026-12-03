# 03 · Prove additive migration and recovery

Status: done
Phase: 0
Roadmap: [P0-001](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-001--qualify-moodle-environment-and-preservation-baseline), [P0-004](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-004--add-shared-artifact-records-and-migrate-legacy-metadata-safely), [P0-013](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-013--qualify-course-backup-restore-and-recovery)

## What to build

Demonstrate that an additive upgrade can be repeated and recovered without changing historical academic records.

## Acceptance criteria

- [x] Capture before and after counts and checksums from the configured preservation contract.
- [x] Restore a course semantically and a full site with identity preservation, then compare attempts, grades and bank mappings.
- [x] Document restart, recovery and stop conditions, and keep recorded evidence for the deployment owner.

## Blocked by

- [Repair legacy Question Bank identities](02-repair-legacy-question-banks.md)

## Evidence

The 24 native table counts and hashes matched the archived baseline after Moodle installed the additive core schema. The semantic verifier passed on the native restore and the repaired legacy restore. Existing full-site recovery evidence compares original academic identities across independent Docker volumes. [Runbook](../../../docs/qualification/README.md) · [Full-site recovery evidence](../../../docs/qualification/evidence/2026-12-01.md)
