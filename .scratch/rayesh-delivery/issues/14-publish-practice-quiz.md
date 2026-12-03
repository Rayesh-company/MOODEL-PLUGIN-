# 14 · Publish a hidden native practice quiz

Status: done
Phase: 0
Roadmap: [P0-009](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-009--publish-assessment-through-qualified-native-adapter)

## What to build

Let a teacher release a reviewed practice quiz with intentional formative behavior.

## Acceptance criteria

- [x] Create the approved questions in a supported Question Bank activity context and populate the native quiz while hidden.
- [x] Verify marks, settings, visibility, actor authority and audience before activation.
- [x] Use a real Moodle practice attempt to verify feedback and Gradebook contribution follows the approved policy.

## Blocked by

- [Generate a validated source-grounded quiz draft](10-generate-quiz-draft.md)
- [Approve an exact revision and authorize its release](13-approve-and-authorize-release.md)
- [Ratify practice and graded assessment policy](../../rayesh-platform/issues/07-assessment-policy.md)

## Evidence

The Moodle 5.3.1 fixture verified hidden staging, a pinned Question Bank version and native formative feedback without a Gradebook contribution. It exercised literal short-answer grading and rejected a question type disabled in Moodle. The cutover fixture separately verified the Core release requirement and continued publication on a standalone installation. [Practice fixture](../../../tests/fixtures/practice_publication.php) · [Cutover fixture](../../../tests/fixtures/legacy_publication_cutover.php)
