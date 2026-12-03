# Qualify durable processing and workload isolation

Type: prototype
Status: open
Blocked by: 02, 04

## Question

Does the proposed PostgreSQL-backed job mechanism satisfy deduplication, fencing, leases, cancellation, bounded retry, reconciliation, installation isolation, cost control, and separate workload pools under real concurrent failure tests?

Produce a disposable contract-level prototype using the chosen PostgreSQL version. Select the mechanism only after the required races and recovery behavior pass.
