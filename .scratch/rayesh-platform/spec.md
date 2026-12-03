# Rayesh Moodle Platform Specification

Status: ready-for-agent
Purpose: project-wide umbrella specification, ready for dependency-aware decomposition
Baseline: [Architecture and delivery roadmap](../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md)
Current evidence: [Moodle 5.3.1 qualification](../../docs/qualification/evidence/2026-12-01.md)

## Problem Statement

University teachers have valuable course resources in Moodle but must perform disconnected, repetitive work to turn them into transcripts, summaries, structured teaching resources, interactive activities, assessments, and student support. Existing AI tools can generate plausible content, but they frequently lose the connection to the exact source, bypass Moodle permissions, require a browser session to stay open, and provide weak guarantees around review, approval, publication, academic records, privacy, and recovery.

The existing AI Quiz Generator demonstrates a useful teacher workflow and native Quiz creation, but it trusts browser-submitted content at important boundaries, performs long work synchronously, conflates generation with release authority, and uses a legacy Question Bank category pattern that failed the Moodle 5.3.1 restore and migration qualification. Expanding that design independently for 18 capabilities would duplicate lifecycle, authorization, processing, and recovery logic.

Rayesh needs one Moodle-native educational production platform in which teachers can transform authorized course material into reviewed learning experiences, students can use published resources and a cited assistant, and university administrators can govern providers, privacy, cost, and operations. Moodle must remain authoritative for identity, access, official activities, assessment attempts, grades, and reports.

## Solution

Rayesh provides a unified Teacher Studio inside each authorized Moodle course. A teacher creates a Learning Package, selects Source References, defines an educational goal, and submits a durable Generation Job. The job binds immutable Source Revisions and a validated configuration, continues independently of the browser, and produces a schema-validated Artifact Revision with provenance and coverage evidence.

Authorized reviewers edit and approve an exact Artifact Revision. A separate Release Authorization binds that revision to a destination, audience, and settings. A publication coordinator creates the native Moodle object hidden, populates it through a qualified adapter, verifies it, rechecks current authority and policy, and activates it. Interrupted or repeated operations reconcile to the same Publication instead of creating duplicates or exposing partial content.

The first vertical release upgrades the existing assessment plugin and proves the shared platform through practice quizzes, graded quizzes, and essay questions. The next release adds transcription and a permission-aware student assistant. Later releases add teaching resources, qualified interactive content, and project-learning artifacts through the same source, job, revision, approval, publication, policy, privacy, and recovery contracts.

The 18 product capabilities are delivered in phases.

| Phase | Capabilities | Native outcome |
| --- | --- | --- |
| 0 | Practice quiz, graded quiz, essay questions | Moodle Quiz, Question Bank, Gradebook, and manual grading |
| 1 | Audio/video transcription, student assistant | Accessible transcript/captions and a native assistant activity |
| 2 | Glossary, lesson summary, lesson plan, automatic slides, mind map | Native Glossary, Page/Book, teacher-only artifacts, reviewed files, accessible visualization |
| 3 | Interactive lesson package, interactive video, flashcards, drag and drop, definition matching, crossword, word search | Qualified H5P/Content Bank or native activities and question types |
| 4 | Workshop/project ideas | Reviewed Assignment, Workshop, or Forum configuration |

## User Stories

1. As an editing teacher, I want to open Rayesh Studio from my course, so that I can create learning material without leaving Moodle.
2. As a delegated teaching assistant, I want Studio access to follow explicit capabilities, so that I can prepare content without receiving broader course authority.
3. As a student, I want teacher workspaces and drafts hidden from me, so that I see only released course material.
4. As a teacher, I want to group objectives, sources, artifacts, and publications in a Learning Package, so that a teaching unit remains understandable over time.
5. As a teacher, I want to resume packages and jobs from another browser session, so that long work is not tied to an open page.
6. As a teacher, I want to select only course sources I am authorized to use, so that generation respects Moodle access rules.
7. As a teacher, I want source eligibility, audience, revision, and extraction coverage shown before generation, so that I understand what evidence the result will use.
8. As a teacher, I want restricted teaching material classified by purpose, so that its derivatives are not accidentally released to students.
9. As a student, I want source access rechecked when content or citations are shown, so that a stale index cannot bypass current restrictions.
10. As a university administrator, I want source types, sizes, and destinations constrained by policy, so that ingestion remains governable and safe.
11. As a teacher, I want a new Source Revision recorded when source content changes, so that previously approved outputs are not silently rewritten.
12. As a teacher, I want dependent artifacts flagged when a source changes, so that I can decide whether to review and release an update.
13. As a teacher, I want an extraction failure reported explicitly, so that a source-grounded request never silently becomes general-topic generation.
14. As a teacher, I want to choose an educational intention and output type, so that the interface speaks in teaching terms.
15. As a teacher, I want each Generation Job to preserve its sources, configuration, policy version, and purpose, so that its result is auditable.
16. As a teacher, I want accepted jobs to survive browser, Moodle request, worker, and provider interruptions, so that I do not lose work.
17. As a teacher, I want to cancel eligible jobs, so that unwanted processing stops accepting results and avoids further work where possible.
18. As an administrator, I want per-installation, course, provider, and workload limits, so that one workload cannot exhaust institutional capacity or budget.
19. As an operator, I want generation, assistance, and long-media work isolated by concurrency budgets, so that a recording cannot starve student assistance.
20. As an operator, I want retries and provider fallbacks bounded by approved policy, so that failure recovery does not create uncontrolled cost or data transfer.
21. As an operator, I want late and expired Attempts rejected, so that stale workers cannot overwrite a newer result.
22. As a teacher, I want generated content validated against its feature schema, so that malformed provider output never becomes a draft or native activity.
23. As a teacher, I want provenance, coverage, and validation warnings beside a draft, so that I can review its educational basis.
24. As a reviewer, I want edits and regeneration to create a new Artifact Revision, so that earlier approvals remain historically accurate.
25. As a reviewer, I want concurrent edits detected, so that one person's work cannot silently overwrite another's.
26. As an authorized reviewer, I want to approve one exact Artifact Revision, so that approval cannot float to changed content.
27. As a delegated reviewer, I want approval authority separated from release authority, so that review does not grant publishing rights.
28. As an editing teacher, I want release settings validated against the target course, section, audience, and native permissions, so that publication matches my intent.
29. As an examination officer, I want formal assessment release governed independently from draft generation, so that academic control remains explicit.
30. As a teacher, I want partial publications to remain hidden, so that students never encounter an incomplete activity.
31. As a teacher, I want repeated publish actions to resolve to one native Moodle object, so that retries cannot create duplicate activities.
32. As an operator, I want a Publication receipt recorded as soon as a native identity exists, so that crashes can be reconciled safely.
33. As an administrator, I want release authority rechecked immediately before activation, so that a delayed job cannot publish after permission or policy revocation.
34. As a teacher, I want published native links returned to Studio, so that I can move from review to the actual course activity.
35. As a teacher, I want to generate a practice quiz whose Gradebook behavior is intentionally formative, so that practice does not affect official grades unexpectedly.
36. As a teacher, I want to generate a graded quiz with explicit marks, attempts, timing, feedback, availability, and group settings, so that the native assessment reflects my design.
37. As a teacher, I want essay questions released for native manual grading, so that AI does not assign official essay grades in the initial scope.
38. As a teacher, I want approved questions placed in a qualified Question Bank activity context, so that versioning, backup, restore, and reuse follow Moodle 5.3 semantics.
39. As a student, I want attempts, feedback, and grades handled by Moodle Quiz and Gradebook, so that academic records use familiar authoritative systems.
40. As a teacher, I want historical quiz identities, question versions, attempts, and grades preserved during migration, so that platform adoption cannot damage prior records.
41. As a teacher, I want a recording transcribed into timestamped segments, so that students can navigate lecture content efficiently.
42. As a reviewer, I want to play media from a transcript segment and correct Persian, mixed-language, scientific, and speaker text, so that the released transcript is accurate.
43. As a reviewer, I want missing or uncertain media ranges visible, so that partial coverage is never presented as complete.
44. As a teacher, I want an approved transcript published with accessible text and caption files, so that students can use the lecture in multiple ways.
45. As a teacher, I want the approved transcript available as a Source Revision for later assessments and assistance, so that one reviewed knowledge asset can be reused.
46. As a student, I want to open an Assistant Instance through ordinary course navigation, so that help remains part of the course experience.
47. As a teacher, I want each Assistant Instance scoped to selected approved sources and teaching modes, so that it follows my course design.
48. As a student, I want answers grounded in sources I may currently access, so that assistance respects course, group, activity, and source restrictions.
49. As a student, I want citations anchored to the evidence used, so that I can verify an explanation in the course material.
50. As a student, I want the assistant to abstain when evidence is insufficient, so that unsupported answers are not presented as course truth.
51. As a teacher, I want protected-assessment policy enforced on every assistant answer route, so that direct endpoints cannot bypass exam restrictions.
52. As a student with an accommodation, I want effective Moodle overrides and institutional policy applied to me, so that restrictions remain accurate and fair.
53. As a student, I want to access only my own Conversation history, so that private study interactions stay private.
54. As a teacher, I want no routine access to raw student conversations, so that teaching analytics do not imply surveillance.
55. As a student, I want citations and history revalidated after access changes, so that old messages cannot leak revoked content.
56. As a teacher, I want to create a reviewed glossary from approved sources, so that key terminology becomes a native Glossary activity.
57. As a teacher, I want to create a reviewed lesson summary, so that students receive a concise native Page or Book resource.
58. As a teacher, I want to create a teacher-only lesson plan, so that planning material does not become student content by default.
59. As a teacher, I want to generate and review slides before publishing a PPTX or PDF, so that presentation files preserve Persian text, equations, and attribution.
60. As a student, I want a mind map accompanied by an accessible text alternative, so that visual structure is not an accessibility barrier.
61. As a teacher, I want interactive output enabled only for qualified installed libraries, so that unavailable or unsafe H5P types are never advertised.
62. As a teacher, I want to preview and approve an interactive lesson package before Content Bank publication, so that generated interactions remain editable and intentional.
63. As a student, I want interactive video, flashcards, drag-and-drop, matching, crossword, and word-search activities to follow native completion and access rules, so that they behave consistently in my course.
64. As a teacher, I want formal matching and drag-and-drop assessment to use qualified native question types where appropriate, so that official assessment semantics remain reliable.
65. As a teacher, I want project ideas to include objectives, milestones, assessment criteria, and a reviewed destination choice, so that generated project work is instructionally complete.
66. As a teacher, I want Assignment, Workshop, and Forum publications handled by destination-specific adapters, so that their different participation and grading semantics are preserved.
67. As an administrator, I want provider, data region, data class, retention, module, and quota policy inherited from university through faculty to course, so that lower scopes cannot weaken institutional rules.
68. As an administrator, I want approved providers and fallbacks constrained by purpose and data class, so that protected data cannot reach an unapproved route.
69. As a privacy officer, I want each plugin to export and delete applicable personal data and coordinate backend cleanup, so that privacy requests cover derived copies and logs.
70. As a records owner, I want academic retention separated from discretionary draft and Conversation retention, so that deletion does not erase required university records.
71. As a support operator, I want redacted correlation across Moodle requests, Generation Jobs, Attempts, providers, and Publications, so that failures can be diagnosed without routine content logging.
72. As an operator, I want queue, lease, retry, provider, publication, index, and storage metrics, so that service health is observable.
73. As a course owner, I want source withdrawal and deletion propagated to pending work, retrieval, stored copies, and dependent Publications according to policy, so that access changes take effect predictably.
74. As a course owner, I want course backup and restore to remap native identities and create a new installation and course namespace, so that restored courses cannot read the original course's restricted data.
75. As an operator, I want unresolved restored mappings inactive until reauthorized, so that recovery fails safely.
76. As a teacher, I want Persian and English interfaces with correct RTL/LTR behavior, equations, academic terminology, and responsive layouts, so that the platform is usable in real university courses.
77. As a keyboard and screen-reader user, I want semantic controls, focus management, state announcements, captions, and sufficient contrast, so that Studio and student experiences are accessible.
78. As a pilot owner, I want release decisions based on verified permissions, preservation, recovery, privacy, quality, accessibility, workload, and support evidence, so that implementation alone is never treated as production acceptance.

## Implementation Decisions

- Moodle remains authoritative for identity, enrolment, roles, contexts, course structure, access restrictions, official activities, attempts, marks, completion, Gradebook, and assessment reports.
- Rayesh uses supported Moodle extension mechanisms and native APIs. Moodle core modifications are excluded.
- The existing assessment component identity is preserved while shared lifecycle and policy responsibilities move behind a core platform boundary.
- The Moodle plugin portfolio comprises a shared core and Studio, the existing assessment feature, a transcription feature, a native assistant activity, and later content and interactive feature families. Feature plugins register bounded handlers and adapters and do not bypass the core contracts.
- The processing backend begins as a modular TypeScript application deployed as an authenticated API and independently scalable worker pools.
- Durable processing uses PostgreSQL-backed jobs, fenced Attempts, leases, bounded retries, cancellation, idempotency, and reconciliation. The proposed initial queue mechanism remains subject to real database and concurrency qualification.
- Large processing inputs and results use private object storage with scoped, expiring access. Routine telemetry excludes source and student content.
- Cross-system identities include an authenticated installation namespace. Numeric Moodle identifiers alone never identify a tenant, course, user, or source across installations.
- Source ingestion resolves the real Moodle object, most-specific context, ownership, file area, audience, and current access. Browser-supplied IDs are lookup hints.
- Source Revisions are immutable and include content identity, provenance, coverage, extraction version, language, anchors, and policy classification.
- Processing and retrieval use only explicit eligible Source Revisions. Source revocation and policy changes are rechecked at use and release.
- Generated provider content is candidate data. Strict feature-specific schemas, size limits, sanitization, and provenance validation precede persistence or rendering.
- Artifact Revisions are immutable. Approval binds one exact revision and never grants release authority by itself.
- Release Authorization binds the approved revision, actor authority, destination, audience, native settings, and policy snapshot.
- Publication is coordinated through one adapter seam with validate, hidden creation, population, verification, activation, and reconciliation behavior.
- Native side effects are recorded incrementally. A unique publication key prevents duplicate native objects across clicks, retries, restarts, and reconciliation.
- Activation occurs only after verification and a current authorization and policy check. Partial objects remain hidden.
- New assessment publication uses Moodle 5.3 Question Bank activity contexts and explicit question version semantics. The legacy course-context bank pattern is prohibited for new content.
- Historical assessment repair is additive and identity preserving. Existing quiz URLs, native IDs, question versions, attempts, and grades are never recreated merely to attach new metadata.
- Practice and graded assessments have separate validated Gradebook and feedback semantics. Essay questions remain manually graded in the initial assessment release.
- Retrieval starts with permission-filtered PostgreSQL full-text search and vector search, bounded to approved Source Revisions. The embedding and normalization configuration is qualified against Persian and mixed-language material.
- The assistant is a native Moodle activity. Eligibility is resolved for the current student before retrieval and rechecked before answer release. Conversations belong to the student and one Assistant Instance.
- Long media, ordinary generation, and interactive assistance have separate queues or concurrency budgets.
- Later interactive capabilities use qualified installed H5P libraries or native Moodle types. Rayesh does not implement its own H5P runtime.
- Policy is inherited from university to faculty/category to course. The effective rule is the intersection of applicable policies and current Moodle permissions. A lower scope cannot weaken a higher-level prohibition.
- Personal-data export, deletion, retention, and backend cleanup integrate with Moodle privacy behavior. Required academic record retention remains distinct from discretionary drafts and Conversations.
- Moodle 5.3.1 is the first reproducible compatibility lane. Additional lanes depend on the university deployment inventory.
- Phase release gates require observed evidence and accountable approval. Future-phase implementation may be specified earlier, but production progression depends on qualification of the shared foundation.

## Testing Decisions

- Tests assert externally observable behavior and authoritative state. They do not duplicate private workflow branches or provider prompts.
- The highest product seam is the Moodle browser journey across real roles, course contexts, groups, availability, native activities, reports, privacy actions, backup, and restore.
- The highest processing seam is the authenticated versioned API exercised through Moodle task dispatch and reconciliation against a real PostgreSQL job store and object storage substitute or qualified service.
- The highest mutation seam is the publication coordinator observed through real native Moodle objects, visibility, Question Bank versions, Quiz attempts, Gradebook records, and idempotent recovery.
- Permission tests cover forged identifiers, cross-course and cross-installation access, group and availability rules, revoked roles, direct endpoint calls, and delayed release.
- Job tests cover duplicate submission, simultaneous workers, lease expiry, stale Attempt completion, cancellation, provider uncertainty, bounded retry, crash recovery, and queue saturation.
- Publication fault tests stop after every non-atomic side effect, then retry and reconcile. The expected outcome is one hidden or correctly active native identity with an explicit recovery state.
- Migration fixtures include legacy plugin mappings, course-context bank categories, valid Question Bank activity contexts, multiple versions, finished attempts, manual grading, Gradebook history, and already-restored courses.
- Preservation tests compare scoped table counts and hashes before and after additive migration and full-site recovery. Course restore is evaluated semantically because restored native identifiers change.
- Source lifecycle tests cover replacement, access narrowing, deletion, pending jobs, derived indexes, citations, published artifacts, and required historical retention.
- Retrieval tests use multiple installations, courses, groups, source audiences, revisions, tombstones, and mid-turn revocation. Every returned segment and citation must belong to the current eligible set.
- Assistant tests cover grounded answers, abstention, citation support, prompt injection, protected assessments, accommodations, history ownership, privacy, and provider failure.
- Transcription tests use consented representative Persian, mixed-language, scientific, noisy, and partial media. Quality thresholds for words, terminology, timestamps, coverage, and captions are agreed before release.
- Interactive-content tests run against each installed library version and verify schema, preview, publication, accessibility, completion, grading where applicable, backup, and restore.
- Accessibility acceptance covers keyboard navigation, focus, semantic labels, screen-reader announcements, captions, contrast, RTL/LTR mixing, equations, and desktop/tablet/mobile web.
- Operational qualification uses representative workload, real queue/database behavior, quotas, pool isolation, provider outage, storage growth, recovery drills, alerts, and documented support ownership.
- Synthetic data establishes mechanical correctness. Educational quality and production release require authorized representative university data and human review.
- Existing prior art includes the Moodle 5.3.1 synthetic publication and preservation fixture, native Quiz and Gradebook records, course backup/restore, and separate-instance full-site recovery. The legacy Question Bank finding remains a blocking migration case.

## Out of Scope

- Replacing Moodle authentication, course management, grade calculation, quiz delivery, official submission workflows, or the H5P runtime.
- Moodle core modifications or fragile theme DOM injection.
- Automatic AI grading of essay responses in the initial assessment release.
- Unreviewed autonomous publication or AI-controlled Moodle mutation.
- Treating every course file as eligible for student retrieval.
- Arbitrary URL ingestion or direct provider access from student browsers.
- A separate external AI LMS as the primary product.
- A standalone product for non-Moodle customers and unrestricted multi-tenant hosting.
- A guarantee that students cannot use external AI during assessments.
- Native Moodle App support until a separate client qualification decision is made.
- Calendar, staffing, cost, capacity, or service-level promises before the deployment and pilot evidence exists.
- Implementation of every H5P content type before its library, version, security, accessibility, reporting, and restore behavior is qualified.

## Further Notes

This umbrella specification is ready for decomposition into phase and vertical-journey tickets. It is not a single implementation ticket. The accepted roadmap remains the detailed architecture and delivery baseline. The [Wayfinder map](map.md) tracks decisions requiring deployment owners, institutional policy, experiments, or later-phase evidence.

The selected test seams come from the accepted architecture and current qualification evidence. Before implementation tickets are accepted, responsible owners should confirm that Moodle user journeys, the authenticated processing contract, and native publication/recovery are the project-level acceptance seams.

The current checkout implements only the legacy assessment prototype. The shared core, backend processing domain, transcription feature, assistant activity, and later feature families described here are target behavior.
