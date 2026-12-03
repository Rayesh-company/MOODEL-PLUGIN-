# 18 · Propagate source withdrawal and policy changes

Status: done
Phase: 0
Roadmap: [P0-012](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-012--implement-source-withdrawal-privacy-and-retention-lifecycle)

## What to build

Let course owners withdraw sources and understand the impact on pending work and released derivatives.

## Acceptance criteria

- [x] Track affected jobs, revisions, processing copies, retrieval data and Publications.
- [x] Recheck live eligibility for delayed work and follow the approved policy for published derivative withdrawal or continued release.
- [x] Verify replacement, access narrowing and deletion while retaining required historical records.

## Blocked by

- [Register an authorized Source Revision](05-register-source-revision.md)
- [Deduplicate, cancel, and isolate Generation Jobs](09-deduplicate-and-cancel.md)
- [Reconcile interrupted and duplicate Publications](16-reconcile-publications.md)
- [Ratify institutional data and provider policy](../../rayesh-platform/issues/04-institutional-policy.md)

## Evidence

The Moodle fixture verified tombstones for withdrawal, replacement, hidden courses, nested access narrowing, and deletion. It also checked course-scoped impact, restricted filenames, automatic reconciliation against a held source lock, and preservation of an authorized published Quiz's native attempt and grade. The HTTPS fixture verified that withdrawing a source after a lost backend receipt stops the completed draft from entering Moodle. Phase 1 retrieval can use the persisted tombstone when its index is introduced. [Source lifecycle fixture](../../../plugins/local/rayeshcore/tests/fixtures/source_lifecycle.php) · [Processing fixture](../../../plugins/local/rayeshcore/tests/fixtures/course_jobs.php)
