# Moodle Plus course entry implementation plan

**Goal** — Upgrade `local_aiquizgen` in place and authorize the first private Open Notebook instance through Moodle.

1. Install the original plugin in a disposable Moodle 5.3.1 instance. Add an HTTP acceptance check for two course teachers, a student, an unrelated teacher, the site administrator, and an anonymous visitor. Confirm the new route fails on the original plugin.
2. Add the configured course entry and a session authorization endpoint. Use native course access, active enrollment and the existing view capability for teachers. Require the site administrator role for Open Notebook administration. Require the upstream's configured Moodle course ID on every authorization check.
3. Run Moodle's native upgrade, verify a legacy record and explicit settings survive, and repeat the HTTP checks with a revoked enrollment and the feature disabled. Check a fresh installation and the Open Notebook page through the local gateway.

The first Open Notebook instance must have its own datastore bound to one Moodle course. The gateway must authorize the configured course before it connects to the private frontend or API. A future multi-course instance needs course ownership enforced on stored records and jobs before it can hold data from several courses.

## Moodle and gateway contract

The existing plugin is upgraded under the same `local_aiquizgen` component. Under its site settings, a site administrator can set **Moodle Plus course ID**. The default `0` keeps the legacy course navigation. The configured course opens `$CFG->wwwroot/moodle-plus/notebooks` in the current tab.

The gateway makes a `GET` subrequest to `/local/aiquizgen/moodleplus_access.php` with the original Moodle session cookie and public Moodle host. The gateway supplies both `courseid`, fixed to the datastore's assigned course, and `scope`, selected from the resolved route and method. `course` checks enrollment and `local/aiquizgen:view` under Moodle's native course access rules. `administration` requires a Moodle site administrator. `204` authorizes the upstream request, `401` requires login and every other status denies access. The gateway must make this check for pages, assets, runtime configuration, API calls and streams, with separate rules for all administration actions. Cookies stay with Moodle. The gateway rejects cross-origin mutations and replaces client-supplied authorization before it connects to the private API. Keep the frontend, API, worker and datastore on private listeners.

The local browse check used the pinned Open Notebook prototype behind a read-only loopback adapter. The next deployment slice supplies the production gateway and application route policy, including all administration mutations and object-level course access.

## Run the Moodle HTTP check

On a disposable Moodle instance, use an editing teacher `teacher.a`, a non-editing teacher `teacher.a2`, and a student `student.a` in the first course. Enroll `teacher.b` as editing teacher in a second course. Use the fixture passwords declared in `tests/moodle_plus_access.mjs`. Set the Moodle Plus course ID to the first course and pass the server URL and both course IDs.

```sh
node tests/moodle_plus_access.mjs http://127.0.0.1:18881 2 3
```

Pass `revoked` as the fourth argument after suspending `teacher.a2`. Set the course ID to `0` and pass `disabled` to check the legacy course link and disabled launch. The same disabled check works on a fresh install with those accounts.
