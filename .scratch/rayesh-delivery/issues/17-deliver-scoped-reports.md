# 17 · Deliver scoped reports, quotas, and usage visibility

Status: done
Phase: 0
Roadmap: [P0-011](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-011--enforce-scoped-reports-quotas-and-operational-visibility)

## What to build

Give authorized teachers native reports and operators actionable cost and capacity information.

## Acceptance criteria

- [x] Verify group-aware reports, learner-scoped results and separate authorization for marks and responses.
- [x] Record usage by permitted scope and exercise restrictive quotas and approved provider fallback rules.
- [x] Show redacted, correlated failures and aggregate health through operator-facing views.

## Blocked by

- [Secure one approved provider route](04-secure-provider-route.md)
- [Deduplicate, cancel, and isolate Generation Jobs](09-deduplicate-and-cancel.md)
- [Publish graded quizzes and essay questions](15-publish-graded-and-essay.md)

## Evidence

The Moodle fixture verified scoped native reports for staff and learners, including incompatible course and quiz group settings. PostgreSQL verified installation and course usage scopes and subordinate quotas. The HTTPS fixture correlated an insufficient-evidence failure to the same Moodle job and backend attempt without reporting the draft title. The provider route fixture verified that failed dispatch did not select another provider. [Moodle and backend qualification](../../../docs/qualification/README.md)
