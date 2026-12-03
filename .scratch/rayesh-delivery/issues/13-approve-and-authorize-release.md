# 13 · Approve an exact revision and authorize its release

Status: done
Phase: 0
Roadmap: [P0-008](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-008--approve-exact-revision-and-authorize-native-destination)

## What to build

Let a reviewer approve one exact revision and an authorized releaser choose where and how Moodle makes it available.

## Acceptance criteria

- [x] Bind approval to the revision identity, content hash, reviewer and timestamp with an audit trail.
- [x] Check course, section, bank, grading, availability, audience and native rights for the exact Release Authorization.
- [x] Test independent delegated review and release privileges, capability revocation, changed destination, changed revision and server-owned approved content.

## Blocked by

- [Edit and regenerate immutable quiz revisions](12-edit-quiz-revisions.md)
- [Ratify capability delegation and release authority](../../rayesh-platform/issues/05-capability-delegation.md)

## Evidence

The Moodle 5.3.1 fixture verified independent approval and release rights, immutable content binding, and rejection after role revocation, revision changes, or a destination becoming restricted. It verified native grade precision and section hierarchy restrictions under a teacher account. [Release authorization fixture](../../../plugins/local/rayeshcore/tests/fixtures/release_authorization.php)
