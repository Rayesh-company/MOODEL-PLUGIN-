# Determine whether the configured provider route can support the synthetic demo

Type: research
Label: `wayfinder:research`
Status: closed
Assignee: Codex
Blocked by: [Set the pilot's model data and provider policy](02-set-pilot-provider-policy.md)

## Question

Can the existing direct provider route support a real Generated Explain call against synthetic Persian data under the agreed pilot policy? Inspect the adapter and the selected provider's primary documentation for structured response support, request limits, configuration, retention and logging, timeout behavior, and usage reporting. Identify any changes or approvals needed before the demo. Use repository evidence and provider documentation. Leave real calls and credentials to the demo setup.

## Resolution

The legacy quiz adapter points to AvalAI Chat Completions with `deepseek-v4.1-flash` as its default. This is the documented first candidate for the synthetic demo. Carry over the bounded transport patterns through a dedicated tutor operation. Test the exact route for strict schema support and validate the candidate in the application whether the route uses strict schema or its documented JSON-object mode.

The repository does not establish a configured and qualified demo account. The implementation qualification must confirm account access, actual schema behavior, end-to-end latency, token usage, and charges on synthetic material. Choose the delivery transport against the measured deadline.

See the [provider research findings](../provider-route-research.md) for source evidence and demo prerequisites.
