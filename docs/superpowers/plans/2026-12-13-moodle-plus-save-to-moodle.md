# Save to Moodle implementation plan

**Goal** — Create and release a native Moodle File from a protected Transformation result in the current course.

1. Test native stage and release through Moodle. Verify separate teacher and student permissions, the selected section, an empty hidden File, retries, source revocation and release of the original bytes.
2. Add a Moodle-owned export receipt and write the File using the native Resource module. Save one hidden draft per output. During release verify the output digest, upstream source permissions, current Moodle visibility permissions, and the original draft identity. Populate the resource and change visibility in the same transaction.
3. Add the Save to Moodle dialog to Open Notebook result previews. Show available course sections and the native File link, then require an explicit release action. Validate the flow in a browser against a disposable course.

The native File follows Moodle’s course and section access after release. The [Moodle Plus specification](../../../.scratch/moodle-plus/spec.md) defines the approval and source-permission requirements.

## Verification

- The Moodle 5.3.1 integration test verified the selected section and an empty native File with hidden visibility. Staging and release retries reused the same activity. A release retry honored a later visibility change made in Moodle.
- Moodle denied release after a source permission withdrawal, after removing the actor's activity visibility capability, and after showing the empty draft from Moodle. None of those attempts populated the native File. The authorized release served the exact reviewed bytes to an enrolled student through Moodle's File resource.
- Edge exercised the Open Notebook result preview and the two explicit actions in the Save to Moodle dialog. A non-editing teacher retained the protected preview and an editing teacher staged the draft, encountered a release denial after revocation, then released it after permission was restored.

Run the HTTP integration against the disposable fixture after configuring its gateway secret as described in the [deployment guide](../../../gateway/README.md).

```sh
node tests/moodle_plus_export.mjs http://127.0.0.1:18880 2 moodleplus-entry-web
```
