# Moodle Plus Gateway Implementation Plan

**Goal** — Route full Open Notebook course workspaces and administrator pages through Moodle with a private stack for each configured course.

**Architecture** — The canonical path is `/moodle-plus/courses/<id>`. A configured course owns a private Open Notebook deployment, including its API, worker, SurrealDB database, and file storage. A same-origin gateway authorizes the route and HTTP method with Moodle before proxying. The pinned app is prepared in a disposable checkout with a build-time course prefix and a runtime role from the gateway.

**Spec** — [Moodle Plus build specification](../../../.scratch/moodle-plus/spec.md)

- Write HTTP regression tests for routing, revocation, course identity, role boundaries, request forwarding, uploads, downloads and streaming. Run against the baseline to confirm the missing gateway.
- Implement the gateway and the route policy for the pinned Open Notebook API. Ship a deployment definition that uses course-specific credentials, volumes, and internal networks. Keep the native Moodle plugin identity and allow its existing course setting to accept more than one ID.
- Prepare the pinned frontend by applying an overlay in a disposable export. Verify that Notebook pages, assets, runtime config, and management routes use the course prefix. Verify with two synthetic courses before any course material is imported.

Re-evaluating the Moodle authority of a contributing imported File or individual asynchronous job belongs to the source integration. The gateway rechecks the Moodle session for every public request. A deployment with physically separate upstreams keeps each course's data, uploads and jobs in its own stack.

## Local verification

- Moodle 5.3.1 retained the previous single course setting during upgrade. A two-course configuration exposed both native course entries and both administrator settings links.
- Both pinned Next.js frontends built as standalone services. Edge opened the two course workspaces on the Moodle origin, showed management navigation to the site administrator, and returned the teacher to the Moodle course in the same tab.
- The two FastAPI instances and their separate SurrealDB databases and workers held different notebook records. A co-teacher downloaded the exact uploaded bytes. Looking up one course's record or download in the other course failed. Moodle session revocation blocked a live session on its next request. The transport test also closed a long synthetic stream during revocation.
- The production npm audit reported zero advisories after the DOMPurify update. Compose configuration validated for both courses. The full container build could not finish on this host because Debian package repository requests timed out. The integration used the standalone frontend builds, local FastAPI and worker processes, and separate SurrealDB containers.
