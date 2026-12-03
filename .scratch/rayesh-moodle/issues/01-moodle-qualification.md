# Select the Moodle qualification lane and preservation checks

Roadmap: P0-001\
Type: task\
Status: resolved\
Assignee: Codex

## Question

Which Moodle 5.3 patch and deployment configuration should be the first qualification lane, and what evidence can demonstrate that an additive upgrade preserves the existing native Quiz, Question Bank, attempts, grades, and legacy plugin mappings?

## Answer

Pin Moodle 5.3.1 `2026100501.00`, PHP 8.3.37 and MariaDB 11.4.13 for the first fixture lane. The isolated fixture verified native quiz publication, question version pinning, visibility, completed attempts, grades and report access. Capture course fingerprints before and after an additive upgrade and repeat the full-site recovery in a separate instance. [Runbook](../../../docs/qualification/README.md) · [Observed results](../../../docs/qualification/evidence/2026-12-01.md)

The activity-context bank passed course restore. The legacy course-context bank failed during restore and lost its category in the Question Bank transfer task. Carry the recovery decision into the next ticket. P0-001 remains in progress until representative staging and its acceptance checks are available. [Evaluate legacy Question Bank recovery](02-legacy-bank-recovery.md) · [Qualify the university staging baseline](03-university-staging.md)
