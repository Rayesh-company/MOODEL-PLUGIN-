# Moodle source provenance implementation plan

**Goal** — Prepare Moodle-managed text and run existing Open Notebook Transformations with source-revision permissions enforced throughout the operation.

1. Test the managed preparation and result routes against real Moodle with two synthetic source revisions. Test the same result under two teacher sessions, withdraw one contributing permission, and verify that preview and download fail for that teacher.
2. Add the Moodle result and dependency tables. Resolve every contributing reference in the same course and notebook. Use bounded full UTF-8 preparation, with earlier revisions unavailable after replacement. Accept completed results only from the private gateway and only if the Moodle session can still use every original revision.
3. Connect the gateway to the pinned Open Notebook Transformation API. Send the prepared Moodle text using the administrator’s selected definition and assigned model. Verify the definition revision before accepting the result. Exercise success, permission withdrawal during the model call, and a failed provider. Add the picker and result list to the existing Sources column.

PDF and media preparation, indexing, and the native File release follow the permission and preparation boundaries in the [Moodle Plus build specification](../../../.scratch/moodle-plus/spec.md).

## Verification

- A Moodle 5.3.1 integration test checked the current source rights before preparation, before provider dispatch, after generation, and during result preview and download. Revoking one contributing file blocked the combined result while the result from a different authorized file remained available. Replacing the original prevented access to results tied to its retired revision.
- The integration test also covered a changed Transformation definition, a failed provider, and rejected public writes to the private result endpoint. Both frontend builds passed TypeScript and the Moodle database structure check passed.
- Edge exercised the Sources picker through the real pinned Open Notebook Transformation engine with a local synthetic OpenAI-compatible provider. Two Moodle texts reached the provider, the stored result identified the model and definition revision, and revocation withdrew a co-teacher’s open result and download.

To run the Moodle integration test, use the existing two-course fixture and configure its private gateway secret as described in the [deployment guide](../../../gateway/README.md).

```sh
node tests/moodle_plus_provenance.mjs http://127.0.0.1:18880 2 moodleplus-entry-web http://127.0.0.1:18881
```
