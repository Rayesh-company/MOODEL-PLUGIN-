# 20 · Restore courses without source or publication leakage

Status: done
Phase: 0
Roadmap: [P0-013](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-013--qualify-course-backup-restore-and-recovery)

## What to build

Let an operator restore a course with authorized native activities and accurately remapped Rayesh records.

## Acceptance criteria

- [x] Use Moodle backup and restore support to remap course and native identities and initialize an isolated namespace.
- [x] Keep unresolved mappings inactive until reauthorized and reconcile backend references under current policy.
- [x] Verify original-course isolation, native attempts and grades according to backup settings, and restart/recovery behavior.

## Blocked by

- [Prove additive migration and recovery](03-prove-additive-recovery.md)
- [Reconcile interrupted and duplicate Publications](16-reconcile-publications.md)
- [Propagate source withdrawal and policy changes](18-propagate-source-withdrawal.md)
- [Implement privacy export, deletion, and retention](19-honor-privacy-requests.md)

## Evidence

The Moodle course fixture restored an archive into two destinations with distinct Quiz, Question Bank, attempt and Source Revision identities. It verified that both destinations retained native grades and kept the excluded source inactive. The HTTPS run checked that a live backend receipt remained in the original course and neither destination had a processing admission. [Restore fixture](../../../tests/fixtures/isolated_course_restore.php)

A chained native restore with user data excluded kept the Quiz and Gradebook item while omitting student attempts and grades. It preserved distinct unresolved publication references and an archived source withdrawal. Native course deletion removed its restore mappings.
