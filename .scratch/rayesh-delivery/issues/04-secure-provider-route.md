# 04 · Secure one approved provider route

Status: done
Phase: 0
Roadmap: [P0-002](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-002--secure-one-provider-route-and-credential-configuration)

## What to build

Let a permitted author generate through the one configured provider route and verify the transport behavior with synthetic responses.

## Acceptance criteria

- [x] Load configured credentials and verify TLS, timeout and request limits for the direct provider route.
- [x] Enforce a single configured provider route for the local lane and preserve a clear failure when that route is unavailable.
- [x] Verify safely redacted failure and request correlation using controlled provider responses.

## Blocked by

- [Complete the university staging preservation baseline](01-complete-staging-baseline.md)

## Evidence

The offline fixture verifies single dispatch, TLS settings, HTTP and credential rejection, bounded responses, safe request correlation and Mastra re-prompt rejection. The synthetic Moodle database probe confirmed that the retired native AI setting returns an explicit error and writes no action or prompt records. [Credential rotation](../../rayesh-follow-up/issues/01-rotate-provider-credential.md) · [Native AI requalification](../../rayesh-follow-up/issues/04-qualify-moodle-ai-retention.md)
