# Moodle Plus gateway

The gateway opens the full pinned Open Notebook application under `/moodle-plus/courses/<id>` on the Moodle origin. A Moodle course owns one Open Notebook stack. Co-teachers use the same stack. Each stack has its own files, records, search index and worker queue. Open Notebook model settings and credentials are configured by a site administrator for each course stack.

## Run the service

Use Node.js 22, Python 3.12, and Docker Compose.

1. Upgrade `local_aiquizgen` in Moodle. In the plugin settings enter the enabled **Moodle Plus course IDs**, for example `2, 3`. The existing single course value is still valid. `0` disables the new entry.
2. Export the pinned source with `python gateway/prepare_open_notebook.py /path/to/opennotebooklm /path/to/new-build-context`. The script reads the committed revision from Git and applies the overlay in a new directory. The supplied upstream checkout can stay in use.
3. Run `docker compose --project-name moodle-plus-course-2 --env-file /private/course-2.env -f gateway/compose.course.yml up -d --build`. Run this once per enabled course with its own project name, prefix, ports, and secrets. Keep each project's volumes assigned to that course. Change the project name and ports when provisioning a new course.
4. Copy `config.example.json` to a private configuration path. Set `moodleUrl` to the canonical public Moodle address, including any Moodle subdirectory, and `moodleUpstream` to the Moodle web server's private origin. Set each entry's frontend and API origins to the ports from the corresponding Compose project. Load each `apiPasswordEnv` with that course's `OPEN_NOTEBOOK_PASSWORD`, export `MOODLE_PLUS_CONFIG` with the configuration file path, and run `node gateway/server.mjs`. It defaults to `127.0.0.1:18890`.
5. In the existing Moodle TLS virtual host, proxy only the Moodle Plus prefix to the gateway. Preserve the public Host and original URI with no replacement path in `proxy_pass`. For a subdirectory install use the complete prefix, such as `/school/moodle-plus/`. Configure Moodle to accept the original HTTPS scheme from trusted local proxies. Use the existing Moodle routes for login and course pages.

One course's private environment file contains these settings. Generate distinct values for passwords and the persistent encryption key before deployment.

```dotenv
OPEN_NOTEBOOK_BUILD_CONTEXT=/path/to/new-build-context
MOODLE_PLUS_PREFIX=/moodle-plus/courses/2
MOODLE_PLUS_ORIGIN=https://moodle.example.org
FRONTEND_PORT=18502
API_PORT=15055
OPEN_NOTEBOOK_PASSWORD=
OPEN_NOTEBOOK_ENCRYPTION_KEY=
SURREAL_PASSWORD=
```

Example Nginx location inside the virtual host. Set the request body limit to the source upload limit deployed in Open Notebook.

```nginx
location ^~ /moodle-plus/ {
    proxy_pass http://127.0.0.1:18890;
    proxy_set_header Host $http_host;
    proxy_http_version 1.1;
    proxy_read_timeout 610s;
    proxy_request_buffering off;
    proxy_buffering off;
    client_max_body_size 514m; # 512 MiB direct upload plus multipart envelope
}
```

From the Moodle course navigation, teachers open **Moodle Plus**. Site administrators can open the model settings from the Moodle Plus plugin settings, then use Open Notebook’s **Transformations** page to manage definitions. An existing `/moodle-plus/notebooks` link can be preserved by setting `legacyCourseId` to the course that owned that workspace.

The frontend overlay also applies the compatible DOMPurify 3.5.0 lockfile update for Mermaid. [GitHub advisory](https://github.com/advisories/GHSA-hrxw-jjj6-2g2j)

## Managed Moodle Transformations

Generate a private random secret of at least 32 characters. Set `MOODLE_PLUS_MOODLE_SECRET` for the Node gateway and assign the same value to `$CFG->local_aiquizgen_gateway_secret` in Moodle’s `config.php`. Keep the Moodle upstream connection private. The gateway uses this credential to prepare authorized source inputs and commit results through Moodle. The user’s Moodle session and current source permissions still apply to both operations.

Once an administrator has configured a Transformation and a model in the course’s Open Notebook instance, a teacher can open **Run Transformation** from the notebook’s Sources column and choose a definition and inputs from Moodle-linked UTF-8 text files, PDF pages, and recording clips. A run accepts up to eight files and 256 KiB of prepared text. Result previews and downloads check every contributing source revision with Moodle.

Open a Moodle-linked PDF in Sources to see its page coverage and available text. The preparation limit is 12 MiB and 100 pages per PDF. The course’s Open Notebook API runs the versioned PDFium text extractor in a disposable process with one active preparation per course stack and a 20-second deadline. Pages with images that require OCR show the remaining gap, including on pages with some usable native text. Teachers can retry, use the available pages by selecting them explicitly, or replace the source in Moodle. Prepared PDF text stays in the protected Moodle source flow. Each result records the input file revision, extractor profile, and exact PDF page numbers.

Live Persian OCR qualification remains open. This build prepares native PDF text with PDFium and reports pages that still need OCR. PDF preparation uses no model provider. [Persian OCR qualification](../.scratch/moodle-plus/issues/12-ocr-qualification.md)

Direct uploads also use PDFium's logical reading order when the simple Open Notebook PDF engine detects Persian or other Arabic-script text. The same PDFium byte, page, and text limits apply to this extraction pass. The original Open Notebook engine still handles documents outside that pass. Image-only text requires OCR.

## Recording preparation

In Open Notebook model settings, assign a Google Gemini model as **Speech-to-Text Model**. Recording preparation starts automatically after a direct file upload, a direct media URL, or **New Source → Add from Moodle**. A recording can be up to 64 MiB with up to 30 minutes of decoded audio. FFmpeg takes the first audio track, normalizes it to mono 16 kHz PCM, and prepares 60-second WAV clips. The Gemini request keeps the original spoken language and returns clip-relative segment timestamps. The preparation step validates them and maps them to the recording timeline. Silence counts as completed time. Live recognition and timing accuracy still need qualification. [Gemini qualification](../.scratch/moodle-plus/issues/13-gemini-qualification.md)

Direct recordings show the timestamped transcript in **Content**, where the regular Open Notebook source chat, search, and Transformations can use it. YouTube sources use the native Open Notebook caption flow. Open a Moodle-linked recording in Sources to see elapsed coverage, transcript segments, and missing ranges. Retry reuses completed clips for the same Moodle revision and Gemini configuration. The course stack stores these checkpoints under its private Open Notebook data volume. A teacher can select completed ranges for a Transformation or use **Queue Transformation** while the full transcript is being prepared. Queued work uses the requesting teacher’s Moodle session, checks permissions before sending each clip, and checks inputs again when saving a result. After a gateway restart, a teacher can resume preparation and submit the Transformation again using the saved clip checkpoints.

## Save a result to Moodle

Teachers with Moodle activity creation permissions can open a protected result, choose **Save to Moodle**, select a course section, and save a hidden File draft. The result bytes stay in protected output storage while the draft is pending. **Release File** requires Moodle visibility permission and current access to every contributing source. Release installs the verified text through Moodle's File API and makes the activity visible in the selected section. After release the File follows native Moodle access and visibility settings. [Moodle File API](https://moodledev.io/docs/5.3/apis/subsystems/files)

## Generate and publish a Quiz

In Open Notebook's **Transformations** page, a site administrator creates a Transformation, enables **Use as a quiz Profile**, and sets its defaults, allowed question types, and maximum count. A teacher selects **AI Quiz Generator** from a prepared source's Transformation dropdown. The single expandable panel accepts that run's question types, count, difficulty, language, learning objective, and instructions. The generator runs in the background using the selected Profile's model assignment. The gateway checks source permissions before generation and again before storing the draft.

The draft is also available under **Quiz drafts** in the notebook's Sources column. Teachers can edit, remove, or regenerate individual questions. Saving a change clears approval. Drafts record their source revisions, selected PDF pages or recording clips, Profile revision, and submitted settings. Regeneration uses the recorded Profile prompt and model assignment.

**Publish to Moodle** requires native Quiz and Question Bank permissions. Choose a course section and an existing category in a Question Bank you can use. The form supports a course or group audience, practice or graded mode, open and close dates, a time limit, attempts, and answer feedback. Publication stages an empty hidden activity, rechecks source access, and installs the reviewed question versions before applying visibility. Retry uses the same native Quiz for the approved revision and settings. After release, the native Quiz follows Moodle's access and visibility settings.

To enable individual solution review, install the companion from `plugins/quizaccess/mpsolutions` into `mod/quiz/accessrule/mpsolutions` under Moodle's public directory and run the Moodle upgrade. When a graded quiz permits solution review, learners can open their own solutions from the quiz overview after using all allowed attempts. At their effective closing time, Moodle provides native review.

If a learner has already viewed solutions, open **Confirm extra attempts after solution review** from the quiz. Review the warning and confirm one additional attempt, or confirm an allowance you already set in Moodle's overrides. A quiz whose deadline passed also requires a new deadline when granting an attempt from this page.

## Verify the boundary

The [local deployment qualification](../docs/moodle-plus-local-qualification.md) records the upgrade, course isolation, streaming, and admission checks and how to repeat them on a disposable fixture.

```sh
node --test tests/moodle_plus_gateway.test.mjs
node tests/moodle_plus_access.mjs http://127.0.0.1:18880 2 3 both
```

The gateway's allowlist records the pinned Open Notebook API. It validates Moodle authority before proxying a listed operation, streams request and response bodies, and keeps Moodle session cookies out of Open Notebook. Each request is authorized again, including downloads and requests for job status. Long API requests repeat the Moodle check every five seconds while the request is open. The Moodle File integration will also need to recheck the contributing Moodle resources and the actor's current authorization when an asynchronous operation runs.

### PDF and Assistant qualification

Use the [PDF and Assistant regression plan](../docs/moodle-plus-assistant-pdf-regression.md) with the exported course application. Enable the teacher workspace stream with `MOODLE_PLUS_PDF_STREAM=1` on the gateway and `NEXT_PUBLIC_MOODLE_PLUS_PDF_STREAM=1` when building the workspace. Enable both on the same release. The teacher workspace and the private student transport can prepare authorized attachments up to 100 MiB and 500 pages within Moodle's configured limits. Confirm that the API request limit admits the same byte count. The legacy inline PDF route accepts up to 12 MiB.

The course API data directory holds bounded SQLite caches for passage vectors and completed PDF ranges. Mount it as protected course data. Cache expiry runs during subsequent cache access. The private routes verify source identity and Moodle rechecks access before serving the manifest. The region reader and image-based retrieval require separate quality qualification.

`MOODLE_PLUS_DB_QUERY_URL` is an optional repository transport override. The localhost pilot uses the database's loopback HTTP endpoint for individual queries during concurrent ingestion. The job worker continues using its configured SurrealDB queue endpoint. Use HTTPS for an HTTP database URL across hosts. Keep these endpoints private.
