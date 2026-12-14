# Moodle Plus Persian Implementation Plan

**Goal** — Teachers can choose **فارسی** from the workspace Language menu and complete Moodle Plus tasks in Persian.

**Architecture** — The Moodle Plus gateway adds a typed Persian catalog to the pinned Open Notebook build. The workspace language setting controls the translated interface and direction, including the Moodle-only panels.

**Tech stack** — Open Notebook, Next.js, i18next, Radix, Python overlay builder.

**Spec** — [Moodle Plus build specification](../../../.scratch/moodle-plus/spec.md), especially the Persian and narrow-width launch acceptance criteria.

## 1. Add فارسی to the workspace

- [x] Create `gateway/overlay/fa.ts` with the full English catalog shape. Keep interpolation names and plural keys aligned with the pinned catalog. Use plain Persian school terminology and short, actionable messages.
- [x] Install the catalog through `gateway/prepare_open_notebook.py` and register `fa` with the native label **فارسی**. Accept browser preferences such as `fa-IR` and keep using the existing saved choice.
- [x] Use **دفترچه** for Notebook, **منبع** for Source, **تبدیل محتوا** for Transformation, **پیش‌نویس آزمون** for Quiz Draft, and **الگو** for a reusable quiz Profile.
- [x] Build a fresh overlay and run the pinned frontend locale key and interpolation tests.

## 2. Make Persian work right to left

- [x] Set the document language and direction from the resolved workspace locale. Pass the same direction to Radix so menus and selects handle alignment and keyboard navigation. Restore left-to-right layout after switching to English.
- [x] Align the sidebar, menus, source columns and dialog controls with logical CSS. Keep URLs, timecodes and other fixed-format inputs readable alongside Persian. Format displayed dates through the Persian date locale.
- [x] Exercise the picker with a keyboard on desktop and at 390 CSS pixels. Verify persistence after refresh, browser detection, both text directions, and page width.

## 3. Carry the language through Moodle workflows

- [x] Use the workspace locale for Moodle file import, PDF and recording preparation, transformations, quiz review and publication, and saving results to Moodle. Use the existing Persian panel dictionaries and align their terms with the workspace catalog.
- [x] Keep quiz output language independent from workspace language. In a Persian workspace, verify that a teacher can request English questions and that the request retains their Persian learning objective.
- [x] Run the frontend type checker and smoke-test the localized controls with a Moodle response in English to confirm the workspace preference wins.

## Verification

- Exported the pinned Open Notebook revision with the Moodle Plus overlay. TypeScript and the production frontend build passed.
- The locale checks confirmed all 995 keys and their interpolation placeholders. Display dates use the Solar Hijri calendar in Persian. The same date appears as **۲۲ آذر ۱۴۰۵** in Persian and **Dec 13, 2026** in English.
- Chromium exercised keyboard selection and refresh on desktop, browser detection of `fa-IR` at 390 CSS pixels, and both text directions. With a simulated English Moodle response, the import and PDF controls stayed Persian. The quiz request honored a separately selected English output language.
- The full frontend suite reported 601 passes and the same five failures reproduced on the existing overlay. The failures concern legacy sidebar controls, routing chat authentication back to Moodle, and the unused sign-out translation. All five gateway tests passed.
