# Generated Explain Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** A student receives a concise Persian explanation with inspectable course evidence inside Moodle.

**Architecture:** Moodle prepares verified evidence and owns access, assessment restrictions, and final release. The processing service generates and verifies a structured candidate behind a dedicated authenticated operation. A controlled provider fixture proves the full path before live synthetic qualification sets the delivery transport.

**Tech Stack:** Moodle 5.3.1 qualification lane, PHP 8.3+, Node.js 22.18+, TypeScript, PostgreSQL, Playwright.

**Spec:** [Approved Generated Explain specification](../../../.scratch/rayesh-tutor/spec.md).

## Global Constraints

- Use one approved short transcript per pilot request and one configured model route. Only synthetic Persian material may go to the live pilot provider.
- Keep evidence IDs request-scoped. The server owns the exact evidence and its citation metadata. Use plain text in candidate responses.
- Keep generation and the separate support check within one request deadline. Reauthorize the full evidence manifest, student access, activity mode, and assessment state immediately before release.
- Keep candidate prose and raw provider payloads out of logs and history. Preserve the existing Find References path and existing practice and history behavior.
- Keep the Moodle pilot disabled until the end-to-end gates pass.

## Review Focus

- An uncited passage after position 12 loses eligibility during either model call. Moodle discards the candidate in full.
- A real evidence ID accompanies an unsupported numeric claim. The verifier rejects the candidate.
- A verifier times out after generation has used most of the deadline. The response is unavailable and carries no candidate text.
- The provider configuration is absent. Generated Explain reports unavailable in an enabled pilot, while Find References still works under the same Moodle restrictions.
- The student navigates the citation with a keyboard and loses transcript access after the answer was displayed. The excerpt control works and a subsequent link visit applies current access.

## Task 1. Add the authenticated candidate service

**Status:** Complete on `feat/generated-explain` at `afaa2ba`. The backend suite passed all 38 tests, and TypeScript type checking passed.

**Files:** Create `backend/src/assistant.ts` and `backend/test/assistant.test.ts`. Modify [API routing](../../../backend/src/api.ts) and [processing integration fixtures](../../../backend/test/processing.test.ts).

**Interfaces:** Export `runAssistant(request: AssistantRequest, provider: AssistantProvider, signal: AbortSignal): Promise<AssistantResult>`. `AssistantRequest` carries a request ID, a UTF-8 question, language `fa`, the server-approved Explain policy, evidence as ordered `{id, text}` entries, and a deadline. `AssistantProvider` exposes `generate(request, signal)` and `verify(blocksWithCitedExcerpts, signal)`, each returning untrusted structured data. The versioned candidate uses `schemaVersion: 1` and the fields in the [specification](../../../.scratch/rayesh-tutor/spec.md#request-and-answer-contracts). The HTTP boundary is `POST /v1/assistant/answer` using the existing installation authentication. Its result is a validated candidate or a fixed failure outcome.

- [ ] Add cases for a valid Persian answer, a malformed candidate, an unknown evidence ID, duplicate IDs, an unsupported numeric claim, and three invalid verifier outcomes: missing verdict, uncertainty, timeout. Assert that an invalid candidate makes zero verifier calls, the supported candidate makes one, and failed verification returns no answer fields.
- [ ] Add an HTTP fixture proving that missing installation authorization causes zero provider calls and that an authorized disabled route returns unavailable.
- [ ] Run `node --test test/assistant.test.ts` and `node --test test/processing.test.ts` from `backend`, with the latter pointed at the disposable fixture database. Confirm the new cases fail against the missing implementation.
- [ ] Implement the request and response validators, shared deadline, generation and verification flow, and route. Key verifier verdicts by block ID and require exactly one supported verdict per substantive block. Reject invalid or oversized input without provider dispatch. Reuse the API's JSON byte limit and enforce distinct context and output budgets below it. Inject a controlled provider in tests.
- [ ] Run `node --test test/assistant.test.ts`, `npm run typecheck`, and `npm test` from `backend` with the disposable database described in the [backend guide](../../../backend/README.md#queue-qualification). Expect all pass. Review and commit the candidate service.

## Task 2. Carry Moodle evidence through final release

**Status:** Complete on `feat/generated-explain` at `33c0f43`. The Moodle course knowledge, Assistant HTTP, and history fixtures passed with the new release cases.

**Files:** Modify [course knowledge](../../../plugins/local/rayeshcore/classes/course_knowledge.php), [processing client](../../../plugins/local/rayeshcore/classes/processing_client.php), [Assistant answer](../../../plugins/mod/rayeshassistant/classes/answer.php), and [Moodle Assistant fixture](../../../plugins/local/rayeshcore/tests/fixtures/assistant_answer.php).

**Interfaces:** Add `course_knowledge::assistant_evidence(int $courseid, int $publicationid): array` and `course_knowledge::reauthorize_assistant_evidence(int $courseid, array $manifest, array $publicationids): bool`. The first returns the exact verified anchors for a bounded approved transcript or a typed unavailable result. The second succeeds only when the complete manifest still matches. Add `processing_client::assistant_answer(array $payload, ?string $origin = null): array`. Keep `answer::ask(int $cmid, string $question)` as the Moodle call site. Carry the candidate and manifest together internally, and omit the manifest from the final learner response.

- [ ] Add Moodle cases that record zero provider calls during a protected assessment, verify that a pilot request uses only its selected transcript, and withdraw an uncited input past position 12 during generation and verification. Assert that withdrawal yields unavailable with no candidate text or excerpts and that the ordinary supported case still releases.
- [ ] Run the [Moodle course knowledge fixture](../../../docs/qualification/README.md#verify-scoped-course-knowledge) on the disposable lane. Confirm it reaches and fails the new Generated Explain assertions.
- [ ] Use the current Moodle actor and native Publication snapshot checks for the exact transcript. Check the context budget before dispatch. Implement full-manifest validation with no silent anchor cap and keep the existing citation-only path intact. Recheck activity eligibility and assessment immediately before release and return only authorized public fields. Keep provider callbacks in the fixture, using the existing isolated processing test setup.
- [ ] Run `php public/local/rayeshcore/tests/fixtures/course_knowledge.php` inside the configured Moodle checkout. Verify existing reference, history, course, and assessment cases plus the new revocation cases. Review and commit the release path.

## Task 3. Render the answer and source excerpts

**Status:** Complete on `feat/generated-explain` at `c9eeb88`. The controlled-provider browser run passed with Persian mobile and English desktop checks, native keyboard disclosure, and denial of a withdrawn Assistant citation.

**Files:** Modify [activity view](../../../plugins/mod/rayeshassistant/view.php), [answer renderer](../../../plugins/mod/rayeshassistant/classes/answer_output.php), the Assistant's [language strings](../../../plugins/mod/rayeshassistant/lang), and [browser fixture](../../../tests/browser/assistant_accessibility.cjs).

**Interfaces:** The view renders the final outcome from Task 2. The renderer consumes released plain-text blocks and Moodle-owned excerpt, timestamp, and link metadata. Find References uses the existing extractive operation, with its own form action protected by the same access and session checks.

- [ ] Add browser assertions that the direct answer precedes explanation, a keyboard can reveal an exact Persian excerpt, an authorized link opens the transcript, and a later click respects withdrawn access. Cover the unavailable pilot outcome and confirm that Find References remains accessible when the provider is unavailable.
- [ ] Run `node tests/browser/assistant_accessibility.cjs` from the plugin repo using the [browser qualification environment](../../../docs/qualification/media/phase-one-results.md). Confirm the new checks fail against the existing quote-only renderer.
- [ ] Render the answer and its timestamped excerpts with native controls, automatic text direction, and escaped text. Keep the final release check immediately before use and keep candidate content away from the history writer. Keep non-Explain activity modes and their existing behavior available.
- [ ] Rerun the browser and Moodle fixtures. Confirm readable Persian order, usable keyboard controls, unchanged access rules, and no candidate content stored or displayed on failed release. Review and commit the Moodle interface.

## Task 4. Qualify the live synthetic pilot

**Status:** A live DeepSeek backend probe passed after disabling thinking for verification. Both calls took 4.65 seconds, exceeding the Moodle synchronous deadline. Moodle now uses asynchronous submit and poll, verified with controlled browser responses. The complete live Moodle run and teacher sign-off remain open.

**Files:** Create `backend/src/assistant-provider.ts` and `backend/test/assistant-provider.test.ts`. Modify [processing startup](../../../backend/src/server.ts) and [qualification procedures](../../../docs/qualification/README.md). Save measurement and teacher review results under `docs/qualification/evidence/`.

**Interfaces:** The adapter implements Task 1's `AssistantProvider` for one configured AvalAI Chat Completions route. Read configuration and credentials server-side. Record only opaque request identifiers, duration, fixed failure categories, token counts, and cost evidence. Keep the synthetic probe opt-in.

- [ ] Test explicit structured output configuration, throttling, malformed or incomplete responses, deadline expiration, and redaction using controlled HTTP responses. Include a verification call that exhausts the remaining shared budget. Run `node --test test/assistant-provider.test.ts` from `backend` and confirm the cases fail before the adapter exists.
- [ ] Implement the candidate adapter and configuration. Verify exact schema support with a synthetic probe. If the chosen route requires JSON-object mode, select that configuration explicitly and keep the same application validation. Run the focused adapter suite, `npm run typecheck`, and `npm test`.
- [ ] With an approved pilot credential, measure both calls and record actual usage and charges according to the [provider research](../../../.scratch/rayesh-tutor/provider-route-research.md). Use a buffered synchronous response only if the full request fits the measured budget and configured timeouts. Otherwise implement a Moodle-owned submit and poll path before pilot enablement. In that branch, add tests showing another learner cannot poll the result, expired results return unavailable, and a source revoked between completion and poll suppresses the entire candidate. Apply the same deadline, final release check, and short-lived candidate handling.
- [ ] Run the [teacher review and acceptance gates](../../../.scratch/rayesh-tutor/issues/05-set-acceptance-gates.md) with the held-out synthetic set, keyboard tests, and Moodle regression suite. Record the two scores separately with case counts, plus the operational evidence. Review and commit the qualification evidence. The release owner uses it to decide pilot enablement.
