# Generated Explain implementation specification

Status: Ready for implementation. The [Wayfinder map](map.md) indexes the decisions.

## Learner outcome

A student opens the existing native Moodle Assistant Instance, asks a natural Persian question about one approved transcript, and sees a direct answer, a short explanation, and supporting course evidence. [The Explain contract](issues/01-define-explain-contract.md) gives worked examples of answering, correcting a misconception, clarifying, and abstaining.

## Implementation boundary

| Surface | Handoff |
|---|---|
| Moodle entry point | Keep the request within the existing [Assistant Instance view](../../plugins/mod/rayeshassistant/view.php#L25). Its typed result must distinguish a released answer from clarification, abstention, protection, and unavailability. Keep Find References as its own learner outcome. |
| Evidence and processing | Start from the approved transcript and its verified Knowledge Segments. Preserve the separation between [knowledge search](../../backend/src/api.ts#L153) and answer generation. Give the candidate a versioned structure and request-scoped evidence IDs. See the [pilot policy](issues/02-set-pilot-provider-policy.md) for which data may cross the provider boundary. |
| Final release | Carry the complete generation input manifest through [buffered release](../../plugins/mod/rayeshassistant/classes/answer.php#L55). The existing [anchor reauthorization](../../plugins/local/rayeshcore/classes/course_knowledge.php#L94) examines at most 12 anchors per group. The new path must verify the whole manifest without silently truncating it. [Release policy](issues/03-define-release-checks.md) |
| Presentation | The Moodle renderer displays released text and expands the approved source excerpt near the claim. Use server-resolved titles, timestamps, and links. The existing [view](../../plugins/mod/rayeshassistant/view.php#L64) writes history before its final recheck. Keep the candidate out of history and only pass the released response to the renderer. Conversation context and generated-answer retention are outside this slice. [Citation behavior](issues/04-set-citation-behavior.md) |
| Qualification | Run deterministic Moodle regression cases and the teacher review separately. Collect operational evidence from one real provider route using the synthetic pilot data. [Acceptance gates](issues/05-set-acceptance-gates.md) |

## Request and answer contracts

Use a dedicated authenticated answer operation, separate from `/v1/knowledge/search`. Moodle sends an opaque request ID, the question, language, the server-selected Explain policy, and a bounded bundle of verified evidence. Expose opaque evidence IDs and the evidence text to the model. Moodle keeps the mapping to the exact Publication, revisions, original anchors, and approved text for every supplied segment. Carry one deadline through generation and verification. Use one configured provider route for the synthetic pilot.

| Candidate field | Contract |
|---|---|
| `schemaVersion`, `decision`, `language` | Accept only the supported schema version and language. The candidate decisions are answer, clarify, or abstain. Moodle owns protected and unavailable outcomes. |
| `directAnswer`, `explanation` | An answer needs a concise direct answer block and at least one short explanation block. Every substantive block is plain text with one or more request-scoped evidence IDs. |
| `example` | Optional labeled illustration. Cite the approved principle it demonstrates and include it in support verification. |
| `clarifyingQuestion`, `limitations` | A clarification asks one focused question. An abstention explains the evidence gap. A partial answer identifies unanswered parts. Any substantive course claim in these fields still needs citations and support verification. |

Reject unknown evidence IDs, malformed fields, and payloads exceeding the application budgets. Resolve citation metadata in Moodle. Verify support for each substantive block in one bounded call before release. If verification fails or any authorized input changes, apply the [release policy](issues/03-define-release-checks.md) and [claim support check](issues/07-choose-claim-support-check.md). Keep the candidate buffered until Moodle makes the release decision.

## Build and qualify

1. Implement the authorized evidence path, dedicated tutor operation, candidate and verifier validation, Moodle release, and presentation together. Use controlled synthetic provider fixtures for malformed candidates, invalid IDs, unsupported claims, protected assessments, and authorization changes during either call.
2. Qualify the exact candidate route with synthetic Persian material. Start with the documented AvalAI candidate and verify configuration, output shape, token usage, actual charges, and end-to-end response time for both calls. Set the interactive latency budget from the measurements and release criteria. Use a buffered synchronous flow only when the complete request fits that budget and the configured transport timeouts. Otherwise use a Moodle-owned submit and poll flow with actor-scoped results and the same final release checks. [Provider research](provider-route-research.md)
3. Run the independent teacher review, citation accessibility checks, and Moodle regressions. Present the results to the release owner against the [acceptance gates](issues/05-set-acceptance-gates.md).
