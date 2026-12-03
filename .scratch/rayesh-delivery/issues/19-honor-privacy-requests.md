# 19 · Implement privacy export, deletion, and retention

Status: done
Phase: 0
Roadmap: [P0-012](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-012--implement-source-withdrawal-privacy-and-retention-lifecycle)

## What to build

Let operators fulfill Moodle privacy requests and verify processing-copy cleanup.

## Acceptance criteria

- [x] Export and delete applicable local user data through Moodle privacy integration.
- [x] Coordinate backend copy cleanup, retries and completion evidence according to approved retention.
- [x] Verify preservation of required academic records and redaction in logs and support views.

## Blocked by

- [Create shared Artifact records and map legacy metadata](06-map-legacy-artifacts.md)
- [Propagate source withdrawal and policy changes](18-propagate-source-withdrawal.md)

## Evidence

Moodle verified real Privacy API exports and scoped erasure while retaining native Quiz, question, attempt, and grade records. Verified HTTPS tests covered a lost receipt, an unavailable or mismatched processing installation, retry, and acknowledgement without a retained local key. Real PostgreSQL tested worker fencing, installation isolation, and quota retention. [Qualification commands](../../../docs/qualification/README.md)

The legacy completion fixture verified that a provider response arriving after session erasure writes no orphan questions. The native fixture verified safe cleanup of an unchanged hidden Quiz and preserved native data when teachers had changed or exposed the staged activity. Pre-upgrade jobs with no verifiable installation cannot dispatch again. [Unbound processing follow-up](../../rayesh-follow-up/issues/06-reconcile-unbound-processing-jobs.md)
