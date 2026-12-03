# 01 · Complete the university staging preservation baseline

Status: done
Phase: 0
Roadmap: [P0-001](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-001--qualify-moodle-environment-and-preservation-baseline)

## What to build

Provide a reproducible environment manifest and preservation baseline for the synthetic courses in the local qualification stack.

## Acceptance criteria

- [x] Record Moodle build, PHP, database, themes, course formats, question types, cron and supported version lanes.
- [x] Verify scoped identifiers, question versions, attempts, grades and legacy mappings with before-migration checksums. Capture legacy category risks before transfer.
- [x] Rehearse backup and full-site recovery on the isolated synthetic copy and record the course-restore finding for the legacy fixture.

## Evidence

The pinned fixture preserved counts and hashes across 24 tables in full-site recovery. The read-only CLI now reports missing categories, non-module contexts and missing contexts separately. Independent review found the missing-context case, and the corrected query passed the MariaDB regression cases and native, restored and legacy fixture checks. [Qualification evidence](../../../docs/qualification/evidence/2026-12-01.md) · [Preservation runbook](../../../docs/qualification/README.md) · [Local acceptance](../local-acceptance.md)
