# 27 · Publish transcript text and caption files

Status: done
Phase: 1
Roadmap: [P1-004](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-004--publish-accessible-transcript-and-reusable-knowledge-source)

## What to build

Let students with course access read an approved transcript and use its captions, and let teachers reuse it as a Source Revision.

## Acceptance criteria

- [x] Publish through a qualified native resource or viewer and validate approved WebVTT or SRT output.
- [x] Check audience and release rules, hide partial writes and reconcile retry to one Publication.
- [x] Demonstrate reuse by quiz generation and exclusion of teacher-only material from student surfaces.

## Blocked by

- [Reconcile interrupted and duplicate Publications](16-reconcile-publications.md)
- [Review and approve a corrected transcript](26-review-transcript.md)

## Evidence

The fixture published a native Moodle File with approved transcript text and WebVTT. Real learner HTTP requests verified hidden staging, published access, group denial, and native Resource capability denial for both files. FFprobe parsed the approved cue boundaries. The same release intent retained its resource and receipt on retry. Live source withdrawal blocked unfinished activation and preserved the published resource's original audience. An unrestricted released text became a distinct Source Revision and generated exact quiz evidence via the detached worker. [Native publication fixture](../../../plugins/local/rayeshcore/tests/fixtures/transcript_publication.php)
