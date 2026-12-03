# 22 · Qualify and approve the Phase 0 pilot

Status: done
Phase: 0
Roadmap: [P0-015](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-015--operational-qualification-and-limited-pilot)

## What to build

Give accountable owners the evidence needed to approve a limited assessment pilot.

## Acceptance criteria

- [x] Collect the Phase 0 security, academic integrity, preservation, recovery, privacy, accessibility and workload outcomes.
- [x] Run the full journey in local Moodle with synthetic data and exercise operational incident and recovery drills.
- [x] Record measured limits, local support responsibility, release scope and stop criteria.

## Blocked by

- [Restore courses without source or publication leakage](20-restore-isolated-course.md)
- [Qualify the bilingual accessible teacher journey](21-qualify-teacher-accessibility.md)
- [Deliver scoped reports, quotas, and usage visibility](17-deliver-scoped-reports.md)
- [Ratify project-level acceptance seams](../../rayesh-platform/issues/01-acceptance-seams.md)
- [Ratify operational commitments and pilot authority](../../rayesh-platform/issues/12-operations-and-pilot.md)

## Evidence

The synthetic Phase 0 lane supports continued local Phase 1 development. The bounded Moodle and PostgreSQL drill accepted 24 quiz jobs across three courses, rejected a ninth job in the tested course, preserved the same receipt and installation identity across an actual API restart, and drained the queue without failed or duplicate drafts. Institutional pilot approval remains open. [Local qualification record](../../../docs/qualification/evidence/2026-12-02-phase-zero.md)
