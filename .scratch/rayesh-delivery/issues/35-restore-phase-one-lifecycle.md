# 35 · Restore and recover the integrated Phase 1 lifecycle

Status: done
Phase: 1
Roadmap: [P1-010](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-010--complete-lifecycle-restore-and-operational-resilience)

## What to build

Let Moodle operators recover or restore transcript, retrieval and assistant workflows with scoped data.

## Acceptance criteria

- [x] Remap approved source references, rebuild eligible indexes and default to preserving Conversation privacy during a course copy.
- [x] Exercise worker restart, provider outage, missing media, unresolved mappings and cleanup.
- [x] Show long media and assistant work respect measured workload budgets.

## Local evidence

- Native Moodle restore preserved Assistant configuration and kept restored transcript resources hidden until a fresh destination approval. The destination rebuilt a scoped PostgreSQL index with fresh Source identities. Conversation history stayed private to the original course. [Restore fixture](../../../plugins/mod/rayeshassistant/tests/fixtures/course_restore.php)
- The processing and native fixtures exercised outage recovery, omissions, unresolved references, withdrawal, and concurrent media, quiz and search workloads. [Pilot evidence](../../../docs/qualification/phase-one-pilot.md)
- Legacy archives without identifiable transcript provenance require a separate inventory. [Archive follow-up](../../rayesh-follow-up/issues/08-audit-unclassifiable-course-archives.md)

## Blocked by

- [Restore courses without source or publication leakage](20-restore-isolated-course.md)
- [Recover and isolate transcription processing](25-recover-media-jobs.md)
- [Publish transcript text and caption files](27-publish-transcript-captions.md)
- [Revoke, tombstone, and rebuild indexed knowledge](29-rebuild-revoked-knowledge.md)
- [Add and configure a native Assistant Instance](30-configure-assistant-instance.md)
- [Persist private Conversation history](34-persist-private-history.md)
