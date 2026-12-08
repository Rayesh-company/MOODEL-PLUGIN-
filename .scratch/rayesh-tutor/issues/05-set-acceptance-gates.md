# Set the teacher review and release acceptance gates

Type: grilling
Label: `wayfinder:grilling`
Status: closed
Assignee: Codex
Blocked by: [Define what a Generated Explain answer teaches](01-define-explain-contract.md), [Set the pilot's model data and provider policy](02-set-pilot-provider-policy.md), [Define the checks Moodle applies before answer release](03-define-release-checks.md), [Decide what a citation opens in the first release](04-set-citation-behavior.md)

## Question

What cases, thresholds, and reviewers are sufficient to accept Generated Explain? Define how reviewers judge whether a Persian answer is correct, useful, and supported, including paraphrases, multiple passages, and insufficient evidence. Define separate evidence for deterministic Moodle authorization and assessment regressions, citation navigation, and measured latency, failures, and cost for a real provider call. State what blocks acceptance and who makes the decision.

## Resolution

- A Persian-speaking teacher reviews a held-out synthetic question set. At least 90% of answerable questions must receive a correct, useful, supported explanation. At least 90% of ambiguous or unsupported questions must receive the appropriate clarification or abstention. Score the two groups separately and report the case counts. Include natural Persian questions, paraphrases, misconceptions, and questions that need several passages.
- Every displayed answer must pass schema and citation checks. The defined Moodle regression suite must show zero disclosure for protected assessments and access revocation, including revocation of an uncited passage supplied to the model. Verify keyboard operation for expandable excerpts and correct Persian reading order.
- Record latency, failures, token usage, and cost from the real provider run using synthetic material. Set a latency limit after measuring the route. The teacher signs off on teaching quality. The release owner reviews the Moodle and operational evidence and accepts the pilot once the gates pass.
