# Moodle Plus local deployment qualification

13 December 2026 · Moodle 5.3.1 · Open Notebook `6590c0514ab57cfccad6b3a72ba63d6da474b164`

The disposable fixture ran two production Next.js builds, two FastAPI instances, two workers, separate SurrealDB databases, and separate Open Notebook data directories. Both courses used the same Moodle origin and the Node gateway. Moodle, MariaDB, and SurrealDB ran in Docker. The production frontend and the API and worker processes ran on the Windows host. Speech and chat used loopback provider stand-ins. The [deployment ticket](../.scratch/moodle-plus/issues/11-deployment-acceptance.md) tracks target qualification.

## Course access and upgrades

- Two isolated Moodle databases exercised a fresh `local_aiquizgen` install and an upgrade from `2026101900` to `2026121303`. Moodle's schema check passed on both. The legacy Moodle Quiz retained its activity link, finished attempt, grade, generation-session and question records, single-course setting, and explicit role override. The fresh install kept the legacy entry until Moodle Plus was enabled.
- The course stacks processed and downloaded uploads byte-for-byte. Same-course teachers shared notebook and job records. A teacher from the second course received an access denial when opening the first lesson and a not-found response when looking up that lesson's notebook, download, or job on their own lesson's stack. The administrator alone could create a reusable Transformation.
- Edge opened both course workspaces on the Moodle origin, loaded the prefixed assets, and returned to the native course in the same tab by keyboard. An existing session lost access on the next request after enrollment suspension. Clearing the Moodle session redirected a deep link to login. A 390 CSS pixel dark viewport fit with RTL simulated, and the course return link appeared in the browser accessibility tree.

## Admission and concurrent sources

The workload admitted a PDF of exactly **12 MiB and 100 pages** and reported every page. Separate checks rejected a file one byte over the limit and a 101-page PDF. The mixed control reported readable, OCR-required, and blank pages. The recording path admitted a silent WAV of exactly **64 MiB and 30 minutes**, completing all 30 clips. A recording one byte over the size limit and a recording above the duration limit were rejected.

The concurrent window ran PDF preparation, two queued recordings, and repeated authenticated Moodle course-page and Notebook list requests for about nine seconds. The mixed PDF took 607 ms and the boundary PDF took 555 ms. The two-clip M4A completed in 4.36 s with the loopback stand-in. The queued 30-minute WAV completed in 8.63 s with digital silence detection. The regular Open Notebook chat graph delivered two Persian token events through the gateway 357 ms apart and returned the complete answer.

| Routed request | Baseline sample | Median | Sample p95 | Concurrent sample | Median | Sample p95 |
| --- | ---: | ---: | ---: | ---: | ---: | ---: |
| Moodle course page | 12 | 74.3 ms | 83.1 ms | 35 | 82.7 ms | 166.4 ms |
| Open Notebook notebook list | 12 | 113.2 ms | 137.6 ms | 35 | 131.0 ms | 290.2 ms |

Five Windows process-tree snapshots and four container snapshots fell inside the window. Working sets were 59–83 MiB for the gateway, about 49 MiB for the busy course's production frontend, 124–149 MiB for its API tree, and about 66 MiB for its worker tree. The other course sampled about 69 MiB for the frontend, 154 MiB for the API tree, and 139 MiB for the worker tree. Docker sampled Moodle web at 339–340 MiB, MariaDB at 275–276 MiB, and the two SurrealDB containers at 83–101 MiB and 78–79 MiB. The Windows figures sum sampled working sets by service. Short-lived decoder peaks can fall between snapshots.

After cleanup, the shared fixture held about 209 MiB in MariaDB, 2.5 MiB in Moodle's active file pool, and 182 MiB in Moodle's pending trash. The two SurrealDB record sets occupied about 0.49 MiB and 0.25 MiB. The busy Open Notebook course directory, including earlier fixture work, held about 3.7 MiB. These observations provide a local baseline for sizing the pilot.

## Reproduce the checks

Use the disposable Moodle fixture accounts from the launch plan and the pinned course overlays. `moodle_upgrade.php` seeds the isolated `mpqup_` and `mpqnew_` Moodle prefixes and can capture the legacy record snapshot before and after the upgrade. Install the same plugin component at baseline `75aa81f` for the first snapshot and use the Moodle CLI to upgrade it in place. Copy the file fixture helper into the test Moodle container before the workload run. Pass the extracted `mixed-boundary.m4a` from the [synthetic media fixture](../.scratch/moodle-plus/research/gemini-transcription-qualification.md).

```sh
node --test tests/moodle_plus_gateway.test.mjs
node tests/moodle_plus_access.mjs http://127.0.0.1:18880 2 3 both
node tests/moodle_plus_access.mjs http://127.0.0.1:18884 2 3 disabled
node tests/moodle_plus_upgrade.mjs http://127.0.0.1:18883 upgrade-before.json upgrade-after.json
node tests/moodle_plus_isolation.mjs http://127.0.0.1:18880 2 3
node tests/moodle_plus_deployment.mjs http://127.0.0.1:18880 2 moodleplus-entry-web /path/to/mixed-boundary.m4a
```

## Before target rollout

Both Compose configurations validated. The complete Linux application image still needs a build on suitable infrastructure. The default Debian package server timed out from Docker, and the local Docker data partition had about 2.6 GiB free. Target capacity under longer concurrent workloads, site-specific upgrade cases, full Persian localization and screen-reader testing, a live Luna stream, and live Persian OCR and Gemini recognition remain open. [OCR qualification](../.scratch/moodle-plus/issues/12-ocr-qualification.md) · [Gemini qualification](../.scratch/moodle-plus/issues/13-gemini-qualification.md)

## Local fixture credentials

Use the credentials of the disposable Moodle instance. Set
`MOODLE_FIXTURE_ADMIN_PASSWORD` for the local admin login and
`MOODLE_FIXTURE_USER_PASSWORD` before seeding or running the HTTP checks.
The fixture creates `teacher.a`, `teacher.a2`, `student.a` and `teacher.b` with
the latter value in the isolated qualification databases.
