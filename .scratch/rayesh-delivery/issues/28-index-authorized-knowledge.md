# 28 · Index approved knowledge with live authorization filters

Status: done
Phase: 1
Roadmap: [P1-005](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-005--establish-permission-aware-knowledge-indexing-and-retrieval)

## What to build

Let eligible teachers and students retrieve anchored course evidence from approved sources.

## Acceptance criteria

- [x] Index exact Source Revisions and anchors with course and installation scope. Qualify Persian normalization, FTS and sparse vector ranking against the synthetic corpus.
- [x] Check live student-specific source eligibility before lookup and return eligible segments and anchors only.
- [x] Verify denied groups, teacher-only and protected material, and cross-course or cross-installation sources.

## Blocked by

- [Propagate source withdrawal and policy changes](18-propagate-source-withdrawal.md)
- [Implement privacy export, deletion, and retention](19-honor-privacy-requests.md)
- [Publish transcript text and caption files](27-publish-transcript-captions.md)
- [Ratify knowledge retrieval and citation policy](../../rayesh-platform/issues/09-retrieval-policy.md)

## Evidence

The Moodle and PostgreSQL fixtures verified Arabic-form Persian matching while preserving original text and time anchors in citations. Moodle checked the original approved release scope and native actor access. A deliberate native widening of the group File, suspended student enrollment, source withdrawal, changed native bytes and other courses produced no unauthorized hits. PostgreSQL verified installation fencing, exact tuples and a safe unavailable response for incomplete coverage. The local vector score uses sparse lexical terms. [Moodle retrieval fixture](../../../plugins/local/rayeshcore/tests/fixtures/course_knowledge.php) · [Backend integration tests](../../../backend/test/processing.test.ts)
