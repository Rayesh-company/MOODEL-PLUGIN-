# 16 · Reconcile interrupted and duplicate Publications

Status: done
Phase: 0
Roadmap: [P0-010](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-010--make-native-publication-idempotent-and-recoverable)

## What to build

Let a teacher resume an interrupted release and reach the same native Publication.

## Acceptance criteria

- [x] Record native identity and progress durably and deduplicate equivalent releases under concurrent requests.
- [x] Inject faults between native side effects. After restart or retry, recover the same identity and keep partial objects hidden.
- [x] Recheck current activation authority and retain attempted assessments and academic records.

## Blocked by

- [Recover expired workers and reject stale Attempts](08-fence-worker-attempts.md)
- [Publish a hidden native practice quiz](14-publish-practice-quiz.md)
- [Publish graded quizzes and essay questions](15-publish-graded-and-essay.md)

## Evidence

Independent native release workers converged on one hidden Quiz and one receipt for equivalent authorizations. The fixture verified rollback after a question write, recovery in a fresh process, and refusal after changes to authority, revision, review options, overrides, pinned versions, or question answers. A retry preserved an existing completed attempt and its native history. [Publication recovery fixture](../../../tests/fixtures/recover_publication.php)
