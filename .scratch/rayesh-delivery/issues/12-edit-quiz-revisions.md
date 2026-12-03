# 12 · Edit and regenerate immutable quiz revisions

Status: done
Phase: 0
Roadmap: [P0-007](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-007--deliver-resumable-teacher-studio-and-draft-review)

## What to build

Let a reviewer edit, remove or regenerate quiz material and see previous revisions.

## Acceptance criteria

- [x] Persist edits and regeneration as new immutable Artifact Revisions while keeping an authorized history.
- [x] Detect stale edits and explain the conflict. Keep teacher changes intact when a job completes.
- [x] Verify a revision can be recovered after reload and generation has no publication side effects.

## Blocked by

- [Resume quiz review through Teacher Studio](11-resume-studio-review.md)

## Evidence

The editing teacher's real Moodle form preserved editable scientific text and recovered the current revision when a stale form was submitted. The verified HTTPS Moodle and PostgreSQL fixture exercised successful regeneration and a delayed regeneration result after teacher edits. The latter wrote no revision. The editor fixture verifies immutable deletion and revision history. [Editor fixture](../../../plugins/local/rayeshcore/tests/fixtures/draft_editor.php)
