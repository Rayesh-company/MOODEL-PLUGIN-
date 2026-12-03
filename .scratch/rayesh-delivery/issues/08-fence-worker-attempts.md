# 08 · Recover expired workers and reject stale Attempts

Status: done
Phase: 0
Roadmap: [P0-005](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-005--establish-authenticated-durable-processing-jobs)

## What to build

Let a teacher recover a job after worker loss with a single accepted result.

## Acceptance criteria

- [x] Renew or expire ownership leases, retry within the budget and record a new Attempt identity on takeover.
- [x] Reject a late or stale completion and preserve durable completion evidence.
- [x] Exercise concurrent workers, lease expiry and crash boundaries against PostgreSQL.

## Blocked by

- [Submit and resume one durable Generation Job](07-submit-durable-job.md)

## Evidence

The PostgreSQL 17 tests exercised concurrent claims, a lease takeover, cancellation, stale completion rejection and a three-attempt retry budget. The immutable job digest and result receipt survive terminal transitions. Raw source input is cleared at terminal transitions. [Processing runbook](../../../backend/README.md)
