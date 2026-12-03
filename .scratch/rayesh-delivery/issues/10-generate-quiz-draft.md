# 10 · Generate a validated source-grounded quiz draft

Status: done
Phase: 0
Roadmap: [P0-006](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-006--generate-validated-source-grounded-quiz-drafts)

## What to build

Turn authorized course content and an educational goal into a reviewable quiz Artifact Revision.

## Acceptance criteria

- [x] Validate chosen native question types, language, marks, feedback, count and source evidence against a typed contract.
- [x] Report explicit extraction failure, partial coverage and unsupported types. Require a registered plain-text course source for this local workflow.
- [x] Persist the result as a draft and keep edited or approved revisions intact after retries.

## Blocked by

- [Register an authorized Source Revision](05-register-source-revision.md)
- [Recover expired workers and reject stale Attempts](08-fence-worker-attempts.md)
- [Deduplicate, cancel, and isolate Generation Jobs](09-deduplicate-and-cancel.md)

## Evidence

The detached synthetic worker and Moodle validator passed fixtures for six native question shapes, English and Persian, exact evidence, partial coverage and explicit invalid candidates. The verified HTTPS Moodle and PostgreSQL fixture persisted one source-bound Artifact Revision without creating an Approval. The source-only legacy wizard rejects empty and unauthorized selections before provider dispatch. [Candidate fixture](../../../plugins/local/rayeshcore/tests/fixtures/quiz_draft.php) · [Processing fixture](../../../plugins/local/rayeshcore/tests/fixtures/course_jobs.php)
