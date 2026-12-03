# Integrated Phase 1 pilot fixture

Run the isolated Moodle 5.3.1 qualification stack with the verified TLS processing API on port `18446`, a detached quiz worker, and a detached media worker using the checked-in synthetic manifest. Copy the generated corpus directory into the Moodle container. Set `RAYESH_FIXTURE_PROCESSING_URL` to `https://host.docker.internal:18446` and provide `RAYESH_FIXTURE_PROCESSING_SECRET` from the local fixture credential store. [Processing API and workers](../../backend/README.md) · [Synthetic recording setup](media/README.md)

```sh
docker exec -u www-data -w /var/www/html \
  -e RAYESH_FIXTURE_PROCESSING_URL -e RAYESH_FIXTURE_PROCESSING_SECRET \
  -e RAYESH_FIXTURE_MEDIA_DIR=/tmp/rayesh-media-corpus-ticket23 \
  rayesh-qualification-web-1 php public/local/rayeshcore/tests/fixtures/phase_one_pilot.php
```

The fixture registers one reviewed Persian–English WAV and sends it through the detached media worker over verified HTTPS. A teacher corrects the saved candidate, a separate reviewer approves and publishes the native transcript, and the fixture checks the text and WebVTT. The native transcript text serves as the Source Revision for a detached quiz draft. That draft follows the shared Approval and Release Authorization path. An enrolled learner completes the group-scoped native Quiz and receives `10/10` in Gradebook. The Assistant withholds citations before and during the only graded attempt, then cites the corrected transcript text with exact release identities and anchors `[5138, 8027)` milliseconds. An enrolled learner outside the group cannot use either scoped activity. A simulated unavailable processing address yields no citations. Restoring the address recovers the same answer.

Three consecutive runs passed on 2 December 2026. Each exercised the 390,572-byte recording, three covered segments, and one deliberate gap. Both workers ran against the same isolated PostgreSQL installation. Moodle reconciled fixture jobs at 100-millisecond intervals with a 30-second per-job deadline.

| Run | Media job | Quiz job | Authorized citation | Integrated path |
| --- | ---: | ---: | ---: | ---: |
| 1 | 275 ms | 374 ms | 60 ms | 1,302 ms |
| 2 | 290 ms | 365 ms | 60 ms | 1,322 ms |
| 3 | 404 ms | 369 ms | 54 ms | 1,428 ms |

The fixture reports no credentials, user identifiers or content in its measurement output. It erases the job receipts, tombstones the processing index and removes the isolated Moodle course and users after measurement. The timing covers one deterministic local workflow. Production latency, provider failure rates, and faculty operating limits require separate measurement. Database, queue and worker fault drills run in the processing test suite. [Pilot fixture](../../plugins/local/rayeshcore/tests/fixtures/phase_one_pilot.php) · [Acceptance criteria](media/phase-one-criteria.md)

## Local release scope

The local project maintainer owns fixture operations and pause decisions. Stop synthetic processing if a publication widens an audience, a citation crosses scope, an attempt or official grade changes during recovery, a stale worker can write, or the processing installation identity cannot be verified. Resume local testing after the relevant authorization, recovery or privacy fixture passes again.

The results support the synthetic pre-contract pilot. University staging, representative speech and teaching evaluation, human accessibility observation, provider terms, and named support and release owners remain part of the deployment qualification. [Contracted deployment follow-up](../../.scratch/rayesh-follow-up/issues/02-qualify-university-deployment.md)

## Mixed workload drill

The processing suite opened a separate loopback HTTP listener and disposable PostgreSQL schema. Authenticated requests filled one course’s two media slots with reviewed synthetic WAVs while the media worker was stopped. A third media submission returned `429 queue_limit_reached` while two authenticated quiz drafts and authorized mixed-script searches ran concurrently. The detached quiz worker completed both drafts on their first attempt in 288 ms. Five authorized searches returned only the exact requested transcript segment, with a maximum observed round trip of 27 ms. Searches for a term exclusive to an excluded publication and searches in an unauthorized course or installation returned no hits.

Both media jobs were still queued with two private WAV copies when quiz work completed. The media worker then processed both jobs and removed both copies. These measurements came from the full local processing test run on 2 December 2026. [Processing test](../../backend/test/processing.test.ts)
