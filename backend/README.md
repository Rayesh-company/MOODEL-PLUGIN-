# Rayesh processing

The processing API accepts jobs from authenticated Moodle installations. PostgreSQL retains the job and its result while the caller or worker is offline. Separate local synthetic quiz and media workers validate exact Source Revisions and produce draft candidates.

## Run the local fixture

1. Install the locked dependencies with `npm ci` in this directory. Use Node.js 22.18 or later and a dedicated local PostgreSQL database.
2. Set `RAYESH_DATABASE_URL` for both processes to that database. Set `RAYESH_INSTALLATIONS_JSON` for the API to a JSON object mapping installation names to distinct random bearer credentials of at least 24 printable ASCII characters. Keep credentials in the process environment or approved deployment secret store.
3. Set `RAYESH_ENABLE_SYNTHETIC_QUIZ_WORKER=1` for both processes. Run `npm run api` and `npm run worker` in separate processes. The API accepts quiz jobs in this mode and returns an explicit unavailable outcome for media and assistance.
4. The API defaults to `127.0.0.1:8081`. Set `RAYESH_API_HOST` and `RAYESH_API_PORT` when needed. Set `RAYESH_TLS_CERT_FILE` and `RAYESH_TLS_KEY_FILE` to a matching certificate and private key for HTTPS. Any non-loopback listener requires both files. Moodle uses the HTTPS URL and a certificate that its trust store verifies.

To enable deterministic transcription, set `RAYESH_ENABLE_SYNTHETIC_MEDIA_WORKER=1` and `RAYESH_MEDIA_FIXTURE_MANIFEST` to the same reviewed local manifest path for the API and worker. Start a separate `npm run worker -- media` process. The default worker invocation still runs quiz jobs. The API only admits exact reviewed WAV digests and the media worker uses the manifest text without calling an external provider. [Synthetic corpus generator and manifest](../docs/qualification/media/README.md)

The quiz probe runs only on synthetic data. It accepts intent fields `kind: "quiz_probe"`, a positive integer `sourceRevisionId`, a lowercase SHA-256 `fingerprint` and the UTF-8 `text`. It validates the hash of the exact text. A successful result contains the kind, revision ID and fingerprint.

A `quiz_draft` intent adds `language` (`en` or `fa`), a positive `count` up to 20, distinct `types` and an optional `objective`. The worker includes each requested native type and returns plain-text candidates with exact source quotes, explicit marks and byte coverage. Matching needs three or more adjacent term and definition lines. Ordering needs three or more adjacent numbered steps, with Persian, Arabic-Indic and ASCII digits supported. Omitted overlong lines reduce reported coverage. Invalid sources, unsupported types and insufficient evidence produce a terminal failure with a stable `quiz_draft_error` code.

An optional nonnegative integer `variant` rotates each type's eligible evidence in stable order. It defaults to zero. Retrying the same input produces the same draft. The optional teaching objective may contain up to 2,000 Unicode code points and 12,000 bytes.

## Version 1 API

| Action | Request | Successful response |
| --- | --- | --- |
| Resolve processing origin | `GET /v1/identity` | `200` with the authenticated namespace's opaque `installationId` UUID |
| Submit | `POST /v1/jobs` with `Idempotency-Key` and JSON fields `courseId`, `workload` and `intent` | `201` for a new job, `200` for a matching retry |
| Submit reviewed media | `POST /v1/jobs/media` with an exact PCM WAV body and the scoped headers below | `201` for a new job, `200` for a matching retry |
| Read | `GET /v1/jobs/{id}` | `200` with the current receipt |
| Cancel | `POST /v1/jobs/{id}/cancellation` | `200` with a cancelled receipt |
| Cancel without a job ID | `POST /v1/jobs/cancellation` with the original `Idempotency-Key` | `200` with the cancelled receipt or `{"status":"cancelled"}` if submission has not reached the API |
| Erase a processing copy | `POST /v1/jobs/erasure` with the original `Idempotency-Key` | `200` with `{"status":"erased"}` |
| Operations | `GET /v1/operations` or `GET /v1/operations?courseId=23` | `200` with installation-scoped workload counts, limits and failure correlations |
| Index one approved Publication | `POST /v1/knowledge/index` with course and exact publication identifiers, fingerprint, and timed segments | `200` with the matching identities and `status: "ready"` |
| Search currently eligible knowledge | `POST /v1/knowledge/search` with `courseId`, `allowed`, `query`, and `limit` | `200` with `status` and `hits` |
| Revoke one exact Publication | `POST /v1/knowledge/revoke` with the same course and publication identity, without segments | `200` with the matching identities and `status: "revoked"` |

Send the installation's bearer credential in the Authorization header. `courseId` is a decimal string. Each receipt contains `id`, `courseId`, `workload`, `status`, `attempt` and `result`. The mutable statuses are `queued` and `running`. Terminal statuses are `succeeded`, `failed` and `cancelled`. Errors contain one stable `error` code. A mismatched idempotency key returns `409`. Looking up jobs outside the caller's installation returns `404`. Exceeding an active-job limit returns `429`.

Cancel by submission key when the submission receipt is lost. A completed or failed job returns `409` with `job_not_cancellable`. When no job exists, the API reserves the installation-scoped key for seven days and rejects late submissions with `409` and `idempotency_cancelled`. Clients may retry the same submission for up to 24 hours. Active protections are limited to 256 per installation and 4096 total. The API returns `429` at capacity. Creating an absent-key cancellation removes expired entries.

Erasure is scoped to the authenticated installation and the original submission key. It removes the job row, input, result, execution metadata and any cancellation key. An already-erased or absent submission returns the same confirmation. A worker holding a superseded claim cannot persist its result. An installation-scoped hash of the submission key prevents late replay for seven days and returns `409` with `idempotency_erased`. Retrying an accepted erasure does not extend that window. The API returns retryable `429` with `erasure_limit_reached` when its unexpired protections reach 8,192 per installation or 65,536 per service. The API prunes the bounded metadata at startup and once per minute while running.

Resolve the installation UUID before the first submit and retain it with every outstanding receipt. The UUID is stored in the processing database and survives restart and credential rotation. Erasure requires the original UUID in `X-Rayesh-Installation-Id`. Ordinary job routes also enforce the origin when that header is present. A missing or malformed required identity returns `400` with `installation_identity_required`; a mismatch returns `409` with `installation_identity_mismatch` before the job or erasure is touched. An erasure acknowledgement is only authoritative for the originally bound namespace.

Erasure preserves the rolling quota using only a count grouped by installation, course, workload and minute of expiry. The bucket remains through the end of the job's original 24-hour admission window, rounded up to the next minute. It carries no job ID, request key, content, byte size, Attempt, status or failure details. Operations includes the count in `admitted24h`. PostgreSQL backups and any external provider copies require their own approved retention and erasure controls.

The API rejects invalid UTF-8 and bounds the JSON input body and nesting depth. Terminal transitions clear raw intent from the job record while preserving its digest and validated receipt for idempotent reconciliation. Include the database and backups in the deployment's retention policy.

### Private media contract

The WAV must use a canonical 44-byte header and mono, 16-bit little-endian PCM at 16 kHz. Keep the whole recording at or under 60 seconds and 2 MiB. The route rejects ancillary chunks and content encoding. Send `Content-Type: audio/wav`, `Authorization`, `Idempotency-Key`, the original `X-Rayesh-Installation-Id`, `X-Rayesh-Course-Id`, `X-Rayesh-Source-Revision`, `X-Rayesh-Source-Sha256`, `X-Rayesh-Language` (`fa` or `en`), and the half-open millisecond window in `X-Rayesh-Range-Start-Ms` and `X-Rayesh-Range-End-Ms`. WAV hashes and lengths must match the configured manifest before PostgreSQL persists bytes. `GET /v1/jobs/{id}` returns the typed receipt with candidate segments and explicit covered and missing ranges. A window that cuts through a manifest segment reports that part as missing so it never returns text from outside the chosen interval.

PostgreSQL stores the WAV in a private table linked to its queued or running job. Only the current media Attempt can retrieve it. The same terminal job transition deletes the WAV regardless of success, permanent failure, lease exhaustion, or cancellation. Retryable attempts keep it until work terminates. Erasure deletes job and WAV together. No public recording URL exists. The remaining transcript candidate follows the job result's erasure and backup retention rules.

### Scoped knowledge index

All knowledge endpoints require the authenticated installation's origin UUID. Index input must identify `courseId`, `publicationId`, `artifactRevisionId`, `sourceRevisionId`, and a lowercase SHA-256 `fingerprint`. It accepts at most 256 plain-text timed segments. An exact replay is idempotent and can rebuild missing segments when the index still has the same approved identity and digest. A different identity or segment body for an existing publication returns `knowledge_index_conflict`.

Exact revocation atomically removes segment text, search vectors and the active index row. The persisted tombstone carries only the scoped identity and Source Revision fingerprint. It blocks replay even when an earlier indexing receipt was lost or never reached the backend. The same exact revocation can be retried after a restart. A new approved Publication requires a distinct publication identity.

For every search, Moodle supplies the complete currently eligible set of exact identities. PostgreSQL matches that set and filters by installation and course before ranking. One missing, incomplete, or changed identity yields `index_unavailable` and no hits. An empty set yields no hits. Search allows 32 publication identities, a 512-byte query, at most 256 scored candidates, and up to 12 citations. A citation retains its original text, language, and integer half-open time anchors.

The local index uses PostgreSQL full-text search with the `simple` dictionary and deterministic sparse term-count cosine ranking. Search normalization folds Arabic/Persian Yeh and Kaf, removes marks and elongation, and separates zero-width joiners. It leaves citation text unchanged. These are local lexical scores. The fixture uses no external embeddings or semantic retrieval provider.

## Queue qualification

This local slice uses a PostgreSQL table and row locking through the `pg` driver. The same store performs admission, deduplication and job transitions atomically. Worker claims use row locks with `SKIP LOCKED`. Lease deadlines use the PostgreSQL clock. Every claim has a new Attempt token, and expiry or cancellation invalidates that claim's ability to complete. Status polling recovers the durable result after a lost response. Retry budget is three Attempts.

Media allows two active jobs per course, six per installation and twelve across all installations. Quiz and assistance budgets each allow eight active jobs per course, 24 per installation and 64 across all installations. A worker claims from one workload at a time. These are local qualification settings. Production persistence, approved providers, transfer of large sources and measured operating limits remain separate delivery work.

Each workload also defaults to 2,048 admitted jobs across the service, 256 per installation, and 64 per course over a rolling 24-hour window. Set `RAYESH_DAILY_ADMISSION_POLICY_JSON` in the API to lower these ceilings. For example, `{"service":180,"installations":{"local":{"limit":50,"courses":{"23":8}}}}` limits the service to 180, the `local` installation to 50 and course 23 to eight. Effective scopes use the smallest applicable limit, and zero prevents new admissions in the scope. A matching idempotent retry returns the original receipt without consuming capacity. Both queue and daily denials return `429`; `queue_limit_reached` and `daily_limit_reached` identify the relevant condition. Use the same policy on all API replicas.

The operations response contains aggregate queue, retry, lease and capacity measures. Submitted bytes measure canonical request volume. Counts for `attempts24h` describe attempts on jobs admitted over the preceding 24 hours. Quota rejection counts cover the current UTC hour and the previous 23 hours, and expired buckets are pruned on quota rejection. Recent worker failures carry only course ID, job UUID, Attempt number, workload and a fixed code. Moodle's **Rayesh operations** page requires a system-level report capability and shows local job and Publication states even when the processing service is unreachable. The dedicated synthetic worker never dispatches to a provider. The local direct provider route separately exercises rejection and single-route behavior with `tests/fixtures/provider_route.php` in the repository root.

Point `RAYESH_TEST_DATABASE_URL` at a disposable database named `rayesh_processing_fixture`, then run `npm test` and `npm run typecheck`. The integration tests create isolated schemas and exercise HTTP authentication, restart, concurrency, leases, cancellation, retries, quotas and exact-source reconciliation against real PostgreSQL.
## Studio with AvalAI

Run `python -m pip install -r backend/requirements-preparation.txt`, install FFmpeg on PATH, then run `./backend/start-local.ps1` from the plugin checkout. The script starts the adjacent Moodle Compose installation and a file-preparation worker. Moodle holds the provider credential in Quiz Generator settings. The worker reads it through the Moodle CLI inside the development web container. No model files are required.

For the updated PDF preparation path, install the current preparation requirements and restart the file-preparation worker before enabling the updated Moodle plugin. The worker reads both the existing source directories and the versioned PDF directories. A teacher can open an existing prepared PDF, choose **Prepare PDF with updated text extraction**, review the excerpts, and approve them. If the excerpts changed, Moodle lists the new publication as **Updated PDF extraction**. Select that publication in the Assistant activity settings to switch the learner's source. Selecting the previous publication restores its scope.

The teacher selects a course file and explicitly starts preparation. FFmpeg decodes audio, Gemini 3.8 Flash transcribes speech on AvalAI, and Moodle holds the timestamped draft for review. PDF pages with extractable text use their text layer. Pages without text go to Gemini as images. Teachers can generate quiz questions from prepared text or approve material for the course Assistant. The Assistant embeds approved passages and learner queries through AvalAI and displays eligible citations.

### Rollout plan

1. Save a current AvalAI credential and enable the quiz handoff in Rayesh Core settings.
2. Run a short Persian MP3, an MP4 with speech across a minute boundary, a digital PDF and a scanned PDF. Check timestamp accuracy, page order, and empty or unreadable inputs.
3. Generate and revise a quiz. Publish one excerpt, configure the Assistant, and confirm a student can retrieve the citation only while the release is available. Calibrate the initial cosine threshold of 0.45 against Persian course questions.
4. Before a larger deployment, provision supervised workers and durable job checkpoints, measure provider quota and cost per recorded hour, and test recovery from throttling. This development runner streams one recording per worker and retries a failed file from its beginning.


### Assistant chat model

Assistant answer generation uses AvalAI `gpt-6-luna` with low reasoning effort and a 2,048-token completion limit. It receives the current question and up to three authorized course passages. Explain mode generates an explanation, while practice mode generates a hint and practice question. Insufficient evidence yields abstention. Moodle checks activity access, assessment protection and exact evidence access before and after generation. Provider failures produce an unavailable response.

The current reply displays the generated explanation and numbered source passages. Retained history stores questions and source anchors and reconstructs source passages on replay. Generated explanations are displayed for the current request only.
