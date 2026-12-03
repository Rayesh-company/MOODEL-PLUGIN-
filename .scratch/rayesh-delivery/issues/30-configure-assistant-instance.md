# 30 · Add and configure a native Assistant Instance

Status: done
Phase: 1
Roadmap: [P1-006](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p1-006--add-native-assistant-activity-and-teaching-configuration)

## What to build

Let an authorized teacher add an Assistant Instance in Moodle and configure its teaching scope.

## Acceptance criteria

- [x] Use native Moodle activity lifecycle and availability controls, including current add-instance and configuration rights.
- [x] Allow approved sources, modes and retention within effective policy.
- [x] Exercise multiple instances, student visibility and configuration denial.

## Blocked by

- [Qualify and approve the Phase 0 pilot](22-approve-phase-zero-pilot.md)
- [Index approved knowledge with live authorization filters](28-index-authorized-knowledge.md)

## Evidence

The native Moodle fixture created, updated and deleted independent Assistant activities. It exercised the native configuration form, separate add and configuration capabilities, group and hidden activity access, suspended enrollment, a forged cross-course selection, and invalid retention. A forged form submission left the original configuration intact. [Native activity fixture](../../../plugins/mod/rayeshassistant/tests/fixtures/activity.php)
