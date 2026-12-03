# 07 · Submit and resume one durable Generation Job

Status: done
Phase: 0
Roadmap: [P0-005](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-005--establish-authenticated-durable-processing-jobs)

## What to build

Let a teacher submit a scoped Generation Job, leave Moodle and return to its status and result.

## Acceptance criteria

- [x] Authenticate the Moodle installation at a versioned processing contract and persist the authorized input snapshot.
- [x] Dispatch a bounded job and reconcile a validated result through Moodle after browser, service or worker restart.
- [x] Use the qualified PostgreSQL queue mechanism for a short plain-text source. Deny status and result access outside the installation.

## Blocked by

- [Secure one approved provider route](04-secure-provider-route.md)
- [Register an authorized Source Revision](05-register-source-revision.md)
- [Create shared Artifact records and map legacy metadata](06-map-legacy-artifacts.md)
- [Qualify durable processing and workload isolation](../../rayesh-platform/issues/06-processing-qualification.md)

## Evidence

The real Moodle fixture submits a registered synthetic Source Revision over verified TLS, reconciles the detached PostgreSQL worker's exact revision ID and fingerprint and keeps the saved result visible only to the requesting teacher in that course. API restart and authenticated installation isolation passed against PostgreSQL. [Processing runbook](../../../backend/README.md)
