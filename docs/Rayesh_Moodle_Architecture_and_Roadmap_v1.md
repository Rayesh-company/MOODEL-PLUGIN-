# Rayesh × Moodle — Architecture, Product Specification and Delivery Roadmap

**Version:** 1.0 — consolidated engineering baseline\
**Purpose:** Canonical project context for the Rayesh team and its Wayfinder / RPM development workflow\
**Status:** Selected planning baseline; implementation and deployment qualification pending\
**Language:** English, with Persian UI terminology where useful

> **Document note:** This single Markdown file reconstructs the architecture and delivery pack from the visible project conversation. The earlier Word document and ZIP could not be retrieved, so this is not a byte-for-byte conversion of those files. Ticket details and templates below are consolidated planning proposals. No repository changes or runtime tests were performed in preparing this Markdown version. All implementation tickets start as **Not started**.

## Reading order

1. [Destination and product principles](#1-destination-and-product-principles)
2. [Research and current-state evidence](#2-research-and-current-state-evidence)
3. [Target system architecture](#3-target-system-architecture)
4. [Domain model and data ownership](#4-domain-model-and-data-ownership)
5. [UX, information architecture and university roles](#5-ux-information-architecture-and-university-roles)
6. [Integration contracts and reliability](#6-integration-contracts-and-reliability)
7. [Security, privacy and institutional governance](#7-security-privacy-and-institutional-governance)
8. [Phase 0 — Upgrade the existing quiz plugin](#8-phase-0--upgrade-the-existing-quiz-plugin)
9. [Phase 1 — Transcription and student assistant](#9-phase-1--transcription-and-student-assistant)
10. [Roadmap for all 18 capabilities](#10-roadmap-for-all-18-capabilities)
11. [Architecture decision records](#11-architecture-decision-records)
12. [Phase 0 tickets](#12-phase-0-tickets)
13. [Phase 1 tickets](#13-phase-1-tickets)
14. [Qualification and release gates](#14-qualification-and-release-gates)
15. [Wayfinder and RPM delivery workflow](#15-wayfinder-and-rpm-delivery-workflow)
16. [Reusable engineering templates](#16-reusable-engineering-templates)
17. [Initial Wayfinder map](#17-initial-wayfinder-map)
18. [References and limitations](#18-references-and-limitations)

---

## 1. Destination and product principles

### 1.1 Product mission

Build a scalable, reliable, modular suite of university educational plugins on top of Moodle. Rayesh should transform existing course materials into reviewed learning resources, interactive activities, assessments and intelligent tutoring, while Moodle remains the authoritative learning management system.

The user should experience one university platform, not a separate AI website embedded in an LMS. Teachers work within their courses. Students learn through ordinary course resources and activities. Institutional administrators govern access, models, privacy, cost and operations centrally.

The primary product decision is:

**A Moodle-native plugin suite, shared domain services and teacher Studio, and independently scalable AI processing workers. Establish the foundation by refactoring the existing quiz plugin in Phase 0. Add transcription (Module 03) and the intelligent student assistant (Module 15) in Phase 1. Extend the remaining capabilities through those same contracts.**

### 1.2 What success looks like

A professor opens an existing course, selects a lecture recording and related notes, requests a transcript, reviews and corrects it, approves the exact revision, publishes an accessible learning resource, generates a practice or graded quiz using the same approved knowledge, and configures a student assistant. A student then opens the course and receives a cited explanation of the lecture, subject to that student's permissions and the professor's teaching policy.

The same flow must handle interruption, retries, source replacement, group restrictions, role changes, course restore and provider failure. A polished demonstration without these behaviors is not evidence of a reliable university platform.

### 1.3 Product and engineering principles

- **Moodle owns academic authority:** users, enrolments, roles, contexts, course structure, official activities, assessment attempts and grades.
- **Source-first:** start with authorized course content and educational objectives, not a blank prompt.
- **Human approval:** generated material remains a draft until an authorized reviewer approves its exact revision. Publishing is separately authorized.
- **Modular by responsibility:** product capabilities need not correspond one-to-one to installable Moodle plugins, processes or menu items.
- **Reuse Moodle:** native Quiz, Question Bank, Gradebook, resources, activity lifecycle, Content Bank and qualified H5P libraries wherever suitable.
- **No Moodle core modifications:** use supported hooks, APIs, forms, templates, events, tasks, backup and privacy integration.
- **Asynchronous processing:** long model/media operations never block ordinary course-page rendering or rely on an open browser session.
- **Deep modules:** centralize complicated invariants behind small domain interfaces. Avoid repeating permission, lifecycle, completion or retry logic in each UI/controller/worker.
- **Explicit evidence:** provenance, processing coverage, immutable revisions, approvals, publication receipts and verification artifacts.
- **Least privilege and privacy by default:** source access, generation rights, publication, analytics and administration are separate privileges.
- **Persian-first quality:** full RTL, bilingual text, scientific terminology, equations, tables, accessibility and responsive browser support.
- **Incremental delivery:** complete vertical journeys, qualify them under real conditions, then expand.

### 1.4 Scope boundaries

Rayesh does not replace Moodle authentication, course management, grade calculation, quiz delivery, official submission workflows or H5P runtime. It does not guarantee prevention of external AI use during exams. It does not automatically make all course files eligible for student retrieval. A standalone product for non-Moodle customers, unrestricted multi-tenant hosting and native Moodle App support require separate product and qualification decisions.

---

## 2. Research and current-state evidence

### 2.1 Nolej: UX inspiration, not an architecture to clone

Reference: [Nolej resources](https://fr.nolej.education/resources/) and [Nolej](https://nolej.io/). The original French URL was inaccessible during the earlier review; alternative official Nolej documentation was used at that time. The prior review described source-first onboarding, choice of learning objectives and activity outputs, editing before delivery, and configurable student tutoring. It also identified LTI 1.3 as the current integration approach rather than relying on the former native local Moodle plugin.

Adopt the educational flow: source → configure → generate → review → publish → use. Adapt it to existing Moodle identity and course materials. Native integration is selected for deeper control of Moodle resource permissions, assessment semantics, publishing, lifecycle and course contexts. LTI remains a possible integration route for other environments, not the primary architecture for this project.

### 2.2 Existing quiz plugin: keep the useful seams

Repository: [Rayesh-company/MOODEL-PLUGIN-](https://github.com/Rayesh-company/MOODEL-PLUGIN-). The earlier review inspected the `main` branch, including snapshot `75aa81f05b7dee84b156d841fe6b70ce5548897b` for selected files. Reconcile this with the actual checkout at the start of Phase 0.

| Existing file | Observed behavior | Implication |
|---|---|---|
| `version.php` | Component `local_aiquizgen`, version `2026101900`, requires `2026100500`, alpha maturity | Retain component identity; qualify version baseline |
| `db/access.php` | Course-level `view`, `generate` and system-level `manage` | Separate generation, review, approval, release, reporting and policy capabilities |
| `classes/hook_callbacks.php` | Course secondary-navigation hook gated by generation permission | Reuse supported navigation; consolidate entry into Studio |
| `templates/wizard.mustache` | Persian RTL wizard: source, configuration, review, publication | Preserve useful UX and generalize it into shared authoring |
| `classes/external/scan_resources.php` | Course context validation and `uservisible` checks during discovery | Extend into reusable source discovery; revalidate actual access at consumption |
| `classes/external/generate_questions.php` | Reads selected file IDs, extracts limited text, calls generation, tracks session | Replace raw file trust and synchronous generation with validated sources and durable jobs |
| `classes/external/publish_quiz.php` | Takes client question JSON, checks generation capability, creates categories/questions/quiz | Publish persisted approved revisions; enforce destination permissions and idempotency |
| `classes/quiz_builder.php` | Native quiz assembly and question creation; direct category inserts; visible-first creation and default marks/settings | Version-specific native adapter with hidden-first, recovery and grading validation |
| `db/install.xml` | Session and question tracking tables | Additive migration with preserved native identities and historical provenance |
| `docs/quiz-workflow.ts` | Mastra workflow example, including sample question output | Useful prototype, not proof of deployed production processing |
| `classes/ai_service.php` | Existing provider routing; earlier review flagged credential/TLS concerns | Inspect and secure one route before adding any fallback |

**Static review findings (not exploitation or runtime-test results):** raw file ID access can bypass course-resource provenance if not independently validated; publication currently conflates generation and release authority; visibility can be enabled before all quiz questions are installed; client-submitted question JSON is not bound to a persisted approval; question category creation needs Moodle-version qualification; extraction failure falls back to general topic generation; analytics needs independent authorization; provider credentials and TLS require remediation; default grade settings and marks may not match the professor's intent.

The prior review identified `2026100500` as the Moodle 5.3.0 build and selected **Moodle 5.3 LTS as the primary target**, with a supported patch release to be pinned during P0-001. The repository comment mentioning “4.5+/6.0dev” is not evidence of compatibility. Verify the actual installed build, supported PHP/database versions, branch APIs and test environment before implementation; do not lower the requirement based on the comment alone.

### 2.3 Hemmat: reliability and knowledge-engine inspiration

Repositories: [hemmat-UNI](https://github.com/Rayesh-company/hemmat-UNI) and [hemmat-mitgrat](https://github.com/Rayesh-company/hemmat-mitgrat).

The inspected `hemmat-UNI` ADR [0001: Attempt-fenced Lesson Completion](https://github.com/Rayesh-company/hemmat-UNI/blob/5fa31ca6afdc3a1990154181afa1754d89188db2/docs/adr/0001-attempt-fenced-lesson-completion.md) identifies repeated completion logic, late writers, duplicated recovery paths and metadata/body consistency problems. Its solution introduces a canonical completion transition, attempt identity, durable evidence, locking and idempotent outcomes. Adopt those design principles for Rayesh processing and publication.

The inspected [assignment tutor](https://github.com/Rayesh-company/hemmat-UNI/blob/5fa31ca6afdc3a1990154181afa1754d89188db2/chatbot/server/src/mastra/assignment-tutor.ts) binds a tutoring conversation to a specific published lesson version, limits carried text and asks the assistant to stay grounded in the designated lesson. This suggests immutable source binding and restricted tutor tools. It does not demonstrate a Moodle-aware authorization and retrieval layer for arbitrary course resources. Build that layer explicitly rather than assuming it exists in Hemmat.

Reuse proven extraction, structured-content, orchestration, evaluation and recovery code only after checking its dependencies, ownership assumptions, tests, licensing and suitability. Prefer adapting a narrow seam over copying the entire Hemmat application or coupling Rayesh to Hemmat-specific roadmap/session concepts.

### 2.4 Moodle and technical research conclusions

Moodle's context and capability model is the authorization authority. Activity and section availability, groups, enrolment and resource-level restrictions must be respected in student-facing workflows. Native Moodle hooks, APIs, task mechanisms, backup/restore and privacy integration are the extension foundation. Moodle's AI subsystem can be used for compatible approved actions; advanced transcription and retrieval need Rayesh processing. Question Bank organization differs across Moodle versions and must be qualified on the selected branch. H5P installation and library support vary by university; native Quiz remains the primary formal assessment destination.

The selected backend route is a modular TypeScript codebase with PostgreSQL, private object storage, independently scalable workers, a PostgreSQL-backed job mechanism (`pg-boss` as the proposed initial choice), Mastra behind an orchestration adapter and PostgreSQL FTS/pgvector for initial retrieval. Validate those choices in the actual deployment environment. Model choice is not fixed to the previously mentioned unverified “Gemini 3.8” label; select approved transcription and generation providers using capability, Persian quality, privacy, availability and cost evidence.

---

## 3. Target system architecture

### 3.1 Moodle plugin portfolio

| Component | Phase | Responsibility |
|---|---|---|
| `local_rayeshcore` | 0 | Unified Studio, capability/module registry, source references, policy, jobs coordination, artifact/revision lifecycle, approvals, publication coordination, audit, administration |
| `local_aiquizgen` | 0 | Existing quiz identity preserved; assessment-specific UX/schema and native Question Bank/Quiz publication adapter |
| `local_rayeshtranscript` | 1 | Media transcription and review, timestamp/caption validation, transcript resource publication and approved-source registration |
| `mod_rayeshassistant` | 1 | Native assistant activity, settings, student interaction, conversation ownership, access checks and lifecycle |
| `local_rayeshcontent` | Later | Summary, glossary, planning, slides and mind maps; exact packaging subject to actual responsibilities |
| `local_rayeshinteractive` | Later | Interactive activity generation and H5P/native adapters |
| Optional assistant block | Later | Shortcut into the same authorized assistant activity; no separate conversation authority |

Component names are planning identifiers except existing `local_aiquizgen`. Declare explicit plugin dependencies and compatible versions. Keep the Studio within core initially but maintain clear internal domain modules. No plugin may bypass core authorization, job or publication contracts. Avoid circular dependencies: core defines extension seams; feature plugins register handlers and adapters. Moodle's official component communication and extension mechanisms determine the final registration mechanism.

### 3.2 Logical topology

```mermaid
flowchart TB
  subgraph M[University Moodle]
    T[Teacher Studio] --> C[Rayesh Core]
    S[Student assistant activity] --> C
    C --> AUTH[Source authorization and policy]
    C --> A[Artifact revisions and approvals]
    C --> P[Publication coordinator]
    P --> Q[Native Question Bank / Quiz]
    P --> R[Native Page / Book / File / Glossary]
    P --> H[Content Bank / H5P / other activities]
    C --> MT[Moodle scheduled and ad hoc tasks]
  end
  MT --> API[Authenticated versioned processing API]
  C --> API
  subgraph B[Rayesh processing backend]
    API --> J[Durable job and attempt service]
    J --> W[Independent worker pools]
    W --> O[Provider and orchestration adapters]
    W --> K[Extraction and retrieval]
    J --> DB[(PostgreSQL)]
    W --> OS[(Private object storage)]
    K --> DB
    O --> AI[Approved AI providers]
  end
  API -. processing status and candidate results .-> C
```

The plugin handles authorization and Moodle mutations; the backend performs bounded computation. Workers never write Moodle academic tables directly. AI-produced output is candidate content, never a permission grant or executable publishing instruction.

### 3.3 Backend structure and scaling

Start with a modular monolith, deployed as API and workers. A suggested directory/domain map (not a mandatory framework layout):

```text
backend/
  src/
    api/                 # request authentication, versioned schemas, status/result transport
    installations/       # trusted Moodle installation identities and tenant scope
    jobs/                # canonical job state, attempt fencing, lease/retry/reconcile
    sources/             # processing-copy manifests, extraction, provenance
    knowledge/           # segments, indexing, search, tombstones and revision scope
    providers/           # policy-approved provider adapters and usage accounting
    workflows/           # Mastra adapter and feature-specific workflows
    artifacts/           # candidate schema validation and immutable result references
    telemetry/           # correlation IDs, redaction, operational metrics
    workers/             # bounded execution of registered handlers
  migrations/
  tests/                 # real database and queue integration tests, contracts, fault tests
```

Use a durable PostgreSQL database for jobs, attempts, leases, results and derived knowledge. Store large media and processing outputs in private object storage with scoped, short-lived access. Use separate pools/concurrency budgets for ordinary generation, interactive assistance and long media processing. Prevent an expensive recording from starving student assistance. Enforce per-installation and per-course quotas, bounded queue depth, cancellation, retry budgets and provider concurrency. Scale only after measuring workload, resource contention, failure recovery and capacity. Introduce independent services or dedicated databases when isolation, load or operational ownership warrants it, not to simulate modularity.

### 3.4 Alternatives considered

| Alternative | Decision and reason |
|---|---|
| One full external AI LMS with LTI | Not primary: limits depth of native source, permissions and lifecycle integration for this goal |
| One giant local plugin for every feature | Avoid: poor feature boundaries and independent capability lifecycle |
| Eighteen separately installed plugins from the beginning | Avoid: installation, version and UI complexity; use feature families and dedicated activities only when justified |
| Execute all AI work in Moodle web/PHP requests | Reject: timeout, browser coupling, load and recovery limitations |
| Microservices per module immediately | Defer: operational complexity; modular backend with separately scalable workers is sufficient initial baseline |
| Reuse entire Hemmat platform | Reject: different authority and domain assumptions; reuse proven seams selectively |
| Direct model/provider access from student browser | Reject: secrets, policy enforcement, privacy, audit and isolation |
| Let AI modify Moodle directly | Reject: only deterministic, authorized native adapters perform mutations |

---

## 4. Domain model and data ownership

### 4.1 Domain terms

- **Learning Package (بسته آموزشی):** teacher-facing course workspace that groups learning objectives, selected source references, generated artifacts and publication links. Not a new native course section or student-facing container.
- **Source reference:** identifies an actual authorized Moodle resource/file/area and context; never merely a user-supplied file ID.
- **Source revision:** immutable fingerprint and metadata for exact content processed, plus coverage, extraction version, provenance and policy classification.
- **Knowledge segment:** derived source text or structured content with stable source-revision reference, page/heading/time range and extraction metadata.
- **Generation job:** durable request for a specific feature and source/configuration snapshot.
- **Attempt:** unique fenced execution of a job; every retry/resume that creates a new producer has a new attempt identity.
- **Artifact:** generated educational object, e.g. transcript, quiz draft, glossary or slide deck.
- **Artifact revision:** immutable version of artifact content. Edits and regeneration produce new revisions.
- **Approval:** authorized human approval of a specific content revision. Does not grant universal publication rights.
- **Release authorization:** explicit authority to publish that revision at a specified destination, audience and settings.
- **Publication:** durable mapping from approved revision and release configuration to native Moodle identifiers; includes lifecycle and reconciliation state.
- **Assistant instance:** a native course activity with its own access context, approved-source policy, tutor settings and retention.
- **Conversation:** user-owned interaction history scoped to an assistant instance; citations are evidence links, not permanent access grants.

### 4.2 Authoritative ownership

| Data | Authority |
|---|---|
| Identity, enrolment, capabilities, groups, course context and restrictions | Moodle |
| Original course resources and official activities | Moodle |
| Attempts, marks, completion and Gradebook | Native Moodle components |
| Learning Packages, authorized source references, artifact revisions, approvals, release authorization and publication maps | Rayesh core in Moodle |
| Job execution state, attempt ownership, result evidence and usage | Backend processing domain |
| Processing copies, extraction, search segments, embeddings | Backend derived data; subject to current Moodle policy |
| Assistant activity settings and conversation history | `mod_rayeshassistant` in Moodle |
| Institutional policy | Moodle administration, enforced at backend boundary with a versioned policy snapshot |

Store cross-system identifiers explicitly. A backend reference must include the authenticated installation namespace. Never identify a course or user by a numeric Moodle ID alone across installations. Do not have both systems independently edit the same authority record.

### 4.3 Logical record relationships

```mermaid
erDiagram
  LEARNING_PACKAGE ||--o{ SOURCE_REFERENCE : selects
  SOURCE_REFERENCE ||--o{ SOURCE_REVISION : versions
  SOURCE_REVISION ||--o{ KNOWLEDGE_SEGMENT : derives
  LEARNING_PACKAGE ||--o{ ARTIFACT : contains
  ARTIFACT ||--o{ ARTIFACT_REVISION : versions
  ARTIFACT_REVISION ||--o{ APPROVAL : receives
  ARTIFACT_REVISION ||--o{ RELEASE_AUTHORIZATION : released_as
  RELEASE_AUTHORIZATION ||--o{ PUBLICATION : creates
  GENERATION_JOB ||--o{ ATTEMPT : executes
  GENERATION_JOB }o--o{ SOURCE_REVISION : consumes
  GENERATION_JOB ||--o{ ARTIFACT_REVISION : proposes
  ASSISTANT_INSTANCE ||--o{ CONVERSATION : hosts
  CONVERSATION ||--o{ MESSAGE : contains
  MESSAGE ||--o{ CITATION : references
```

This is a conceptual model, not an exact XMLDB or PostgreSQL migration. Use native Moodle DB/File APIs on the Moodle side. For the backend, use explicit foreign keys/uniqueness constraints and transactions where appropriate. Separate revision identity from mutable workflow state. Record schema versions and traceability. Large content may be stored in a private file area/object storage while the authoritative record holds a content hash and durable reference.

### 4.4 Example package

Week 3 — Sorting Algorithms contains lecture PDF and recording, approved transcript v2, summary draft v1, quiz revision v3, native practice quiz publication and assistant-source configuration. A later source update creates a new source revision and flags dependent artifacts. It does not silently overwrite approved quizzes or grades. A teacher sees affected items, reviews changes and decides what to release next.

---

## 5. UX, information architecture and university roles

### 5.1 Entry points

| Moodle surface | Rayesh behavior | Audience |
|---|---|---|
| Course secondary navigation / More | Open Studio | Authorized teaching staff |
| Existing resource context | Launch creation with that resource preselected, when supported | Authorized teachers |
| Course section / activity chooser | Add and use native resources/activities or assistant activity | Editing teachers and students as appropriate |
| Dashboard | Optional shortcuts to pending jobs and reviews across courses | Authorized users |
| Question Bank | Approved native questions, version/permission semantics | Teachers |
| Content Bank | Reusable qualified H5P outputs | Teachers |
| Course reports | Authorized results and usage | Teachers/managers |
| Site administration | Policy, provider, quotas, diagnostics, retention | Administrators |

Implement the existing navigation seam first. Contextual resource actions are valuable, but their final placement depends on the selected Moodle theme/course format and supported hooks. Avoid fragile DOM injection and core template modifications.

### 5.2 Teacher Studio

Five internal sections: **Overview (نمای کلی), Sources (منابع آموزشی), Create (تولید محتوا), Library (کتابخانه), Settings (تنظیمات)**.

Overview: recent packages, pending jobs, failed items, needs-review work and published links. Sources: searchable course resources, eligibility, revision/coverage and processing status, restricted/teacher-only classification. Create: educational intentions rather than AI infrastructure. Library: draft, review, approved, published and stale/withdrawn states; filter by package, capability and section. Settings: course assistant configuration, source policies and course-scoped quotas/preferences within institutional limits.

```text
University Moodle > My courses > Algorithms
Course | Participants | Grades | More | Rayesh Studio

Overview | Sources | Create | Library | Settings
---------------------------------------------------
Week 3 — Sorting algorithms
[2 authorized sources] [1 job running] [2 need review]

Create learning content
  Prepare teaching material
  Transform a lecture
  Build revision activities
  Create an assessment
  Configure student assistance

Continue your work
  Lecture transcript       Needs review   [Open]
  Practice quiz            Draft          [Open]
  Summary                  Published      [View Moodle activity]
```

Teacher journey: select course/package → authorized source selector → educational objective and output → generation request → leave and resume → review evidence and edits → approve → choose destination/audience/grade settings → publish → native Moodle link. Show the difference between source-grounded and general-topic generation; make extraction failures visible. Save progress without tying it to a browser session.

### 5.3 Student journey

Read/watch → understand → practice → ask → assess progress. Students use ordinary course navigation, published learning resources, practice quizzes and the assistant activity. They do not see teacher Studio, private notes, unpublished drafts, provider settings, worker logs or protected answer banks.

Assistant UX: course name and current scope, explanation/guided learning/revision modes, optional source context, message history, citations to authorized resources, clear abstention and error states. Opening the assistant from a resource may preselect an authorized resource context, not bypass authorization. History and citations must remain safe after access changes. Native Moodle reports remain authoritative for assessment results.

### 5.4 Administrator and teaching-support journeys

Administrators configure approved providers, allowed data classes/regions, module availability, faculty/course policy, quotas, retention, support diagnostics and aggregate operations. They should not see private student conversations as a routine analytics feature. Teaching assistants and instructional designers can prepare/review drafts if delegated, without automatically gaining publication or reporting privileges. Examination officers may have scoped review authority. Department managers manage only their categories and permitted reports.

### 5.5 Default role/action matrix

`Yes` means recommended capability default, not a hard-coded role rule. `Delegated` means an explicit capability assignment and applicable Moodle checks. Site administrators use privileged administration with auditing.

| Action | Student | TA/non-editing teacher | Editing teacher | Category manager | Site admin |
|---|---|---|---|---|---|
| View available content | Yes | Yes | Yes | Scoped | Privileged |
| Ask assistant | If allowed | If allowed | If allowed | Scoped | If allowed |
| Select sources/generate | No | Delegated | Yes | Delegated | Privileged |
| Review/edit drafts | No | Delegated | Yes | Delegated | Privileged |
| Approve exact revision | No | Delegated | Yes | Delegated | Privileged |
| Publish native activities | No | No by default | Yes + native rights | Scoped | Privileged |
| Configure course assistant | No | Delegated | Yes | Scoped | Privileged |
| View results | Own released | Scoped | Scoped native rights | Aggregate/scoped | Privileged |
| View private conversations | Own only | No by default | No by default | No by default | Restricted support process |
| Set category policy | No | No | No | Scoped | Yes |
| Manage providers/retention | No | No | No | No by default | Yes |

Proposed capabilities (exact component/context definitions to be finalized in tickets): `local/rayeshcore:usestudio`, `:ingestsource`, `:generate`, `:review`, `:approve`, `:publish`, `:viewusage`, `:managepolicies`; feature-specific capabilities such as `mod/rayeshassistant:addinstance`, `:ask`, `:configure`, `:viewownhistory`. Retain legacy capability compatibility through an explicit migration. Check Moodle's native capabilities for destination operations (e.g. course activity management, quiz add-instance, target Question Bank context and report/group access). A user may be a teacher in one course and a student in another. No role-name condition replaces capability and context validation.

### 5.6 UX quality standards

Use Moodle theme components, native forms and accessible templates where possible. Full Persian and English language strings, RTL and LTR mixed text, safe HTML rendering, equations and academic terminology. Keyboard navigation, focus management, semantic labels, captions, screen-reader announcements for state changes and contrast. Test desktop/tablet/mobile web. Use understandable messages for failed extraction, quota exhaustion, denied permissions, incomplete jobs and unavailable providers. Preserve drafts and explain next actions. Native Moodle App behavior is a separate qualification lane, not automatically supported.

## 6. Integration contracts and reliability

### 6.1 Source contract

Each registered source adapter resolves a reference to a real Moodle resource and its most specific applicable context. Validate enrollment/context, relevant capabilities, actual resource access, file component/area/item ID and source ownership; student-facing reuse also requires availability, group and release checks. A file ID submitted by a browser is only a lookup hint. For folders and resources, verify the file belongs to the expected course module, not merely to an accessible course. For Page/Book/URL and specialized resource types, qualify their own access and extraction contract before enabling them. Do not fetch arbitrary URLs or support unreviewed external file destinations in the first release.

The source revision records content hash, source locator, extraction schema/version, creation time, original language, coverage, page/time anchors and processing policy. Source ingestion may include private teaching material only if authorized and classified for its permitted purpose; its derivatives are not automatically eligible for student use. Revocation and deletion must affect the retrieval index, pending work, stored processing copies and dependent publications according to their audience policy. Check authoritative access at use, not merely at index time.

### 6.2 Processing API and job protocol

Suggested versioned interfaces (illustrative, not final HTTP route names):

```text
submitJob(installation, actor, purpose, course, sourceRevisionRefs,
          validatedConfiguration, policyVersion, idempotencyKey)
getJobStatus(installation, jobId)
requestCancellation(installation, jobId)
getValidatedResult(installation, jobId, attemptId, resultRef)
reconcileJob(installation, jobId)
```

Authentication must bind the calling Moodle installation to its namespace; never trust a body-supplied tenant ID. Use TLS, service credentials in approved secret storage, request limits, timestamp/replay protections as appropriate, explicit schema versioning and audit correlation. Use scoped, expiring file access or controlled transfer. Validate response schema, provenance, sizes and allowed output types before accepting results. Log identifiers and outcomes rather than raw lecture or student data. Define a contract error vocabulary: forbidden, source unavailable, invalid request, quota exceeded, unsupported, provider failure, cancelled, conflict, retryable and terminal failure.

```mermaid
stateDiagram-v2
  [*] --> Queued
  Queued --> Running
  Running --> ResultReady: fenced durable result accepted
  Running --> RetryWait: retryable failure / lease expiration
  RetryWait --> Queued: retry budget permits
  Running --> Failed: terminal failure
  Queued --> Cancelled
  Running --> Cancelled: cancellation invalidates attempt
  RetryWait --> Cancelled
  ResultReady --> [*]
  Failed --> [*]
  Cancelled --> [*]
```

**Attempt fencing:** each new producer execution receives a unique attempt ID and lease. A job's current attempt is changed atomically. Every result acceptance or terminal completion checks current ownership, state and durable evidence. Duplicate signals return an explicit idempotent outcome. An expired or cancelled worker cannot finalize a superseded attempt. Queue delivery guarantees do not replace application-level invariants. Test transaction behavior against actual PostgreSQL, including simultaneous workers, lease expiry and crash recovery. Use an outbox/inbox or equivalent durable reconciliation protocol for cross-system delivery; do not assume one atomic transaction across Moodle, PostgreSQL, object storage and model providers.

Moodle tasks dispatch and reconcile bounded work. The UI polls or receives safe status updates; it is not the authoritative source of job completion. A lost browser connection does not cancel a durable job. Backend provider calls have timeout and retry budgets; uncertain provider outcomes require cost-aware reconciliation rather than blind repeated charges. Cancellation stops acceptance of output and attempts provider cancellation where possible, without promising that already incurred cost can be reversed.

### 6.3 Artifact lifecycle and approval

```mermaid
stateDiagram-v2
  [*] --> Draft
  Draft --> InReview
  InReview --> Draft: edits create new revision
  InReview --> Approved: authorized reviewer approves exact revision
  Approved --> ReleaseAuthorized: destination and audience checked
  ReleaseAuthorized --> PublishingHidden
  PublishingHidden --> Published: validate and reauthorize visibility
  PublishingHidden --> NeedsRecovery: partial failure
  NeedsRecovery --> PublishingHidden: authorized retry and reconcile
  Published --> ReviewRequired: source change
  Published --> Withdrawn: authorized withdrawal
```

Job completion is not approval. Approval is not release. A new artifact revision requires its own approval. A publication identifies the exact revision and destination/settings, including audience. Changes to release settings require revalidation. Older approved/published revisions remain distinguishable; do not overwrite historical assessment content. Protect concurrent review through optimistic revision checks or locking, returning a conflict instead of silently losing changes.

### 6.4 Publication adapter seam

```php
// Conceptual interface; implement using qualified Moodle APIs.
interface publication_adapter {
    public function validate($revision, $destination, $actor): validation_result;
    public function create_hidden($publication): publication_result;
    public function populate($publication): publication_result;
    public function verify($publication): validation_result;
    public function activate($publication, $actor): publication_result;
    public function reconcile($publication): publication_status;
}
```

Publication input contains artifact/revision ID, release authorization, validated destination/settings and idempotency key. Retrieve content server-side; never trust browser-submitted replacement JSON as an approved artifact. The coordinator locks or deduplicates a publication key, records the native identity as soon as available, and enforces a single authorized path to activate visibility. Create hidden, populate, verify native invariants, recheck current actor authority and effective policy before visibility, then record final state. A crash at any point is reconciled against the real native object; retry must not create another object or expose partial content. If external/native side effects cannot be wrapped in one transaction, design explicit intermediate states and compensation/manual recovery. Never silently delete a native object with attempts or grades. Where native APIs differ by Moodle version, use a qualified adapter, not raw database inserts that bypass lifecycle hooks.

Supported destination mechanisms: Moodle native resource/activity creation and settings; File API for files; Question Bank and Quiz APIs for assessments; Gradebook API for marks; qualified Content Bank/H5P APIs; native activity events, completion and availability. Use native permissions at the actual target context. Moodle-side workers must not inherit unrestricted cron authority for an operation initiated by an ordinary user.

### 6.5 Source change, withdrawal and restore

| Event | Required consequence |
|---|---|
| New source version | Record new revision; mark relevant outputs for review; do not silently regenerate published content |
| Source hidden or access narrowed | Stop unauthorized retrieval immediately through live checks; evaluate derivative audience and remove/restrict affected publications where necessary |
| Source deleted | Tombstone reference, revoke retrieval, reconcile retained copies, apply retention and legal/institutional obligations |
| Teacher loses authority | Reject new operations and recheck delayed processing/release; preserve legitimate historical records |
| Assessment already attempted | Preserve historical assessment and grades; use native supported change/version rules |
| Course copy/restore | Remap native identifiers, create new namespace, reauthorize sources and policy, rebuild/reconcile derived knowledge; unresolved references inactive |
| Duplicate or late event | Canonical idempotent lifecycle transition; stale attempts cannot promote content |

A native Page, PDF or quiz may materialize derived information. Its own Moodle access restrictions must be at least as protective as required by its approved release policy. For dynamic restrictions that cannot be represented safely at the destination, default to a guarded viewer or deny the publication until policy is explicit. Do not assume deleting an index can revoke a downloaded copy. An independent authorized release of a derivative may have its own audience; retain evidence of that decision.

### 6.6 Module extension contract

Every capability registers a stable identifier and version, supported source types, purpose and policy requirements, configuration and artifact schema, permission requirements, generation handler, review renderer/editor, output validation, publication adapter types, source/version lifecycle, privacy/retention, accessibility and evaluation requirements. The registry exposes only enabled and authorized capabilities. Feature code must not reinvent source access, job completion or publication authority. Provide a compatibility contract test and at least one full vertical journey for every new capability.

---

## 7. Security, privacy and institutional governance

### 7.1 Threat model and non-negotiable invariants

| Threat | Control and verification |
|---|---|
| Forged file/course/user ID | Resolve real context and ownership on server; deny cross-course and cross-installation access |
| Unauthorized teacher publication | Separate generation, approval and release; enforce native destination permissions at each transition |
| Cross-group or hidden-source leakage | Current student-specific eligibility checks; enforce restrictions on retrieval, answer release, history and citations |
| Prompt injection in source or message | Treat material as untrusted evidence; isolate instructions, restrict model tools, validate outputs; no AI-controlled Moodle mutation |
| Malformed model content / XSS | Strict type-specific schema, sanitization and safe Moodle rendering; never render raw untrusted HTML |
| Duplicate jobs/publications | Idempotency keys, durable state, unique constraints, attempt fencing and reconciliation |
| Credential exposure or insecure provider route | Secret management, TLS verification, rotation, least-privilege service identities and redacted logs |
| SSRF or abusive ingestion | Allowed sources/hosts, bounded file/media types and sizes, no arbitrary backend fetch, safe extraction sandbox |
| Provider policy bypass | Approved provider registry and per-purpose/data classification checks; fallback must not weaken policy |
| Cost exhaustion | Quotas, limits, rate/concurrency control, bounded retries and cost monitoring |
| Sensitive telemetry or analytics | Minimize and redact, separate report capability, scoped access, retention and audited support |
| Course backup or shared backend isolation breach | Explicit namespace, remap source/publication identities, test restore and all isolation boundaries |

### 7.2 Policy inheritance

University policy sets maximum allowed functionality, approved providers, data regions/classes, retention and budget. Faculty/category policy further scopes modules and quotas. Course policy selects allowed sources, assistant teaching modes, assessment restrictions and availability. Effective permissions combine Moodle capability/context/access checks with the intersection of applicable policies. Lower scopes cannot override a higher-level prohibition. Policy changes must be rechecked at sensitive steps and produce an observable audit event. Fallback routing is permitted only to another explicitly approved provider for the same purpose and data class.

### 7.3 Privacy and retention

Implement Moodle Privacy API metadata and user-data export/deletion integration for each plugin storing personal data. Maintain a map of related backend copies, logs and derived material; coordinate erasure/tombstone work and verify completion where applicable. Distinguish university academic record retention from discretionary AI draft and conversation retention. Restrict student conversation visibility to the student by default; aggregate analytics do not imply access to raw messages. Support access must be purpose-bound, restricted and audited. Establish provider terms, training-use restrictions, regions and data handling before any production transfer. Do not put credentials, source contents or private student text in routine logs.

### 7.4 Operations and support

Metrics: queue depth/oldest job age by pool, processing duration, failure/retry/cancellation rates, stale lease count, reconciliation backlog, source indexing lag, provider latency/errors/usage, publication completion/failure, retrieval denial, answer quality evaluation and storage growth. Use correlation IDs across Moodle request, job, attempt and publication; distinguish user-facing errors from redacted diagnostic detail. Define alert thresholds from measured pilot load, operational owners and agreed SLOs. Document backup/restore, key rotation, stuck-job recovery, provider outage, compromised credential response, withdrawal, database migration rollback and support escalation. Test recovery procedures rather than merely documenting them.

---

## 8. Phase 0 — Upgrade the existing quiz plugin

### 8.1 Objective and scope

Transform `local_aiquizgen` into the first complete feature of the shared architecture. Phase 0 is not a cosmetic refactor. Deliver the minimum real shared core, permission-aware source intake, persistent artifacts, durable processing, authorized approval/release, native publication, migration and operational evidence. Modules 12 (practice quiz), 13 (graded quiz) and 14 (essay questions) form the first assessment vertical. Do not build unused infrastructure for all future capabilities before proving these seams.

In scope: target-version qualification; preservation inventory; credential/TLS remediation; `local_rayeshcore`; source discovery and validated revisions; backend job API and workers; typed quiz generation; Studio draft/review workflow; explicit approval and publication; version-compatible native Question Bank and Quiz integration; reports; privacy; backup/restore; acceptance and pilot.

Out of scope: transcription implementation, student chat implementation, all H5P content types, independent web LMS, speculative broad microservices, automatic grade/assessment changes. Phase 0 must expose clean extension seams for Phase 1, but does not implement its domain behavior prematurely.

### 8.2 Migration strategy

1. Inventory native quizzes, course module IDs, question bank contexts/versions, attempts, grades and legacy session/question mappings in a representative staging copy; record baseline counts and integrity checks.
2. Add core plugin and new schema additively; use supported Moodle upgrade mechanism and explicit dependency ordering.
3. Map legacy records to shared artifact/publication references when valid. Mark missing provenance as legacy/unverified. Never invent approval records or source hashes that were not captured.
4. Keep old native activities, URLs, IDs, attempts and grades intact. Do not recreate existing quizzes to migrate metadata.
5. Cut over creation to one canonical path after testing; do not maintain two competing publication implementations indefinitely. Retain safe navigation/redirect and historical read compatibility.
6. Reconcile interrupted migration with durable markers; test repeated upgrades and recovery. Define backup/restore or roll-forward plan before production. An old code rollback may be unsafe after incompatible schema/native writes; qualify recovery instead of promising arbitrary downgrade.

### 8.3 Assessment specification

Teacher chooses course, package, authorized sources, objectives, language, difficulty, question count/types, purpose and grading configuration. The backend returns a schema-validated draft with source references, coverage and type-specific validation. Do not silently substitute unsupported ordering questions, fabricate grounding from a course title or claim source-based generation after extraction failure. If general-topic generation is permitted, make it an explicit separate mode.

Review includes question text, answers/options, marks, feedback, rationale, source evidence, edit/delete/regenerate per question and validation warnings. Preserve teacher edits during job retries. For formal assessments, pin approved question versions where supported and use appropriate protected banks. Essays use native manual grading and rubric guidance; no automatic AI grading in scope. Validate question types, answer fractions, marks, total grade and question count against the selected native APIs. Teacher defines practice versus graded purpose; practice must not unintentionally contribute to the official course grade. Configure feedback timing, attempts, availability, time limits, group restrictions and native Gradebook behavior. Use existing Moodle forms for complex settings when appropriate.

Hidden-first publication and canonical reconciliation are mandatory. Native Moodle conducts attempts, stores grades and owns released reports. Rayesh links to authorized reports, respects separate-group rules and never equates generation capability with access to marks or student answers.

### 8.4 Phase 0 exit gate

A real professor completes source → durable generation → saved draft → revision approval → hidden creation → validated publication → native attempt and report. Demonstrate preserved legacy records, forged-source rejection, role revocation, provider failure, stale worker rejection, duplicate publication prevention, grade correctness, no partial visible quiz, backup/restore, privacy and bilingual accessibility. Qualification uses the pinned Moodle version and actual backend PostgreSQL/queue, not only unit mocks. All critical security/academic integrity failures block release. See tickets and release matrix below.

---

## 9. Phase 1 — Transcription and student assistant

### 9.1 Module 03 — audio/video transcription

**Goal:** convert a professor's authorized lecture recording into a reviewed, accessible transcript and reusable course knowledge, retaining provenance and time references.

Teacher selects course media in Studio or supported resource action, chooses language and permitted range/terminology hints, and starts a durable media job. Processing validates format/size/duration, transfer scope, provider policy and temporary storage lifecycle. Independently scalable media workers produce a structured candidate containing segments with stable IDs, start/end timestamps, text, optional speaker labels and uncertainty flags. Validate timestamps, monotonicity/overlap policy, bounds, encoding, coverage and output schema. Partial results are clearly labeled, not treated as full transcript. Provider/model is selected through representative Persian and mixed-language evaluation, not an unverified model name.

Review screen: original recording playback, synchronized time navigation, editable transcript segments, terminology correction, uncertain portions, missing ranges, save/resume and revision history. Preserve original media reference and processing metadata. Approval binds exact corrected transcript revision. Publish accessible Page/resource or qualified guarded viewer, plus valid SRT/WebVTT downloads where permitted; use Moodle File API and existing media access boundaries. Full custom synchronized viewer may follow if justified, but the initial release must meet accessibility and audience requirements. Do not silently change original lecture files. Register only eligible approved transcript revisions for student retrieval and authorized quiz/content reuse. A teacher-only transcript remains excluded from the student index by policy.

Acceptance: process representative Persian recordings, mixed terminology and poor audio; validate time anchors, edit and approve revision, generate standards-compliant captions, publish and read under intended restrictions; handle cancellation, worker restart, source replacement, revocation and media cleanup. Use an agreed human-reviewed corpus and thresholds before release.

### 9.2 Module 15 — intelligent student assistant

**Goal:** a native Moodle activity offering evidence-based academic assistance for authorized learning material, with understandable citations and pedagogical controls.

A professor adds/configures `mod_rayeshassistant`, selects course sources or package scopes approved for students, sets allowed modes, availability, examination restrictions and applicable retention. Moodle provides activity context and lifecycle. The assistant does not become an alternative identity or course portal. Optional future block is a shortcut, not a bypass.

Student opens the available activity, chooses explanation, guided learning, revision or finding references. Request flow:

1. Authenticate and validate the specific assistant activity context, user capability, course enrollment/access and effective availability.
2. Apply assessment policy using the user's effective examination settings, including relevant overrides and institutional scope. Fail closed if policy cannot be established.
3. Resolve currently eligible source revisions for this user, activity, purpose, group, restriction state and institution. Exclude drafts, protected question/answer banks, private notes and unavailable content.
4. Retrieve relevant segments with namespace and eligible-revision filtering at query time (not only after nearest-neighbor retrieval); use PostgreSQL full-text and vector search initially, with validated Persian tokenization/normalization and embedding choice.
5. Build bounded context and tutor instruction, treating retrieved material as untrusted evidence. Use no tools capable of privileged Moodle mutations. Ask for clarification or abstain when evidence is insufficient.
6. Generate candidate answer and citations tied to actual retrieved source revisions/anchors; validate citation membership, formatting and evidence support. Do not invent references.
7. Recheck access and assessment policy before release; if sources were revoked during processing, withhold or recompute using authorized evidence. Buffer initial answers rather than stream potentially unauthorized partial text.
8. Persist conversation/message/citation records in Moodle under ownership and retention policy. Revalidate history and citation display after access changes; redact/withhold affected information according to policy.

Modes: explanation (clarify concepts), guided learning (incremental hints and questions), revision (practice recall), reference finding (point to authorized material), protected assessment restriction (deny or constrain according to policy). During examinations enforce rules on server endpoints, not just UI visibility. A native quiz's dates alone may be insufficient because overrides and attempts affect effective policy; define the exact protected-exam semantics with the institution. The product cannot prevent use of unrelated AI services.

Student-facing answers are not official grades, accommodations or teacher decisions. No automatic disclosure of private messages to professors. Aggregate reports need separate capabilities. User data export/deletion and retention must cover backend processing copies. Course restore creates new instance/namespace, reauthorizes sources and defaults to no copied private conversations unless explicitly authorized by policy and supported by native restore behavior.

### 9.3 Integrated Phase 1 acceptance

Professor chooses lecture, requests transcription, resumes after interruption, corrects and approves, publishes transcript, creates quiz using the same approved source revision, configures assistant. A student with access receives an evidence-grounded answer with an authorized timestamp citation; a student without access does not. Revoke a source during an answer, change group membership, activate protected exam, replace source, restore course, restart worker and simulate provider failure. Verify the same core contracts are reused, and no feature-specific alternate permissions, job completion or publication paths were introduced. Evaluate Persian transcription quality, terminology, timestamp alignment, retrieval relevance, citation accuracy, abstention, pedagogical guidance and latency on an agreed corpus/workload.

---

## 10. Roadmap for all 18 capabilities

| ID | Capability | Phase | Recommended publication or use |
|---|---|---|---|
| 01 | Glossary | 2 | Native Glossary activity |
| 02 | Lesson summary | 2 | Page or Book resource |
| 03 | Audio/video transcription | 1 | Linked transcript resource/viewer and caption files |
| 04 | Lesson plan | 2 | Teacher-only planning artifact |
| 05 | Interactive lesson package | 3 | Book, Lesson or qualified H5P Interactive Book |
| 06 | Automatic slides | 2 | Reviewed PPTX/PDF file resource |
| 07 | Mind map | 2 | Accessible Page/visualization and text alternative |
| 08 | Interactive video | 3 | Qualified H5P Interactive Video |
| 09 | Flashcards | 3 | Qualified H5P flashcards |
| 10 | Drag and drop | 3 | Qualified H5P or native quiz question types |
| 11 | Definition matching | 3 | Qualified H5P or native matching questions |
| 12 | Practice quiz | 0 | Native Quiz with intentional formative grade behavior |
| 13 | Graded quiz | 0 | Native Quiz and Gradebook |
| 14 | Essay questions | 0 | Native essay questions and manual grading |
| 15 | Student assistant | 1 | Native assistant activity, optional later shortcut block |
| 16 | Crossword | 3 | Qualified installed H5P library |
| 17 | Word search | 3 | Qualified installed H5P library |
| 18 | Workshop/project ideas | 4 | Reviewed Assignment, Workshop or Forum configurations |

### Phase 2 — Teaching resources

Start with a full source-to-summary-to-Page journey. Add Glossary, teacher-only lesson planning, reviewed slide generation and accessible mind maps. Each uses source revisions, core job/review/release and native publication adapters. Validate scientific equations, Persian text, accessible output, files/metadata and appropriate audience. Gate: each resource type can be edited, approved, published, withdrawn and restored without independent infrastructure.

### Phase 3 — Interactive learning

Qualify one installed H5P library through generation, schema validation, teacher preview, Content Bank publication, activity use, completion/grade behavior and restore. Expand to interactive books/video, flashcards, matching, drag-and-drop, crossword and word search only after library availability/version/security/accessibility checks. Use native quiz types for formal assessment. No custom H5P runtime. Gate: each enabled type has a complete native delivery and lifecycle contract; unavailable types are not advertised as supported.

### Phase 4 — Project learning and institutional expansion

Generate reviewed project prompts, outcomes, milestones, assessment criteria and appropriate native Assignment, Workshop or Forum settings. Each destination has different participation/submission/feedback semantics; implement distinct qualified adapters rather than pretending they are identical. Expand rollout from selected courses to faculties and installations based on measured load, support capacity, isolation, privacy and recovery evidence. Security is required from Phase 0, not deferred to this phase.

Later phases are epics until the earlier implementation provides evidence for more specific tickets. No calendar dates or capacity promises are assigned without the actual environment, team capacity, evaluation workload and operational agreements.

---

## 11. Architecture decision records

These ADR summaries capture the selected planning baseline. Record the responsible owners, acceptance date and evidence in the repository as each decision is ratified; unresolved qualification questions remain explicit. Do not let an implementation ticket silently supersede an ADR.

| ADR | Decision | Rationale and consequences |
|---|---|---|
| ADR-001 | Moodle-native integration, no core modifications | Reuse existing roles, course navigation, activities and academic records. Supported extension APIs; LTI not primary. Theme/version validation necessary. |
| ADR-002 | Shared core with Studio plus feature plugins | One UX and reusable domain seams. Retain `local_aiquizgen`; transcription local plugin; native assistant activity. Avoid per-feature duplication and circular dependency. |
| ADR-003 | Moodle 5.3 LTS primary target, qualify exact patch | Existing required build was identified in prior review; compatibility comment unreliable. Verify actual university version and native APIs; add other lanes only with evidence. |
| ADR-004 | Modular backend, API and independent workers | Scale workloads without premature microservices. PostgreSQL, private object storage, pg-boss candidate, Mastra adapter. Queue and fault behavior must pass qualification. |
| ADR-005 | Moodle is authority; backend owns computation | Single owner for each state. Installation-scoped identities; backend never writes native Moodle records. Reconciliation across boundary. |
| ADR-006 | Authorized source references and immutable revisions | Prevent raw-ID trust, preserve exact provenance/coverage, handle source changes, support shared knowledge and controlled derivative use. |
| ADR-007 | Durable attempts and canonical completion | Hemmat-inspired fencing, leases, durable proof, idempotence; test stale workers and transaction races. No completion based solely on client/worker event. |
| ADR-008 | Revision approval and release authorization separated | Human review binds exact content; destination/audience separately checked. Edits invalidate new-revision approval; changes are auditable. |
| ADR-009 | Hidden-first native publication and reconciliation | Avoid partial visible objects and duplicates. Recheck authority before visibility. Preserve history, native attempts/grades and use qualified adapters. |
| ADR-010 | Shared permission-aware knowledge and tutor | Student-specific live eligibility, retrieval and citations. FTS/pgvector starting route; no unrestricted cross-course access. Buffer first release; enforce exam policy. |
| ADR-011 | Institutional policy, privacy and least privilege | Approved provider routes, constrained fallback, scoped reports, retention, privacy export/deletion, redacted telemetry. No private student history in routine analytics. |
| ADR-012 | Vertical phased delivery with additive migration | Phase 0 existing quiz proves core; Phase 1 transcript and assistant; later content, interactive and project modules. Release by integrated evidence, not ticket count. |

---

## 12. Phase 0 tickets

All tickets: **Not started**. IDs are stable planning identifiers. Dependencies express logical prerequisites, not necessarily a rigid sprint sequence. Each implementation must include a focused spec, tests, migration/rollback considerations, security review and evidence. Break oversized tickets further with `to-tickets-rpm` if necessary, without changing their outcome.

### P0-001 — Qualify Moodle environment and preservation baseline

**Dependencies:** None. **Outcome:** reproducible staging environment and agreed compatibility/preservation contract.

- Inspect current repository commit, actual Moodle version/patch, theme/course format, PHP, DB, cron, installed question types, relevant plugins and current deployment. Check native APIs for question categories, question versions, quiz creation and availability.
- Inventory legacy sessions/questions, native quiz/course-module IDs, attempts and grades; create representative anonymized fixtures and a backup/restore procedure.
- Define tested compatibility matrix and decide whether additional version lanes are required. Correct misleading compatibility documentation after verification.
- Acceptance: staging reproduces existing quiz flow and native attempt/report; baseline invariants recorded; restore exercise documented; build/version mismatch is explicit; no academic history changes.
- Evidence: environment manifest, pinned commits, API findings, baseline export/checksums, test run and recovery notes.

### P0-002 — Secure one provider route and credential configuration

**Dependencies:** P0-001 environment information where relevant. **Outcome:** one institution-approved route works without unsafe secrets or TLS bypass.

- Inspect current provider code/settings, remove hard-coded secrets and insecure TLS options; rotate exposed credentials through responsible owner; configure approved secret storage, TLS verification, timeout and request limits.
- Bind model/provider selection to purpose and data policy; disable or constrain fallback; redact logs. Test approved and denied configuration, provider failures and malformed responses.
- Acceptance: no committed credential or disabled certificate validation in supported path; unauthorized route cannot receive source text; secure connectivity verified; failure is explicit; usage/request correlation available. Do not claim credential rotation without owner evidence.

### P0-003 — Register and authorize shared course sources

**Dependencies:** P0-001. **Outcome:** authorized teacher can select a source and persist an exact revision in core.

- Introduce core plugin, minimal package/source registry and context-specific authorization service; adapt existing source scan and validate actual file/resource ownership on ingestion.
- Record fingerprint, locator, purpose classification, provenance and extraction coverage. Recheck at use; support authorized discovery and denied states.
- Acceptance: cross-course/forged IDs, inaccessible file areas and unauthorized purposes rejected; same source revision reusable; replacement creates new revision; tests use real Moodle contexts and restricted resources.

### P0-004 — Add shared artifact records and migrate legacy metadata safely

**Dependencies:** P0-001, P0-003. **Outcome:** existing assessment records remain intact while new core artifacts/publication maps become available.

- Add schema and dependency/upgrade logic for package, artifact/revision, approval and publication. Map valid legacy relationships additively; label incomplete provenance; maintain historical links.
- Acceptance: before/after quiz IDs, question versions, attempts and grades match expected invariants; repeated upgrade/recovery is safe; no invented approvals; legacy UI/history remains accessible as authorized. Document recovery plan.

### P0-005 — Establish authenticated durable processing jobs

**Dependencies:** P0-002, P0-003. **Outcome:** a scoped job survives browser, API and worker interruption.

- Build versioned processing API, installation authentication, job/attempt ownership, leases, bounded retries, cancellation and result reconciliation. Qualify pg-boss or record alternative if requirements fail. Use real PostgreSQL and private object storage as needed.
- Acceptance: duplicate request deduplicates; worker crash/lease expiry recovers; stale attempt cannot complete; cancel rejects late result; cross-tenant access denied; status visible in Moodle; provider costs/retries bounded. Test actual queue/database races.

### P0-006 — Generate validated source-grounded quiz drafts

**Dependencies:** P0-003, P0-005. **Outcome:** durable job produces a valid candidate quiz with evidence and explicit coverage.

- Replace synchronous generation path with typed workflow handler; extract authorized content and validate type-specific schema, marks, count, source provenance and feedback. Keep general-topic mode explicit and policy-controlled.
- Acceptance: supported native question types and selected language work; malformed output rejected; failed extraction does not silently generate generic questions; unsupported question type reported; retry does not overwrite edited/approved revisions; no publication side effects.

### P0-007 — Deliver resumable teacher Studio and draft review

**Dependencies:** P0-004, P0-005, P0-006. **Outcome:** professor enters existing course, creates package/job, returns and edits persisted quiz draft.

- Reuse course navigation seam and existing wizard strengths; Studio Overview/Sources/Create/Library; show job states, errors, evidence and editing/regeneration. Persist revisions, detect concurrent edits and preserve teacher changes.
- Acceptance: leave and resume from another browser session; edit/delete/regenerate safely; role-restricted Studio; Persian/English rendering; no hidden automatic release.

### P0-008 — Approve exact revision and authorize native destination

**Dependencies:** P0-004, P0-007. **Outcome:** approval and release are explicit, independently enforced transitions.

- Define capabilities and native context checks; approval binds revision/hash, reviewer and timestamp. Release validates course, section, bank, grading, availability, audience and settings.
- Acceptance: TA can generate/review without release by default; new edit requires new approval; changed destination revalidated; forged browser content or revoked actor rejected; approvals audited.

### P0-009 — Publish assessment through qualified native adapter

**Dependencies:** P0-001, P0-006, P0-008. **Outcome:** approved revision becomes correct native quiz and bank entries.

- Qualify Question Bank/category/version APIs; create hidden quiz, populate and validate marks, question types, feedback, attempts, grade scale and restrictions. Support native essay manual grading, practice versus graded behavior. Activate only after current authorization check.
- Acceptance: native student attempt and Gradebook demonstrate expected marks/feedback; practice does not unintentionally affect grade; formal assessment preserves selected versions; unsupported types fail explicitly; native permissions and course section respected.

### P0-010 — Make native publication idempotent and recoverable

**Dependencies:** P0-005, P0-009. **Outcome:** interrupted and repeated publication cannot create duplicates or expose incomplete assessments.

- Centralize publication coordinator, unique key, intermediate receipts, reconciliation and authorization recheck before visibility; handle partial questions/quiz creation and safe recovery without deleting academic history.
- Acceptance: fault injection after each side-effect boundary; repeated click/retry/restart yields same authorized native identity or explicit recoverable failure; partial quiz hidden; revoked actor cannot activate; already-attempted quiz preserved.

### P0-011 — Enforce scoped reports, quotas and operational visibility

**Dependencies:** P0-002, P0-005, P0-009. **Outcome:** authorized teachers/managers view correct reports and administrators govern costs.

- Separate report capabilities, native report links and separate-group access; implement usage accounting, quotas and operational metrics with redaction and policy inheritance.
- Acceptance: unauthorized generation user cannot read student marks/answers; own/student and group restrictions verified; limits and approved fallback enforced; useful failure correlation without raw sensitive data.

### P0-012 — Implement source withdrawal, privacy and retention lifecycle

**Dependencies:** P0-003, P0-004, P0-005, P0-010. **Outcome:** changed/revoked/deleted sources and personal data are handled predictably.

- Track derivatives, policy changes, retention, Moodle Privacy API export/deletion and backend copy cleanup; ensure delayed jobs/release use current authority. Document independent derivative release policy.
- Acceptance: revoked source blocked from new use; affected drafts/publications flagged/restricted according to policy; privacy export/delete and cleanup evidence; historical academic records retained where required; no unauthorized log data.

### P0-013 — Qualify course backup, restore and recovery

**Dependencies:** P0-004, P0-010, P0-012. **Outcome:** course restoration and recovery preserve intended mappings and isolation.

- Add supported Moodle backup/restore hooks; remap native IDs and reauthorize source/publication references; unresolved mappings inactive; qualify backend reconciliation and recovery procedures.
- Acceptance: representative course restored into new location with authorized native activities and correct metadata; no original-course leakage; existing attempts/grades handled according to native backup settings; restore and migration recovery documented and exercised.

### P0-014 — Verify bilingual, accessible teacher experience

**Dependencies:** P0-007, P0-009, P0-010. **Outcome:** complete teacher journey is usable in Persian and English.

- Test RTL/LTR text, equations, terminology, labels, keyboard navigation, focus, contrast, screen-reader status, responsive web and error recovery. Validate selected theme/course format and native forms.
- Acceptance: representative professors complete journey without developer intervention; accessible controls and clear statuses; defects triaged; supported client scope documented.

### P0-015 — Operational qualification and limited pilot

**Dependencies:** P0-001–014 release requirements. **Outcome:** Phase 0 release evidence and pilot decision.

- Execute security, migration, native grading, fault recovery, privacy, accessibility and representative workload tests; set measured operational limits, alert/support owners and pilot scope. Record accepted residual risks and stop/rollback criteria.
- Acceptance: no unresolved critical permission/integrity/recovery defect; real university staging journey passes; operational runbook and recovery exercised; release approved by responsible owners. Do not advance to Phase 1 production before foundation is qualified.

## 13. Phase 1 tickets

All tickets: **Not started**. Phase 1 release depends on Phase 0 qualification. Design and test preparation may proceed earlier if it does not compromise the foundation.

### P1-001 — Qualify media sources and transcription provider

**Dependencies:** P0-015. **Outcome:** approved media formats, transfer contract and provider evaluation plan.

- Inspect lecture media storage patterns, Moodle file access, size/duration and transfer constraints; choose representative Persian/mixed-language recordings with permission. Evaluate candidate providers, data regions, privacy, cost, timestamp and terminology capabilities.
- Acceptance: supported media types/ranges and limits explicit; denied media cannot be transferred; provider route approved; corpus and quality thresholds ratified; unverified model names not treated as selected products.

### P1-002 — Add fenced transcription worker and candidate schema

**Dependencies:** P1-001, P0-005. **Outcome:** durable media job produces validated timestamped transcript candidate.

- Register feature handler, dedicated concurrency pool, private media transfer and cleanup; schema includes source revision, range, segments, timestamps, text and optional uncertainty/speaker metadata. Handle partial coverage and provider failure.
- Acceptance: representative media processed; timestamps validated; partial result clearly labeled; cancellation, crash, retry and stale attempt behavior proven; logs redacted; temp copies removed per policy.

### P1-003 — Build transcript review, editing and approval experience

**Dependencies:** P1-002, P0-007, P0-008. **Outcome:** professor can review recording against transcript and approve corrected version.

- Add Studio review view with accessible playback/time navigation, segment corrections, terminology, missing ranges, uncertainty, save/resume and revision history. Reuse approval service.
- Acceptance: teacher corrects Persian and mixed-language transcript; seeks to time anchors; resume works; edits create new revision; unauthorized reviewers denied; exact approved version recorded.

### P1-004 — Publish accessible transcript and reusable knowledge source

**Dependencies:** P1-003, P0-010, P0-012. **Outcome:** reviewed transcript/captions released safely into native course environment.

- Qualify Page/resource or guarded viewer adapter; generate valid WebVTT/SRT; retain original media and transcript revision links; apply audience rules and source change handling. Register approved eligible transcript as shared source.
- Acceptance: students with access can read transcript and use approved caption files; unauthorized users cannot; duplicate/recovery behavior verified; teacher-only transcript excluded from student use; quiz can select same approved revision.

### P1-005 — Establish permission-aware knowledge indexing and retrieval

**Dependencies:** P0-003, P0-012, P1-004. **Outcome:** authorized sources become searchable with exact provenance and current eligibility.

- Implement structured segments/anchors, index state, tombstones, namespace and revision filters, bounded PostgreSQL FTS/pgvector retrieval. Qualify Persian normalization, embedding model and extraction; separate teacher-only/protected material from student-eligible retrieval.
- Acceptance: retrieved segments always belong to approved eligible revision set; cross-course/installation and group tests pass; update/revocation/delete behavior works; missing index fails safely; quality evaluated against agreed corpus.

### P1-006 — Add native assistant activity and teaching configuration

**Dependencies:** P0-015, P1-005 source contract. **Outcome:** authorized professor adds an assistant instance through Moodle and configures sources/modes.

- Implement native activity settings, capabilities, lifecycle and availability; select approved source/package scope; configure tutor modes, exam rules and retention within university policy.
- Acceptance: activity visible only as intended; student cannot change configuration; teacher without required add-instance rights denied; source selection respects eligibility; multiple assistant instances remain scoped independently.

### P1-007 — Deliver scoped, cited assistant answer workflow

**Dependencies:** P1-005, P1-006. **Outcome:** student receives grounded answer with valid authorized citations or explicit abstention.

- Resolve live eligibility, retrieve with strict scope, construct bounded tutor context, generate candidate, validate citations/support and reauthorize before buffered release. Enforce no privileged tools and safe output rendering.
- Acceptance: Persian/English supported answers cite actual source anchors; unsupported questions abstain; malicious source instructions do not escape scope; revoked source mid-turn is not released; provider errors recover without unauthorized data.

### P1-008 — Enforce assessment protection and student-specific access

**Dependencies:** P1-006, P1-007. **Outcome:** all answer endpoints enforce protected assessment policy and current Moodle restrictions.

- Qualify effective assessment settings, overrides, attempts and applicable institutional exam windows; evaluate group/availability changes, source restriction and direct endpoint requests. Document policy coverage and limits.
- Acceptance: active protected assessment blocks/restricts the student per policy including direct calls; accommodations handled according to configured scope; legitimate learning outside restriction works; source/role revocation during generation fails closed. No claim to block external AI.

### P1-009 — Persist conversation ownership, history and privacy

**Dependencies:** P1-007, P0-012. **Outcome:** student owns conversation history and access remains safe after policy changes.

- Store conversation/message/citation records in Moodle; apply per-instance and per-user authorization, current citation access, revalidation/redaction, retention, privacy export/deletion and backend copy cleanup.
- Acceptance: one student cannot access another's history; teachers lack raw message access by default; revoked sources do not leak through history/citations according to policy; export/deletion and cleanup verified; sensitive logs excluded.

### P1-010 — Complete lifecycle, restore and operational resilience

**Dependencies:** P1-004, P1-005, P1-006, P1-009. **Outcome:** media, index and assistant recover safely across deletion, restore, outage and scaling events.

- Remap source references, create new namespaces, rebuild indexes, default to no copied private conversations; exercise worker/API restart, provider outage, missing media, quotas and recovery. Verify separate workload budgets.
- Acceptance: restored course does not read original restricted knowledge; unresolved references inactive; index/tombstone and cleanup reconciliation works; long media job does not monopolize assistant capacity within measured limits; runbook evidence available.

### P1-011 — Verify Persian UX, educational quality and accessibility

**Dependencies:** P1-003, P1-004, P1-007, P1-008, P1-009. **Outcome:** teacher and student workflows meet approved quality and accessibility thresholds.

- Test transcript accuracy, terminology, time alignment, citation support, abstention, pedagogical guidance, response latency and accessible RTL/LTR user interface using agreed corpus/workload. Include poor audio, mixed language and scientific notation.
- Acceptance: measured results meet thresholds chosen before release; failure cases documented; representative faculty/students complete journeys; critical accessibility/security/academic integrity defects block release.

### P1-012 — Integrated Phase 1 pilot and expansion readiness

**Dependencies:** P1-001–011. **Outcome:** demonstrably shared lecture → transcript → quiz → cited assistant flow, with operational acceptance.

- Execute complete end-to-end journey and adversarial lifecycle scenarios. Verify reuse of Phase 0 seams rather than parallel implementations. Record support, capacity, policy, privacy and release decisions; update future epics with evidence.
- Acceptance: integrated journey passes with actual native Moodle quiz/grades and authorized citation; denied student and protected exam cases pass; recovery and restore pass; owners approve limited pilot; remaining limitations explicit.

---

## 14. Qualification and release gates

### 14.1 Minimum acceptance matrix

These IDs can be referenced by specifications and tickets. Status is **Not run** until evidence exists.

| Test | Required behavior | Gate |
|---|---|---|
| AUTH-01 | Forged source ID from another course/installation denied | P0 |
| AUTH-02 | Student cannot read drafts, protected question bank or private teacher material | P0/P1 |
| AUTH-03 | TA without release permission cannot publish even through direct endpoint | P0 |
| AUTH-04 | Separate groups, activity/section access and effective restrictions enforced | P0/P1 |
| AUTH-05 | Role/policy change after job submission or during publication blocks unauthorized release | P0 |
| AI-01 | Unapproved provider/fallback cannot receive protected data | P0/P1 |
| AI-02 | Untrusted document instructions do not invoke privileged operations or expand source scope | P0/P1 |
| AI-03 | Malformed content rejected and untrusted markup safely rendered | P0/P1 |
| JOB-01 | API/browser/worker interruption does not lose accepted work | P0/P1 |
| JOB-02 | Late or expired attempt cannot finalize; retry/cancellation behavior verified with real DB | P0/P1 |
| PUB-01 | Partial failed publication remains hidden | P0/P1 |
| PUB-02 | Duplicate publish/retry produces one native identity, not duplicates | P0/P1 |
| PUB-03 | New revision requires its own approval | P0/P1 |
| GRADE-01 | Practice treatment and formal marks/grade scale are correct | P0 |
| GRADE-02 | Native essay manual grading, attempts and feedback respect settings | P0 |
| MIG-01 | Existing quiz IDs, questions, attempts and grades preserved | P0 |
| LIFE-01 | Course restore remaps references and does not leak original course data | P0/P1 |
| LIFE-02 | Source changes/revocation/deletion propagate according to policy | P0/P1 |
| PRIV-01 | Data export, deletion, retention and processing-copy cleanup work | P0/P1 |
| UX-01 | Persian RTL, mixed text, scientific content and keyboard/screen-reader usability | P0/P1 |
| MEDIA-01 | Transcript coverage, timestamps, captions and correction lifecycle validated | P1 |
| RAG-01 | Only authorized current source revisions retrieved; no cross-tenant/group leakage | P1 |
| RAG-02 | Unsupported answers abstain; citations match actual evidence | P1 |
| RAG-03 | Revocation during turn and subsequent history/citation access enforced | P1 |
| EXAM-01 | Protected assessment policy applied to all direct answer routes and effective overrides | P1 |
| OPS-01 | Quotas, workload isolation, monitored recovery and support ownership qualified | P0/P1 |

### 14.2 Test strategy

Use unit tests for pure validation and policy calculations, contract tests for module/provider/API seams, Moodle integration tests against the selected branch, browser/end-to-end tests for actual teacher/student journeys, real PostgreSQL and queue tests for concurrency and persistence, and fault-injection tests at every non-atomic boundary. Include negative permission tests, cross-installation tests where sharing is contemplated, migration fixture checks and privacy/lifecycle tests. Use representative Persian academic data with consent and access controls. Synthetic data is suitable for mechanical tests but insufficient to claim transcription/tutor educational quality.

Before each release define measured thresholds for quality, latency, throughput, queue lag, maximum media size, cost and recovery objectives. Do not invent achieved metrics or promote a prototype as a tested deployment. Record build/commit, environment, test command, result and relevant log/artifact references. A failed gate requires diagnosis and retest, not a verbal exemption without accountable risk decision.

### 14.3 Release readiness checklist

- [ ] Supported Moodle patch, PHP, database, theme and plugin/library versions pinned.
- [ ] Institutional provider/data policy and credentials approved.
- [ ] Required tickets implemented and independently reviewed.
- [ ] Migration/restore rehearsed; original native academic records preserved.
- [ ] Security, scope isolation and failure-recovery acceptance tests passed.
- [ ] Persian/English, RTL and accessibility acceptance completed.
- [ ] Measured quality and operational limits established.
- [ ] Privacy export/deletion/retention verified.
- [ ] Support owners, alerts, runbooks and release/rollback-or-roll-forward procedure agreed.
- [ ] Pilot scope, residual risks and accountable release approval recorded.

---

## 15. Wayfinder and RPM delivery workflow

The project uses the Matt Pocock-inspired workflow described in the conversation, with Rayesh RPM skills. Reference: [Rayesh-company/agent-skills](https://github.com/Rayesh-company/agent-skills/tree/f43db8d2bc692d1663cfcb59af6cfc176a99c89e). Verify exact installed skill names and current instruction files at execution time. The previous discussion identified `wayfinder-rpm`, `to-spec-rpm`, `to-tickets-rpm`, `implement-rpm`, `code-review-rpm` and `diagnosing-bugs-rpm`. The following prompts are project context to supply to those workflows, not replacements for their own instructions.

### 15.1 Workflow and durable artifacts

```mermaid
flowchart LR
  W[Wayfinder: resolve material decisions] --> S[To Spec: establish observable behavior]
  S --> T[To Tickets: vertical slices and dependencies]
  T --> I[Implement one accepted ticket]
  I --> R[Independent code review and verification]
  R --> E[Evidence and phase acceptance]
  R -->|Observed failure| D[Diagnose bug]
  D --> I
  W -. superseding decision if needed .-> S
```

Wayfinder resolves the consequential uncertainties needed for a slice, using the code, documentation and tests. It should not repeatedly reopen settled architecture or block unrelated work on decisions that belong to later gates. To Spec defines expected behavior, invariants, exclusions, failure states and acceptance evidence. To Tickets decomposes the specification into vertical outcomes with dependencies. Implement performs an accepted slice and provides tests/evidence. Code Review independently inspects changes against spec, ADRs and repository conventions. Diagnose Bugs starts from an observed failure, reproduces it, identifies cause, makes a bounded fix and adds regression evidence. It is not mandatory ceremony for every completed ticket.

Use a canonical context document, ADRs and specifications as durable references. Ticket state, evidence and decisions must not exist solely in transient agent conversations. Changes to a data owner, permission boundary, release invariant or architecture route require explicit decision and spec update, not hidden drift within a ticket.

### 15.2 Prompt 1 — Wayfinder

```text
Run the current installed wayfinder-rpm workflow for Rayesh × Moodle.
Read the canonical architecture baseline, accepted ADRs, relevant phase scope,
current repository instructions, actual checkout, and existing evidence.
Current target: P0-001 — qualify the Moodle environment and preservation baseline.

Investigate the actual environment and relevant native Moodle APIs. Distinguish
observed code, documented behavior, tested facts, assumptions and unresolved
choices. Preserve existing quizzes, question versions, attempts and grades.
Do not reopen settled decisions unless evidence contradicts an invariant.

Output a concise decision/evidence map, selected route for the next slice,
remaining blocking questions assigned to owners, affected ADR/spec references,
and specific checks needed. Do not implement the whole platform or claim
runtime verification without evidence.
```

### 15.3 Prompt 2 — To Spec

```text
Run to-spec-rpm for the selected Rayesh ticket/vertical journey.
Use the canonical baseline, relevant ADRs, Wayfinder findings and repository
context. Specify observable behavior in domain terms, authoritative owners,
role/context checks, source and revision identity, state transitions, error and
recovery behavior, native Moodle integration, privacy and acceptance evidence.
Include scope and explicit non-goals. Identify version/environment assumptions.
Use concrete Given/When/Then scenarios for success and negative paths.
Do not prescribe speculative implementation detail beyond established contracts.
Mark unresolved decisions and their gate; never weaken approval or permissions.
```

### 15.4 Prompt 3 — To Tickets

```text
Run to-tickets-rpm on the accepted specification.
Create small dependency-aware vertical slices that deliver testable outcomes.
Keep existing planning ticket IDs as parent references where appropriate.
Each ticket must include outcome, prerequisites, scope/non-scope, invariant
and ADR references, acceptance scenarios, verification and migration/recovery
considerations. Prefer real behavior across a seam over separate horizontal
UI/database/controller tasks. Avoid duplicate domain logic and future-module
infrastructure that the current slice does not prove.
Do not mark tickets implemented. Identify what can run in parallel safely.
```

### 15.5 Prompt 4 — Implement Ticket

```text
Run implement-rpm for exactly one accepted ticket: <TICKET_ID>.
Read its spec, ADRs, current checkout, repository instructions and dependencies.
First establish the relevant existing behavior/tests. Implement the smallest
complete vertical outcome using the shared domain seams and qualified Moodle
APIs. Enforce current capability/context/policy at every sensitive boundary;
protect historical academic records. Add meaningful positive, negative and
recovery tests. Use real database/queue tests where persistence/races matter.
Run relevant verification commands and capture actual results. Report changed
files, behavior, migration impact, test evidence, residual limitations and
handoff. Do not silently expand scope or change architecture decisions.
```

### 15.6 Prompt 5 — Code Review

```text
Run code-review-rpm independently on <TICKET_ID> and its diff.
Review against accepted specification, relevant ADRs, repository standards,
Moodle version/context/native API requirements and actual verification evidence.
Prioritize authorization, source provenance, tenant/group boundaries, approval
integrity, academic record preservation, idempotency, stale attempt fencing,
partial failures, provider policy, privacy, accessibility and maintainability.
Check that tests prove behavior rather than duplicate implementation logic.
Return findings with severity, code location, violated invariant and actionable
verification. Distinguish confirmed defects from risks/questions. Do not mark
release accepted merely because the implementation exists.
```

### 15.7 Prompt 6 — Diagnose Bugs

```text
Run diagnosing-bugs-rpm for the observed failure <FAILURE>.
Read the related ticket/spec/ADR and collect a reproducible case, actual vs
expected behavior, environment, correlation IDs and redacted evidence.
Trace the failing seam and test competing hypotheses before editing. Pay special
attention to duplicated lifecycle logic, stale attempts, permission context,
native object state and cross-system reconciliation. Do not bypass security
checks to make a symptom disappear. Make a bounded root-cause fix through the
canonical module and add a regression test that fails before and passes after.
Document cause, fix, tests run, unresolved risk and any required spec/ADR change.
```

### 15.8 Repository organization proposal

This document is intentionally a single file for immediate reuse. The team may later split it without changing content into a canonical `docs/rayesh/` hierarchy containing `CONTEXT.md`, `ARCHITECTURE.md`, `ROADMAP.md`, `WAYFINDER_MAP.md`, `adr/`, `specs/`, `tickets/`, `prompts/`, `evidence/`, `runbooks/`. Preserve relative references and one authoritative copy. Do not copy multiple contradictory specifications into different repositories. If Moodle and backend live in separate repositories, link the same versioned cross-system contract and designate its owner.

---

## 16. Reusable engineering templates

### Template 1 — Architecture decision record

```markdown
# ADR-XXX: Decision title
Status: Proposed / Accepted / Superseded
Owner / date / related spec and ticket:
Context and evidence:
Decision drivers and invariants:
Options considered:
Selected decision and rationale:
Consequences, risks, migration and compatibility:
Verification / open qualification questions:
Supersedes / superseded by:
```

### Template 2 — Wayfinder map

```markdown
# Decision question
Why this matters now / affected slice:
Accepted decisions and constraints:
Observed implementation and documentation references:
Options, tradeoffs and unknowns:
Smallest useful experiment or evidence:
Selected route / decision owner:
Blocked work / unaffected work:
Affected ADR, spec and ticket references:
```

### Template 3 — Feature specification

```markdown
# Feature / vertical journey
Status / owner / scope / non-goals:
User actors and Moodle contexts:
Domain terms, authoritative data and source/revision identifiers:
Happy path and UX states:
Authorization, policy, privacy and lifecycle requirements:
Failure, retry, cancellation, recovery and migration behavior:
Native Moodle and backend contracts:
Given / When / Then acceptance scenarios:
Quality, accessibility and operational requirements:
Dependencies, unresolved choices and gate:
Evidence required for acceptance:
```

### Template 4 — Implementation ticket

```markdown
# P?-XXX — Outcome
Status: Not started
Parent specification / ADRs / dependencies:
Observable outcome:
Scope / non-scope:
Constraints and invariants:
Acceptance criteria (success, denial, failure, recovery):
Required test/evidence commands or environment:
Migration and recovery considerations:
Handoff and review requirements:
```

### Template 5 — Implementation handoff

```markdown
# Ticket handoff
Ticket / commit / environment:
Behavior implemented and files changed:
How shared seams and native APIs were used:
Migration and compatibility impact:
Tests actually run and exact outcomes:
Evidence references:
Residual limitations or decisions made:
Review focus and follow-up tickets:
```

### Template 6 — Independent code review

```markdown
# Review of ticket / diff
Spec, ADR and commit references:
Finding: severity / location / invariant / evidence / proposed verification
Confirmed defects vs questions:
Tests and evidence reviewed:
Unresolved risks and blocking findings:
Review disposition and retest requirements:
```

### Template 7 — Bug diagnosis

```markdown
# Observed failure
Environment / commit / affected ticket:
Expected vs actual behavior:
Minimal reproduction and redacted evidence:
Hypotheses and experiments:
Root cause and failing domain seam:
Bounded fix / regression test:
Verification before and after:
Residual risk / required decision or spec update:
```

### Template 8 — Acceptance evidence

```markdown
# Acceptance result
Phase / ticket / test ID / spec:
Environment and pinned commits:
Preconditions, fixture and role/context:
Steps and expected result:
Actual result: Pass / Fail / Blocked / Not run
Command, logs, screenshots or native record evidence:
Limitations and defect references:
Reviewer / date / release decision:
```

### Template 9 — New capability onboarding

```markdown
# Capability ID / name / feature plugin
Educational objective and teacher/student journeys:
Supported sources, classification and processing coverage:
Configuration, artifact and revision schema:
Required roles/capabilities and policy:
Job handler, resource budgets and provider route:
Review editor, approval and release semantics:
Native destinations and adapter contract:
Source lifecycle, privacy, retention and backup/restore:
Persian/English, accessibility and evaluation requirements:
Security, recovery and end-to-end acceptance evidence:
Dependencies and rollout gate:
```

---

## 17. Initial Wayfinder map

These are the remaining decisions that affect execution. The architecture baseline supplies a selected direction; deployment-specific evidence resolves the rest.

| Question | Initial direction | Evidence needed / gate |
|---|---|---|
| What exact Moodle release, environment and native API set? | 5.3 LTS primary target; pin supported patch | P0-001: actual install/build, PHP/DB, theme/format, native API proof |
| What must migration preserve? | Existing native identities, question versions, attempts, grades and history | P0-001/004: representative inventory and before/after evidence |
| Which provider route is approved? | One secure policy-bound route first | P0-002: institutional policy, secrets, TLS and approval |
| Which source types are eligible? | Explicit native adapters, course/context and purpose validation | P0-003: actual file/resource patterns, restrictions and classification |
| Which durable job implementation? | PostgreSQL + pg-boss behind domain interface | P0-005: real DB/queue lease, retry and concurrency experiments |
| How will native publication reconcile partial writes? | Hidden-first coordinator and unique native mapping | P0-009/010: qualified API behavior and fault injection |
| What practice/graded semantics and question banks? | Native Quiz and explicit settings/permissions | P0-009: institutional grading rules, selected branch APIs |
| How are withdrawal, export/deletion and restore governed? | Moodle authority, explicit derivative release and backend cleanup | P0-012/013: institution retention/audience policy and restore tests |
| What is the approved transcription provider/model? | Evaluate Persian media with secure provider | P1-001: representative corpus, privacy, accuracy, time/cost |
| Which retrieval configuration? | PostgreSQL FTS + pgvector, strict authorization filter | P1-005: relevance, Persian normalization, isolation, revocation tests |
| What exact examination restrictions? | Per-student effective policy, server-side, fail closed | P1-008: institutional exam rules, overrides/accommodations |
| What performance, capacity and support commitments? | Measured pilot limits, separate workload pools | P0-015/P1-012: workload, quotas, SLOs, owner and recovery evidence |
| Is native Moodle App support required? | Responsive web first; separate qualification | Product owner before client-specific release promises |
| Which H5P libraries are installed and approved? | One qualified type before expanding | Phase 3: versions, schemas, accessibility, reporting and restore |

### First implementation session

1. Save this Markdown as the canonical project baseline in the agreed repository documentation location. Reconcile with actual checkout and repository instructions.
2. Read sections 1–4, 8, 11, 12 and this Wayfinder map.
3. Run Wayfinder prompt 1 for **P0-001**. Resolve environment and preservation inputs from real evidence.
4. Convert its outcome into an accepted spec and sufficiently small implementation tickets using the RPM workflow.
5. Implement and review P0-001. Advance P0-002 in parallel where environment and policy dependencies allow.
6. Continue shared source, migration and job foundation before introducing the new quiz generation/publication flow.
7. Complete Phase 0 acceptance, then Phase 1 transcription and assistant.

The immediate engineering target is **P0-001 — Qualify the Moodle environment and preservation baseline**. Do not start by rewriting every plugin or by scaffolding the entire destination. Establish the trustworthy baseline and prove the first shared contract in use.

---

## 18. References and limitations

### Internal code references from the previous review

- [Existing Moodle plugin repository](https://github.com/Rayesh-company/MOODEL-PLUGIN-)
- [README and existing architecture](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/README.md)
- [Version declaration at inspected snapshot](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/75aa81f05b7dee84b156d841fe6b70ce5548897b/version.php)
- [Capabilities](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/db/access.php)
- [Navigation hook](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/classes/hook_callbacks.php)
- [Wizard template](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/templates/wizard.mustache)
- [Source scanning](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/classes/external/scan_resources.php)
- [Generation endpoint](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/classes/external/generate_questions.php)
- [Publication endpoint](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/classes/external/publish_quiz.php)
- [Native quiz builder](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/classes/quiz_builder.php)
- [Legacy database schema](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/main/db/install.xml)
- [Mastra workflow prototype](https://github.com/Rayesh-company/MOODEL-PLUGIN-/blob/75aa81f05b7dee84b156d841fe6b70ce5548897b/docs/quiz-workflow.ts)
- [Hemmat attempt-fenced completion ADR](https://github.com/Rayesh-company/hemmat-UNI/blob/5fa31ca6afdc3a1990154181afa1754d89188db2/docs/adr/0001-attempt-fenced-lesson-completion.md)
- [Hemmat assignment tutor context](https://github.com/Rayesh-company/hemmat-UNI/blob/5fa31ca6afdc3a1990154181afa1754d89188db2/chatbot/server/src/mastra/assignment-tutor.ts)
- [Rayesh agent skills snapshot](https://github.com/Rayesh-company/agent-skills/tree/f43db8d2bc692d1663cfcb59af6cfc176a99c89e)

### External qualification references

Use the official documentation for the exact selected versions during implementation. These links are starting points, not proof of compatibility in the live university environment.

- [Moodle Developer Resources](https://moodledev.io/)
- [Moodle documentation](https://docs.moodle.org/)
- [Moodle upstream source code](https://github.com/moodle/moodle)
- [Moodle plugin directory](https://moodle.org/plugins/)
- [Nolej resources provided by the project owner](https://fr.nolej.education/resources/)
- [Nolej official site](https://nolej.io/)
- [Mastra documentation](https://mastra.ai/docs)
- [pg-boss repository](https://github.com/timgit/pg-boss)
- [pgvector repository](https://github.com/pgvector/pgvector)
- [H5P documentation and content types](https://h5p.org/)

### Evidence boundary

The project conversation supplied repository observations and earlier research findings. This Markdown consolidates them into a usable engineering baseline. It does not claim that the complete Hemmat backend was audited, that a live authenticated Nolej or Moodle deployment was tested, that any provider/model has passed qualification, or that the proposed contracts already exist. The original source PDF listing the 18 capabilities and the earlier generated Word/ZIP files were unavailable in this session; the module mapping is reconstructed from the visible discussion. The ticket content, component packaging, data model, technical stack and acceptance scenarios are proposed implementation instructions based on the selected planning direction. Review them against actual deployment and repository evidence before executing. No implementation ticket is marked complete.

**Final direction:** One teacher workspace. One shared authority-aware knowledge layer. Eighteen educational capabilities. Native Moodle learning and assessment. Prove the foundation through the existing quiz plugin; add transcription and the student assistant through those same contracts.
