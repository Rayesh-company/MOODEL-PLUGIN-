# 32 · Enforce mid-turn revocation and prompt-injection boundaries

Status: done
Phase: 1
Roadmap: [P1-007](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-007--deliver-scoped-cited-assistant-answer-workflow)

## What to build

Keep assistant answers within their approved source and permission scope while a reply is generated.

## Acceptance criteria

- [x] Buffer answers until policy, eligibility and citations are rechecked.
- [x] Treat source and message text as untrusted evidence. Verify assistant tools cannot publish or expand access.
- [x] Verify safe rendering, reliable failure behavior and suppressed content when access changes mid-turn.

## Blocked by

- [Answer with authorized citations or abstain](31-answer-with-citations.md)

## Evidence

A real Moodle and PostgreSQL fixture discarded a buffered response when the group membership or Assistant visibility changed, and rejected text that no longer matched its exact approved segment. Learner questions and source passages are safely escaped. The deterministic Assistant submits scoped retrieval queries and has no publishing or access-management tools. [Assistant fixture](../../../plugins/local/rayeshcore/tests/fixtures/assistant_answer.php)
