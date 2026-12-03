# 33 · Enforce protected-assessment restrictions

Status: done
Phase: 1
Roadmap: [P1-008](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-008--enforce-assessment-protection-and-student-specific-access)

## What to build

Apply the university's protected-assessment rules to each student's assistant requests.

## Acceptance criteria

- [x] Resolve approved Moodle assessment windows, effective attempts, overrides, restrictions and accommodations per student.
- [x] Verify the same policy at every answer entry point and at release if permission changes.
- [x] Exercise restricted, accommodated and ordinary learning scenarios with explicit outcomes.

## Blocked by

- [Publish graded quizzes and essay questions](15-publish-graded-and-essay.md)
- [Add and configure a native Assistant Instance](30-configure-assistant-instance.md)
- [Answer with authorized citations or abstain](31-answer-with-citations.md)
- [Ratify protected-assessment restrictions](../../rayesh-platform/issues/10-exam-restrictions.md)

## Evidence

The Moodle fixture checked visible graded and practice quizzes, native group and individual overrides, overdue grace, official attempt limits, later attempts and group access. An eligible active graded quiz blocked the direct answer before retrieval. Opening such an assessment before answer release suppressed buffered evidence. The policy checked native attempts without submitting them or changing their grades. [Protected assessment fixture](../../../plugins/mod/rayeshassistant/tests/fixtures/assessment_policy.php)
