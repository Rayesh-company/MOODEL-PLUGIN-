# Evaluate legacy Question Bank recovery

Roadmap: P0-001, P0-004, P0-009, P0-013\
Type: task\
Status: open\
Blocked by: 01

## Question

Which supported Moodle 5.3 operation can place historical quiz questions in a Question Bank activity context while preserving native IDs, question versions, attempt and grade records, and legacy references?

Reproduce the failing restore and the Question Bank transfer task on the synthetic legacy fixture. Compare candidate repair behavior against the supported activity-context fixture. Include a pre-existing valid bank, a deleted category, and repeat execution. On representative staging, verify existing quiz URLs, question version pins, historical attempts and grades, and successful course restore. The deployment owner controls whether and when a repair can run against real historical records. [Observed results](../../../docs/qualification/evidence/2026-12-01.md)
