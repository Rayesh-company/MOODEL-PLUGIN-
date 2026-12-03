# 31 · Answer with authorized citations or abstain

Status: done
Phase: 1
Roadmap: [P1-007](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-007--deliver-scoped-cited-assistant-answer-workflow)

## What to build

Let an enrolled student get a grounded answer or a clear abstention in Persian or English.

## Acceptance criteria

- [x] Use only the current eligible source set and cite exact accessible locations.
- [x] Validate support for released claims, and abstain with insufficient evidence or missing eligible sources.
- [x] Verify the local activity journey, restricted rendering and processing-error behavior with the synthetic corpus.

## Blocked by

- [Revoke, tombstone, and rebuild indexed knowledge](29-rebuild-revoked-knowledge.md)
- [Add and configure a native Assistant Instance](30-configure-assistant-instance.md)

## Evidence

The native Moodle form returned exact Persian and English passages through the authenticated PostgreSQL index. Citations link to the native File and identify precise time ranges. Unsupported questions abstained, processing outage returned an explicit unavailable outcome, and other groups and courses received no source content. The local answer is extractive and uses no external model. [Assistant fixture](../../../plugins/local/rayeshcore/tests/fixtures/assistant_answer.php)
