# Reconcile processing jobs recorded before installation identities

Status: ready-for-agent

An erasure for a job dispatched before Moodle recorded processing installation UUIDs remains pending when origin evidence is missing. Acknowledging erasure against the configured installation alone can leave a copy behind in the original installation.

## Acceptance criteria

- [ ] Inventory affected dispatches without displaying request keys or payloads.
- [ ] Recover origin evidence from authenticated service records or a controlled migration.
- [ ] Verify cleanup against the recovered installation and retain a redacted audit trail.
