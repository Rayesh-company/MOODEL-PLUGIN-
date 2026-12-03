# 05 · Register an authorized Source Revision

Status: done
Phase: 0
Roadmap: [P0-003](../../../docs/Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-003--register-and-authorize-shared-course-sources)

## What to build

Let an authorized teacher open Studio, discover an eligible course resource and register an exact Source Revision.

## Acceptance criteria

- [x] Resolve the native context and validate actual file area, ownership, access and purpose at registration and use.
- [x] Persist locator, content identity, provenance, coverage and classification, then reuse the same revision for the same exact content.
- [x] Show replacement and denied states and verify cross-course identifiers and unavailable resources are rejected.

## Blocked by

- [Complete the university staging preservation baseline](01-complete-staging-baseline.md)

## Evidence

The local Moodle fixture exercises cross-course module and file denial, wrong file area, immutable content replacement, repeat reuse and capability revocation. An editing teacher registered an exact File revision through the real Studio page and its Moodle session-key form. Use the same Source Revision contract when wiring durable quiz generation. [Source Revision fixture](../../../plugins/local/rayeshcore/tests/fixtures/source_revision.php)
