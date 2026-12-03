# 21 · Qualify the bilingual accessible teacher journey

Status: done
Phase: 0
Roadmap: [P0-014](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-014--verify-bilingual-accessible-teacher-experience)

## What to build

Let representative teachers complete assessment creation, review, release and recovery in Persian and English.

## Acceptance criteria

- [x] Exercise mixed RTL and LTR, equations, native forms, mobile web layouts and terminology.
- [x] Verify keyboard use, focus, sampled contrast and screen-reader status markup in the local supported theme and course format.
- [x] Record synthetic teacher results and outstanding release qualification work with evidence.

## Blocked by

- [Resume quiz review through Teacher Studio](11-resume-studio-review.md)
- [Publish graded quizzes and essay questions](15-publish-graded-and-essay.md)
- [Reconcile interrupted and duplicate Publications](16-reconcile-publications.md)
- [Decide supported client scope](../../rayesh-platform/issues/13-client-scope.md)

## Evidence

Playwright completed the editing-teacher journey on Moodle Boost and Topics in both languages at 1280 and 390 pixels. It checked the native Quiz preview and repeat release, exact mixed-script equation text, visible keyboard focus, native labels, retained invalid-form input, status markup and 5.36:1 contrast for sampled actions. The provider-independent browser fixture supplied a deterministic completion. The processing fixture separately used a real detached worker. Spoken assistive-technology output and observation of representative teachers remain part of contracted deployment qualification. [Browser fixture](../../../tests/browser/teacher_accessibility.cjs)

When a teacher submitted zero question types or more types than questions, the localized error kept focus and retained the selected source, language, title, count and question types. The browser fixture also verified that a Moodle-disabled question type could not be queued.
