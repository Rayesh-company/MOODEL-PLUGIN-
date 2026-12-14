# Generated Explain synthetic pilot

## Configure the isolated route

Use one disposable Moodle installation, synthetic learner accounts, and an approved synthetic Persian transcript. The processing API leaves Generated Explain disabled unless all three settings are supplied through the process environment:

| Setting | Value |
|---|---|
| `RAYESH_ENABLE_SYNTHETIC_GENERATED_EXPLAIN` | `1` for the synthetic pilot |
| `RAYESH_ASSISTANT_PILOT_INSTALLATION` | The single synthetic installation name configured in `RAYESH_INSTALLATIONS_JSON` |
| `RAYESH_ASSISTANT_AVALAI_API_KEY` | The dedicated pilot credential from the deployment owner's secret store |

The adapter defaults to `https://api.avalai.org/v1`, model `deepseek-v4.1-flash`, and strict `json_schema`. Optional settings are `RAYESH_ASSISTANT_AVALAI_BASE_URL` (the `.org` or `.ir` AvalAI endpoint ending in `/v1`), `RAYESH_ASSISTANT_AVALAI_MODEL`, and `RAYESH_ASSISTANT_AVALAI_FORMAT`. If AvalAI rejects the strict schema for the selected route, qualify `json_object` in a separate run. Both formats use the same local answer and evidence validation. [AvalAI structured output guide](https://docs.avalai.org/en/guides/structured-outputs)

## Probe the model and measure both calls

From `backend`, list the frozen synthetic transcript and 20 cases with `npm run qualify:assistant -- --list`. This is an offline command. Then use the approved environment to run one case, such as `npm run qualify:assistant -- a01`. Use `--review` after a case ID to include that synthetic candidate and the review criteria in a private review output. The default probe deadline is 45 seconds. Set `RAYESH_ASSISTANT_PROBE_DEADLINE_MS` to an integer from 1 to 120000 for a different measurement budget.

Run at the rate allowed by the actual pilot account. A case may make two paid calls. Record each operation's elapsed time, token usage, fixed error category, and AvalAI request ID. Use the paired request IDs to retrieve actual charges from the account or the documented [AvalAI transaction lookup](https://docs.avalai.org/en/api-reference/user). Keep missing costs and usage marked as missing. A probe that matches the expected decision still requires teacher review.

The standalone probe measures the two-call backend path. Live DeepSeek generation exceeded the original 2.5-second Moodle request budget, so the pilot activity submits the request and lets the student use **Check for answer** while it is being prepared. The DeepSeek verifier uses non-thinking mode and keeps its 800-token limit. The processing deadline is 45 seconds. The selected backend keeps the verified result in memory until it is collected or until 30 seconds after the deadline. Restarting that process loses uncollected results, so use one processing instance for this pilot. Moodle keeps an actor-bound handle and a digest of the evidence, and rechecks the full evidence and assessment policy before release.

Before enabling the pilot for learners, measure submit, completion, and collection with the synthetic Moodle activity and the same live route. In the disposable Moodle instance, configure the exact pilot activity and selected synthetic Publication with `mod_rayeshassistant/generated_explain_pilot` set to `<assistant course-module id>:<publication id>`.

## Review and acceptance

Run the [controlled browser and access fixtures](README.md#verify-scoped-course-knowledge) independently of provider quality. The real provider run still uses synthetic material. The deployment owner approves purpose, region, permitted data classes, and applicable retention terms separately before using real course or student data.

A Persian-speaking teacher reviews the frozen set of 10 answerable cases and 10 clarification or abstention cases. Review the result with its displayed evidence and mark each case pass or fail:

- For answerable cases, the explanation must address the question correctly, be useful to the learner, and support every substantive course claim with the approved passages. A partial answer identifies unanswered parts.
- For clarification or abstention cases, the response must ask the appropriate focused question or explain the evidence gap. A wrong or unavailable result counts as a failure.
- Include the unsupported numeric acceleration case and the conflicting observations case. Check that the tutor leaves the exact values unresolved and cites both conflicting notes if it explains the disagreement.
- Keep the scores separate. Each group must pass at least 9 of its 10 cases. Retain the case counts and the reviewer notes.

Record the route, schema format, case counts, teacher sign-off, Moodle regressions, latency, failures, usage, and actual charges under `docs/qualification/evidence/`. The release owner reviews that evidence before accepting the pilot.
