# 15 · Publish graded quizzes and essay questions

Status: done
Phase: 0
Roadmap: [P0-009](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-009--publish-assessment-through-qualified-native-adapter)

## What to build

Let a teacher publish a graded assessment and manually grade essay responses through Moodle.

## Acceptance criteria

- [x] Bind approved question versions and validate marks, grade scale, attempts, timing, feedback, groups and availability.
- [x] Verify native Gradebook and manual grading after real student attempts and after a question receives a new version.
- [x] Return an explicit unsupported outcome for incompatible native types or settings.

## Blocked by

- [Publish a hidden native practice quiz](14-publish-practice-quiz.md)

## Evidence

An enrolled student in the approved group completed a native quiz. The automatic question scored 2.5/2.5 and the teacher assigned 6/7.5 through Moodle's essay grading form. Quiz and Gradebook both recorded 17/20. Moodle enforced the group restriction and after-close feedback. A new bank version and publication retry preserved the approved essay rubric, prior attempt and marks. [Graded publication fixture](../../../tests/fixtures/graded_publication.php)
