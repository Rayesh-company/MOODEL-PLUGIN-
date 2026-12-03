# 09 · Deduplicate, cancel, and isolate Generation Jobs

Status: done
Phase: 0
Roadmap: [P0-005](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-005--establish-authenticated-durable-processing-jobs)

## What to build

Let a teacher safely retry and cancel submissions while operators keep processing within policy.

## Acceptance criteria

- [x] Coalesce duplicate submissions and report a conflict for a reused key with different intent.
- [x] Invalidate ownership on cancellation and show explicit terminal outcomes even if the worker responds late.
- [x] Limit queue, installation and course usage and exercise cross-installation denial and bounded retries in the synthetic processing lane.

## Blocked by

- [Submit and resume one durable Generation Job](07-submit-durable-job.md)

## Evidence

The real database tests cover parallel submissions, conflicting intent, cancel-before-submit, cancel-after-commit with a missing receipt, queue admission, lease invalidation and installation boundaries. The Moodle HTTPS fixture confirms duplicate form reuse, only-owner cancellation, prevention of dispatch, and preservation of the committed backend identity when the submit receipt is lost. Live provider spend qualification remains a deployment activity. [Processing runbook](../../../backend/README.md)
