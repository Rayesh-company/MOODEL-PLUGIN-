# Interactive practice in a Moodle course

Create Flashcards, Reflection Questions or a Mind Map from attached Moodle sources in a course notebook. Open the transformation result, review the content and select **Save to Moodle**. Choose the section, name the Page and save the hidden draft. The draft stays empty until the teacher selects **Release Page**.

Flashcards let students mark an answer for review, practice just the marked cards and return to the full deck. Marks last for the current page session. Reflection Questions let students reveal an optional hint for each question. Use Quiz for graded responses.

Mind Maps start with all branches expanded. Students can collapse each branch independently by clicking its heading or pressing Enter or Space while it has focus. Each main point and supporting detail can have its own excerpt. Returning from the excerpt takes the student to that point in the map.

The optional evidence checkbox starts cleared. When enabled, each expanded item includes a link to a short source excerpt. The excerpt leads to the native File activity or the selected file in a Moodle Folder. The student must have access to the released Page and all current source revisions for this result. A missing attachment, changed file, inaccessible dependency or ambiguous filename makes the excerpt unavailable. The Page itself follows Moodle's own visibility and access restrictions.

The released activity is a snapshot. Hiding a source later does not remove explanations or answers from the Page. Hide the Page in Moodle if the practice content should also become unavailable. Retrying release keeps the original Page and evidence choice. Answers are in the document and can be expanded freely. Use a native Quiz for assessed work.

Previously generated Study Guides remain available. Existing File publications retain their format. Direct notebook source insights without Moodle attachments remain in the teacher workspace. Other transformations still use the File export.

## Verification

Run `php tests/moodle_plus_study_pages.php /path/to/moodle/config.php` in the Moodle installation. After deploying new plugin classes, refresh Moodle caches and rebuild the course workspace using the overlay.

For an integration check, stage one result of each kind with a test teacher and verify that an enrolled student cannot open any draft. Release the Mind Map with evidence and another result without it. Check a branch excerpt and a child excerpt, including the original file and return links. Hide the original in Moodle and verify that the excerpt becomes unavailable while the practice Page stays readable. Confirm that the second Page exposes no evidence and neither activity grants access to the workspace.
