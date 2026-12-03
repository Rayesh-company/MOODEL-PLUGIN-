# 34 · Persist private Conversation history

Status: done
Phase: 1
Roadmap: [P1-009](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-009--persist-conversation-ownership-history-and-privacy)

## What to build

Let a student resume a private Conversation with safe citation and source access.

## Acceptance criteria

- [x] Use per-user and per-instance authorization. Keep teacher access limited to the approved restricted-support process.
- [x] Revalidate citations and apply history redaction after source access changes.
- [x] Verify Moodle export, deletion, retention, backend cleanup and redacted diagnostics.

## Blocked by

- [Implement privacy export, deletion, and retention](19-honor-privacy-requests.md)
- [Answer with authorized citations or abstain](31-answer-with-citations.md)

## Evidence

Real Moodle learner sessions verified private activities and owners separately, exact citation replay when eligible, redaction after access changes, and retention expiry. The stored citations contain anchor identifiers instead of source text. Moodle Privacy verified a real export ZIP and single-user, bulk and context deletion. The Assistant consumes transient backend retrieval without creating conversation Jobs or copies. [Privacy fixture](../../../plugins/mod/rayeshassistant/tests/fixtures/history_privacy.php)
