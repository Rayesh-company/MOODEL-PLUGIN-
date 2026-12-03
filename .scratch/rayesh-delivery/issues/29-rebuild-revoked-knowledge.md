# 29 · Revoke, tombstone, and rebuild indexed knowledge

Status: done
Phase: 1
Roadmap: [P1-005](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-005--establish-permission-aware-knowledge-indexing-and-retrieval)

## What to build

Make indexed evidence react safely to source changes and outages.

## Acceptance criteria

- [x] Tombstone removed versions, propagate revoked access and rebuild authorized material with precise revision links.
- [x] Verify an absent or stale index gives a safe explicit result rather than broadening retrieval.
- [x] Exercise retries, restart and cross-namespace isolation during rebuild.

## Blocked by

- [Index approved knowledge with live authorization filters](28-index-authorized-knowledge.md)

## Evidence

The Moodle fixture verified no retrieval after source withdrawal while the processing copy still existed, durable revocation across an outage, exact copy retirement, and fail-closed missing-index behavior. Rebuild returned only the approved replacement anchor and left the other Moodle course untouched. PostgreSQL verified idempotent exact revoke, immutable tombstones across API restart, incomplete index repair, and a delayed write losing to revocation without changing another installation's index. [Moodle and PostgreSQL qualification](../../../docs/qualification/README.md#verify-scoped-course-knowledge)
