# Moodle course file import

**Goal** — Add File and Folder resources to the pinned Open Notebook Sources view using Moodle-owned revision references.

1. Seed native File and Folder activities in two disposable Moodle courses. Test catalog access, same-course sharing, cross-course denial, exact bytes, CSRF, permission withdrawal, and replacement. Confirm the test fails against the previous plugin.
2. Add a Moodle-owned reference for each attached file revision and a course endpoint for selecting, attaching, previewing, downloading, and removing references. Apply the owning module’s view and availability rules before consulting its stored files. Use the exact authorized stored file for delivery, including a bounded text preview. Keep references idempotent on retry.
3. Add a Moodle picker and file cards to the existing Sources UI. Test the normal course entry against the pinned application. Verify direct uploads and ensure Moodle file bytes stay outside the upstream index until retrieval and generation have complete source provenance checks.

The first deliverable exposes managed source previews and downloads. The work on preparation, generated artifacts, and the native File release is covered by the [Moodle Plus build specification](../../../.scratch/moodle-plus/spec.md).

## Implementation and verification

- The Moodle endpoint rechecks course membership, activity visibility, and the owning File or Folder module’s view permission. Each reference records the module, stored file ID, and content hash. Downloads stream the authorized stored file as an attachment. Plain-text excerpts are bounded and rendered as text. External repository aliases stay outside this path because they can change behind a stored reference. [Moodle File API](https://moodledev.io/docs/5.3/apis/subsystems/files)
- The Sources library and the notebook Sources menu share the **Add from Moodle** picker. Teachers select an existing notebook and a File or one file inside a Folder. Linked files can be previewed, downloaded, or removed from the notebook. Managed bytes are delivered by Moodle and remain outside the Open Notebook search index. Preparation and derived results need their own provenance checks before they can use these references.
- The Moodle 5.3.1 fixture verified permission withdrawal, same-course sharing, cross-course denial, exact download bytes, replacement, concurrent attach, and CSRF. The plugin upgrade passed Moodle’s schema check. Edge exercised both Sources entry points, a Persian text excerpt, withdrawal during an open preview, and direct upload.

To rerun the HTTP fixture checks, copy `tests/fixtures/moodle_files.php` to `/tmp/moodleplus-files-fixture.php` in the disposable two-course Moodle container, then run:

```sh
node tests/moodle_plus_files.mjs http://127.0.0.1:18880 2 3 moodleplus-entry-web
```
