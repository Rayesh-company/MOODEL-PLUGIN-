# Coordinate native Moodle edits with hidden Quiz activation

Status: ready-for-agent

## What to build

Qualify protection against a simultaneous native Moodle edit to a hidden Quiz while Rayesh activates it. Rayesh serializes its own requests and verifies the staged native snapshot inside the visibility transaction. Native override and Question Bank mutations use Moodle's own transaction paths and do not acquire the Rayesh publication lock. An operator with native editing permission can commit an independent mutation immediately after verification.

## Acceptance criteria

- [ ] Exercise simultaneous native override, slot-version, and visibility edits against a paused activation in separate processes.
- [ ] Establish a supported Moodle coordination boundary and test on each qualified database engine.
- [ ] Verify ordinary editing after activation, native accommodations, and academic record preservation.
