# 02 · Repair legacy Question Bank identities

Status: done
Phase: 0
Roadmap: [P0-001](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-001--qualify-moodle-environment-and-preservation-baseline), [P0-004](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-004--add-shared-artifact-records-and-migrate-legacy-metadata-safely)

## What to build

Restore legacy quiz banks to supported activity contexts with historical records intact.

## Acceptance criteria

- [x] Cover existing legacy categories, missing categories and already-valid banks in repeatable synthetic runs.
- [x] Use a qualified Moodle operation and verify native quiz, slot, question-bank, version, attempt, grade and legacy identifiers.
- [x] Demonstrate course restore and the first Question Bank transfer task in the local qualification environment. Record ambiguous repair cases for owner review.

## Blocked by

- [Complete the university staging preservation baseline](01-complete-staging-baseline.md)

## Evidence

The isolated true/false fixture passed dry-run, apply, repeat, missing category/context and cross-course rejection. The Moodle transfer task preserved both versions and their files and tags. The authorized category row changed context and parent and the other 23 table digests stayed stable. Course restore preserved the pinned attempt and both grades. [Qualification runbook](../../../docs/qualification/README.md) · [Broaden legacy repair coverage](../../rayesh-follow-up/issues/03-qualify-additional-legacy-banks.md)
