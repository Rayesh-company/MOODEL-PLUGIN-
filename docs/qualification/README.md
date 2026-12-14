# Moodle qualification and preservation baseline

This procedure supports [Qualify the Moodle environment and preservation baseline](../Rayesh_Moodle_Architecture_and_Roadmap_v1.md#p0-001--qualify-moodle-environment-and-preservation-baseline) and ADR-003, ADR-005 and ADR-012. The first lane uses Moodle **5.3.1 LTS**, commit `cfe123f26fc7071981fe949cb16cd5a08a8234f1`, core build `2026100501.00`. The plugin declares a minimum build of `2026100500` (Moodle 5.3.0). Additional lanes depend on the university deployment inventory. [Moodle releases](https://moodledev.io/general/releases) · [Moodle 5.3 server requirements](https://moodledev.io/general/releases/5.3)

## Compatibility matrix

| Environment | Moodle | PHP | Database | Purpose |
| --- | --- | --- | --- | --- |
| Isolated qualification | 5.3.1 LTS | 8.3.37 | MariaDB 11.4.13, `utf8mb4_unicode_ci` | First reproducible fixture lane with pinned images |
| Existing workstation stack | 6.0dev `2026112400.00`, `7e0fe783245b41a8c3f6b0a81f210bce7975e581` | Compose selects PHP 8.3 | Compose selects MariaDB 11.4 | Separate development environment |
| University staging | Deployment inventory pending | Pending | Pending | Approval, preservation and recovery rehearsal |

Moodle 5.3 requires 64-bit PHP 8.3 or later within its supported PHP versions, the sodium extension and `max_input_vars >= 5000`. The documented database minimums include MariaDB 11.4, MySQL 8.4 and PostgreSQL 17. This procedure exercises MariaDB. [Moodle 5.3 server requirements](https://moodledev.io/general/releases/5.3)

## Run the synthetic fixture

1. Clone the exact Moodle tag into a directory outside the plugin and the existing development tree. Check the commit and archive the pinned source. The import places Moodle on a Docker volume to keep the runtime independent of the workstation's development tree.

   ```sh
   git clone --depth 1 --branch v5.3.1 https://github.com/moodle/moodle.git /path/to/disposable-moodle
   git -C /path/to/disposable-moodle rev-parse HEAD
   git -C /path/to/disposable-moodle archive --format=tar --output=/path/to/moodle-v5.3.1.tar cfe123f26fc7071981fe949cb16cd5a08a8234f1
   ```

2. Create a Compose environment file outside version control using the absolute archive path and two disposable passwords. The admin password must meet Moodle's complexity policy. Use forward slashes in Windows paths.

   ```dotenv
   RAYESH_MOODLE_ARCHIVE='D:/path/to/moodle-v5.3.1.tar'
   RAYESH_FIXTURE_DB_PASSWORD='replace-with-a-disposable-password'
   RAYESH_FIXTURE_ADMIN_PASSWORD='replace-with-a-disposable-admin-password'
   ```

3. From the plugin repository, start the isolated project and install once. The database and Moodle data each have a separate volume. The HTTP listener binds to `127.0.0.1:8093`. Leave generation provider settings empty for this fixture.

   ```sh
   docker compose --env-file /path/to/local.env -f docs/qualification/compose.yml run --rm --no-deps import-moodle
   docker compose --env-file /path/to/local.env -f docs/qualification/compose.yml up -d --wait
   docker exec rayesh-qualification-web-1 chown www-data:www-data /var/www/moodledata
   docker exec --user www-data rayesh-qualification-web-1 sh -lc 'php admin/cli/install_database.php --agree-license --fullname="Rayesh qualification fixture" --shortname=rayesh-p0-001 --adminemail=admin@example.invalid --adminpass="$RAYESH_FIXTURE_ADMIN_PASSWORD"'
   docker exec --user www-data rayesh-qualification-web-1 php admin/cli/cron.php
   docker exec --user www-data rayesh-qualification-web-1 php public/local/aiquizgen/docs/qualification/seed.php
   docker exec --user www-data rayesh-qualification-web-1 php public/local/aiquizgen/docs/qualification/seed.php --native
   ```

   The default CLI fixture recreates the pre-cutover course-level Question Bank and publication records as an enrolled editing teacher using synthetic questions. `--native` uses a Question Bank activity context and the same quiz creation path as a comparison. Each mode pins a native question version, creates a later version, checks student visibility, submits an attempt and checks Quiz, Gradebook and teacher report access. Each mode creates its own course and prints its ID.

   The cutover check verifies that source scanning, generation, reprompting and publication go through Studio on an installation with Core. Run it from the Moodle root with `php public/local/aiquizgen/tests/fixtures/legacy_publication_cutover.php`. Use `--standalone` against a separate qualification database installed with the quiz plugin alone to verify the standalone workflow. Run `php public/local/aiquizgen/tests/fixtures/legacy_sources.php` in that standalone database to check native file permissions. Both fixtures keep provider calls disabled.

## Verify durable processing

The Compose stack mounts the quiz plugin and Rayesh Core into separate Moodle plugin locations. It also mounts the Rayesh Assistant in `public/mod/rayeshassistant`. Recreate the qualification web container if it predates the Assistant mount, then run the Moodle CLI upgrade. The scheduled job reconciliation task checks the original teacher's current access before dispatch and again before recording a result.

Run the API and detached worker using a dedicated PostgreSQL database and the synthetic quiz probe instructions. For an end-to-end Docker Desktop run, point the fixture at `https://host.docker.internal` with a disposable certificate whose DNS name and trusted CA Moodle can verify. Provide its port in the URL. Pass the configured endpoint and installation credential via the fixture environment and keep them outside the repository. [Processing API and worker setup](../../backend/README.md)

```sh
docker exec --user www-data -w /var/www/html \
  --env RAYESH_FIXTURE_PROCESSING_URL --env RAYESH_FIXTURE_PROCESSING_SECRET \
  rayesh-qualification-web-1 php public/local/rayeshcore/tests/fixtures/course_jobs.php
```

The fixture exercises a registered plain-text Source Revision and verifies the owner's saved completion status. Add `--env RAYESH_FIXTURE_TEST_DRAFT=1`, `--env RAYESH_FIXTURE_TEST_CANCELLATION=1`, or `--env RAYESH_FIXTURE_TEST_SOURCE_WITHDRAWAL=1` to exercise draft reconciliation, cancellation after a lost receipt, or cancellation after a source becomes unavailable. It uses synthetic users and course data.

## Verify approved native publication

Run the following from the Moodle root on the isolated installation with both plugins installed. Each fixture creates its own synthetic course. The recovery fixture also starts separate PHP processes to verify retries across workers.

```bash
php public/local/rayeshcore/tests/fixtures/release_authorization.php
php public/local/aiquizgen/tests/fixtures/practice_publication.php
php public/local/aiquizgen/tests/fixtures/graded_publication.php
php public/local/aiquizgen/tests/fixtures/recover_publication.php
```

Check for exact approval and separate release rights, formative feedback, native manual grading, and one durable publication for equivalent release requests. The recovery fixture submits a real attempt and checks that retries retain it. It verifies that a hidden quiz stays hidden when its approved revision, its timing or review options, or its pinned question data changes.

## Verify source withdrawal

Run `php public/local/rayeshcore/tests/fixtures/source_lifecycle.php` from the Moodle root. The fixture checks manual withdrawal, source replacement, native access restrictions, deletion, and course-scoped impact. It separates an interrupted publication from a Quiz that received its own release. In the latter case the fixture verifies that the native attempt and grade are still available to the authorized course.

## Verify native Assistant configuration

From the Moodle root run `php public/mod/rayeshassistant/tests/fixtures/activity.php`. The test adds two native activities, verifies separate settings and the approved source selection, tests actual learner views and a native Moodle configuration submission, and cleans up the synthetic courses. It uses a local ready knowledge receipt. The knowledge fixture independently verifies the PostgreSQL index.

## Verify Assistant privacy and course restore

Run `php public/mod/rayeshassistant/tests/fixtures/history_privacy.php` from the Moodle root to check the native privacy archive, single-user and bulk erasure, context isolation, and the scheduled history retention task.

Restore the course using native Moodle backup. In the destination, open **Rayesh Studio → Restored links**. The preserved transcript and caption files are hidden, and the restored Assistant holds inactive source references. An authorized teacher can register a mapped original Source Revision, review and release a transcript in the destination course, then index that release under **Course knowledge** and select it in the Assistant settings. Review and restore native availability in the destination before exposing a previously restricted activity. When a native activity or file cannot be verified, the corresponding reference stays unresolved. Conversation history remains in its original activity.

Run `php public/mod/rayeshassistant/tests/fixtures/course_restore.php` from the Moodle root. Use the same HTTPS processing environment variables as the knowledge fixture to include the fresh PostgreSQL write and scoped retrieval. The fixture includes native backups without groups or the transcript activity, withdrawn and restricted originals, and older transcript archives with an edited description, missing link or missing caption.

## Verify synthetic transcription

Generate the two approved WAV recordings and start the private processing API and detached media worker with the same reviewed manifest. In Rayesh Core site settings, enable synthetic transcription and enter the manifest SHA-256 digests. Both settings default to disabled or empty. Register a recording in Studio, open a Learning Package's processing jobs, and select **Transcribe a recording**. A completed job links to its transcript candidate, with half-open requested times and any uncovered ranges. [Corpus generation and qualification](media/README.md) · [Processing setup](../../backend/README.md)

Run `php public/local/rayeshcore/tests/fixtures/media_jobs.php` from the Moodle root with `RAYESH_FIXTURE_MEDIA_DIR` pointing to the generated corpus mounted or copied into the container. Supply the verified local HTTPS processing endpoint and installation credential via the same environment variables as the durable processing fixture.

## Verify scoped course knowledge

After releasing a transcript through Moodle, an authorized releaser can select it on Studio's **Course knowledge** page. The search implementation checks the original approved transcript, native File and its current audience, current enrollment, and the bound processing installation before returning exact citations. Transcript text removed from eligibility disappears from search immediately. The scheduled `local_rayeshcore\task\reconcile_knowledge` task retries processing cleanup or rebuilds an absent copy using the exact current release. Run `php public/local/rayeshcore/tests/fixtures/course_knowledge.php` with the synthetic corpus and HTTPS fixture variables to exercise Persian retrieval, audience changes, an outage and exact rebuild.

Set `RAYESH_FIXTURE_TEST_ASSISTANT=1`, `RAYESH_FIXTURE_ASSISTANT_HTTP=1`, `RAYESH_FIXTURE_TEST_ASSISTANT_HISTORY=1`, and `RAYESH_FIXTURE_TEST_ASSISTANT_PRIVACY=1` to extend that fixture through the native Assistant form, buffering, assessment protection, private replay and Moodle Privacy API. The Assistant uses extractive course evidence on the local route. Configure a Moodle retention maximum of 0, 7 or 30 days per activity. Zero keeps no new history.

Moodle polls quiz and transcription jobs through separate scheduled tasks. Reserve at least two Moodle scheduled task runner slots and run concurrent cron processes if you need both workloads to progress during a slow upload. A single cron runner still executes scheduled tasks in sequence. From the Moodle root, operators can also invoke either task independently:

```sh
php admin/cli/scheduled_task.php --execute='\local_rayeshcore\task\reconcile_jobs'
php admin/cli/scheduled_task.php --execute='\local_rayeshcore\task\reconcile_media_jobs'
```

The quiz task handles up to twenty due jobs per run. The media task handles up to four and honours persisted retry times. The fixture verifies that an older media job stays untouched by a quiz task, a media outage leaves the quiz work unaffected, media retries preserve the original request, and the media task alone processes a pending media cancellation.

## Verify Rayesh course restore

Run `php public/local/aiquizgen/tests/fixtures/isolated_course_restore.php` from the Moodle root. The fixture restores an archive into two synthetic courses and verifies independent native Quiz, question and attempt identities. Check that the copied Quiz retains its grade and that only mapped course references appear in Studio. An authorized destination teacher can register a matching source in the new course. Omitted resources stay inactive. The archive carries no Rayesh draft bodies, job keys or release authorizations.

## Verify the bilingual teacher journey

With the qualification stack running and Moodle's Persian language pack installed, run `node tests/browser/teacher_accessibility.cjs` from this repository. The fixture uses Playwright and defaults to Microsoft Edge. Set `RAYESH_PLAYWRIGHT_MODULE` to a local Playwright module path if needed, or `RAYESH_BROWSER_CHANNEL` to another installed Playwright channel. It signs in with temporary synthetic teachers, supplies a deterministic draft completion after the real form queues a job, and cleans up its courses and accounts. Browser checks cover English and Persian at desktop and mobile widths, keyboard and focus, sampled contrast, status and error markup, draft editing, release, and native preview. Verify spoken announcements and equation pronunciation with assistive technology during deployment qualification.

## Verify processing-copy erasure

Run the Moodle Privacy providers against synthetic cases from the Moodle root.

```sh
php public/local/aiquizgen/tests/fixtures/privacy_requests.php
```

The providers export data for the approved user and course contexts. Erasure removes standalone authoring copies and Rayesh’s personal attribution, drafts, settings and processing jobs. Shared course work and required native Quiz, Question Bank, attempt and Gradebook records retain their Moodle identities. Historical Rayesh links keep the minimum data needed to identify the native publication and prevent reuse of erased approvals. Moodle's native privacy providers and the institution's records policy govern any separate deletion of academic records.

Pass `--env RAYESH_FIXTURE_TEST_ERASURE=1` to the Moodle and PostgreSQL processing fixture. It verifies that an unavailable or mismatched backend leaves the cleanup pending, a retry clears the local request key after acknowledgement, and the original backend no longer returns the erased job. Moodle binds each new dispatch to the backend's persistent installation UUID before sending it. System operators can monitor global pending and acknowledged counts on the Rayesh operations page. That view contains no erasure keys or user identifiers. Acknowledgements expire after 30 days. Jobs with no recoverable dispatch identity require origin reconciliation. Provider and backup copy retention are part of contracted deployment qualification.

## Capture an in-place preservation baseline

Use a representative, access-controlled anonymized staging copy. Include courses with published legacy sessions, reused bank entries, multiple question versions, finished attempts, graded and manually graded questions, and any production-specific question types or grade workflows. Record exact Moodle and plugin commits, runtime versions, installed plugins and qtypes, theme, course formats, scheduled task configuration and isolated network settings.

1. Quiesce writes before both captures. Close traffic, pause cron and workers, and use the same scope, database engine and snapshot script for both captures. Take a synchronized database backup and Moodle data snapshot. Record the matching code and configuration references separately.
2. Run the command from the Moodle root for each selected course. Store the JSON in restricted evidence storage. It includes counts and SHA-256 digests of rows sorted by primary key, as well as counts for broken native and legacy references.

   ```sh
   php public/local/aiquizgen/cli/preservation_baseline.php --courseid=2 > before.json
   ```

3. Apply the additive upgrade in the staging copy, then capture `after.json` before resuming activity. Compare each count, checksum and integrity count. A change requires a row-level explanation in restricted staging evidence. Check legacy gaps against pre-upgrade results and preserve their unverified provenance.
4. Open an existing quiz by its original course-module URL. As authorized teacher and student, check access, an existing attempt, the native report and Gradebook. Record the Moodle upgrade command, exit result and acceptance evidence. The inventory covers the selected course's Quiz records, linked question versions, attempts, grades and legacy metadata. Include type-specific records, files, unused banks and course-level Gradebook aggregation in the broader staging review as appropriate.

## Rehearse restore

With a synthetic or authorized anonymized course, keep user data enabled for the backup so submitted attempts and grades can be tested after restore. Replace `COURSE_ID`, `CATEGORY_ID` and `BACKUP_FILE` with the fixture course ID, target category and generated backup path.

```sh
docker exec --user www-data rayesh-qualification-web-1 php admin/cli/backup.php --courseid=COURSE_ID --destination=/var/www/moodledata
docker exec --user www-data rayesh-qualification-web-1 php admin/cli/restore_backup.php --file=BACKUP_FILE --categoryid=CATEGORY_ID
```

Compare the restored quiz structure, question versions, attempt state, and grades by their meaning. Course restore allocates new native IDs. Run the same inventory against the original course after restoring to verify its IDs, data and hashes stayed stable. Check restored legacy metadata explicitly. An in-place recovery rehearsal uses the synchronized database/code/Moodle data restore point to preserve identities. Restore it into a separate instance and compare against `before.json` before any cutover.

Run the semantic verifier on the original and restored synthetic fixture IDs to check distinct Moodle activities, the question version pin, the finished attempt and both grade records.

```sh
php public/local/aiquizgen/docs/qualification/verify_course_restore.php --source=ORIGINAL_ID --restored=RESTORED_ID
```

For the fixture's full-site rehearsal, take a `mariadb-dump --single-transaction` of the fixture database and a tar archive rooted at `/var/www/moodledata` while writes are paused. Start the pinned Compose stack under a separate project name with its own volumes. Import the database and extract Moodle data into those volumes, using a CLI container without published service ports. Run the preservation command in the recovered instance before running cron.

Review three counts before running the Question Bank transfer task. `bank_entry_in_non_module_context` counts quiz-linked entries with an existing category in a legacy context. `bank_entry_without_category_context` counts entries whose category exists but points to a missing context, including a zero context ID. `bank_entry_without_category` counts entries with missing categories.

To reproduce the transfer-task finding, seed the legacy fixture before the first cron run on a disposable instance. Capture its baseline, run `php admin/cli/adhoc_task.php --classname='\mod_qbank\task\transfer_question_categories'`, and capture it again. Expect the legacy fixture's non-module count to fall from one to zero and its missing-category count to rise from zero to one. Its missing-context count should stay at zero. The native fixture should show zero for all three counts.

On a backed-up local copy with Moodle writes and cron paused, use the repair CLI to plan a relocation of one intact, parentless legacy category into an initialized Question Bank activity in the same course. Specify the exact course, category, destination course-module ID and site administrator. Review the plan before adding `--apply`.

```sh
php public/local/aiquizgen/cli/repair_legacy_question_banks.php \
  --courseid=COURSE_ID --categoryid=CATEGORY_ID --bankcmid=BANK_MODULE_ID --operatorid=ADMIN_ID
```

The repair is qualified for the native Rayesh question types True/False, Short Answer, Multiple Choice, Matching, Ordering, and Essay. Missing categories, missing contexts and uncertain ownership need case-specific recovery evidence. After applying, rerun the repair to verify idempotence, capture the preservation baseline, run the Test Legacy Bank Repair fixture on a fresh synthetic copy, and verify a Moodle restore before accepting the procedure.

First seed the comparison course with `seed.php --native`. Then run `seed.php --qtype=TYPE` and `test_legacy_bank_repair.php --qtype=TYPE`. The default is `truefalse`. Other fixture values are `shortanswer`, `multichoice`, `match`, `ordering`, and `essay`. Start with a fresh qualification database and run the repair fixture before the Question Bank transfer task processes the legacy course.

For multiple courses in one disposable stack, use `--defer-transfer` on each repair fixture. Take a preservation snapshot and Moodle backup with user data of every repaired course. Run the global Question Bank transfer task once all fixture courses have been repaired, then compare each source snapshot and restore each backup. Run `verify_course_restore.php --question-assets` against each post-transfer source and its restored counterpart. It compares pinned attempts, official grades, question options and assets on both versions. The asset checks cover question-text files and tags for every fixture, answers and feedback for Multiple Choice and Ordering, Matching subquestions, and Essay grader information.

See the [qualification results](evidence/2026-12-01.md) for the observed legacy course-restore failure and the site-level recovery outcome.
