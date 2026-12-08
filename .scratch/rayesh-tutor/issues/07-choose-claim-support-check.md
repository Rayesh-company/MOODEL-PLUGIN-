# Choose how to verify that passages support the generated claims

Type: grilling
Label: `wayfinder:grilling`
Status: closed
Assignee: Codex
Blocked by: [Determine whether the configured provider route can support the synthetic demo](06-qualify-pilot-provider-route.md)

## Question

What runtime check should establish that a Generated Explain claim follows from the cited passages? Decide whether the pilot can make a separate bounded verification call, which outcomes the verifier must return, and how uncertainty, timeout, or partial support affects release. Include a Persian case where the cited segment is real but does not support the claim. Account for the new call in the same deadline and operational measurements. The [release policy](03-define-release-checks.md) already requires substantive support in addition to membership checks.

## Resolution

After schema and evidence membership validation, make one separate verification call. Give it each candidate block and its cited approved excerpts. Require a structured verdict of supported, unsupported, or uncertain for each block. A block passes only when every substantive course claim in it is supported by its excerpts. A missing, invalid, uncertain, or unsupported verdict or a timeout makes the candidate unavailable. The verification call cannot rewrite the response or supply new citations.

For example, «خودرو در پیچ شتاب دارد» can be supported by a segment about changes in direction. The same segment does not support «شتاب خودرو در پیچ ۵ متر بر مجذور ثانیه است». Include this distinction in fixture and teacher review cases.

Count both model calls against one request deadline and record their combined usage and cost. A verifier pass still requires the final Moodle access, protected assessment, and full manifest checks. The teacher review remains a separate quality gate.
