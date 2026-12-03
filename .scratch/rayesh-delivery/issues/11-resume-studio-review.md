# 11 · Resume quiz review through Teacher Studio

Status: done
Phase: 0
Roadmap: [P0-007](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-007--deliver-resumable-teacher-studio-and-draft-review)

## What to build

Let a teacher return from another browser session to an existing Learning Package and its quiz draft.

## Acceptance criteria

- [x] Use the native course navigation and present Overview, Sources, Create and Library with current job and draft states.
- [x] Show provenance, useful error states, the intended action and authorized native links.
- [x] Verify role-gated access, browser-independent resume, and access to both Persian and English views.

## Blocked by

- [Create shared Artifact records and map legacy metadata](06-map-legacy-artifacts.md)
- [Submit and resume one durable Generation Job](07-submit-durable-job.md)
- [Generate a validated source-grounded quiz draft](10-generate-quiz-draft.md)

## Evidence

Real Moodle HTTP checks passed for creating a course Learning Package, resuming it in an independent teacher session, validating plain-text input, and denying an enrolled learner. Authenticated teacher review served the persisted draft with its exact quote and localized True answer in both English LTR and Persian RTL. [Local acceptance](../local-acceptance.md)
