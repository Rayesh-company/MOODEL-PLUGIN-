# Rayesh Generated Explain Map

`wayfinder:map`

Status: closed. The implementation specification is ready for handoff.

## Destination

An implementation-ready specification for Generated Explain in Moodle. A student asks a natural Persian question about one approved transcript and receives a concise answer, a useful explanation, and supporting citations from a real model call, subject to Moodle source access and assessment rules.

## Notes

Use the repository's existing [platform specification](../rayesh-platform/spec.md), [roadmap](../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md), and [glossary](../../CONTEXT.md). The [extractive answer ticket](../rayesh-delivery/issues/31-answer-with-citations.md) and [local acceptance decisions](../rayesh-delivery/local-acceptance.md) document the starting point. Extend acceptance for Generated Explain. Preserve Moodle's ownership of eligibility and answer release.

The [Generated Explain implementation specification](spec.md) points implementers to the decisions and existing code.

The decision tickets are the Markdown issues in the sibling `issues/` directory. Take open tickets whose blockers are closed and whose assignee is empty. Record each resolution in its ticket and add a pointer to this index. Use the grilling and domain modeling skills for grilling tickets.

## Decisions so far

- [Define what a Generated Explain answer teaches](issues/01-define-explain-contract.md) — Give a direct answer and a brief explanation with citations next to the claims they support. Clarify ambiguity and state evidence gaps.
- [Set the pilot's model data and provider policy](issues/02-set-pilot-provider-policy.md) — Use synthetic Persian material for the first real model call. Require deployment approval before sending real course or student data.
- [Define the checks Moodle applies before answer release](issues/03-define-release-checks.md) — Validate the buffered candidate and reauthorize every passage supplied to the model before releasing it.
- [Decide what a citation opens in the first release](issues/04-set-citation-behavior.md) — Reveal the exact timestamped excerpt in the answer and link to the approved transcript.
- [Set the teacher review and release acceptance gates](issues/05-set-acceptance-gates.md) — Require teacher-reviewed quality thresholds, passing Moodle regression checks, and operational measurements.
- [Determine whether the configured provider route can support the synthetic demo](issues/06-qualify-pilot-provider-route.md) — AvalAI Chat Completions is the first candidate and requires a dedicated tutor operation and live synthetic qualification.
- [Choose how to verify that passages support the generated claims](issues/07-choose-claim-support-check.md) — Verify claims in a separate bounded call before Moodle's final release checks.

## Not yet specified

No open specification decisions. The implementation specification gives the rule for choosing the transport after the synthetic model run.

## Out of scope

Guided learning, revision mode, conversational context and storage, hybrid retrieval, lecture-scale ingestion, additional source types, and live transcription or quiz generation workers. Implementation and production rollout follow the specification handoff.
