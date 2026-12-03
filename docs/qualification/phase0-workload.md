# Phase 0 synthetic workload and outage drill

Run on the isolated Moodle 5.3.1 qualification installation with an empty PostgreSQL schema, a fresh synthetic installation credential, and one local quiz worker. Use port `18445` and a certificate Moodle trusts for `host.docker.internal`. Start the API with the worker stopped. Keep the fixture credential and connection string outside the repository. [Processing API and worker setup](../../backend/README.md)

Set `RAYESH_FIXTURE_PILOT_RUN` to a new 32-character lowercase hexadecimal identifier. Set `RAYESH_FIXTURE_PROCESSING_URL` to `https://host.docker.internal:18445` and provide `RAYESH_FIXTURE_PROCESSING_SECRET` through the fixture environment. Invoke the CLI and observe its checkpoints while it runs.

```sh
docker exec --user www-data -w /var/www/html \
  --env RAYESH_FIXTURE_PILOT_RUN --env RAYESH_FIXTURE_PROCESSING_URL --env RAYESH_FIXTURE_PROCESSING_SECRET \
  rayesh-qualification-web-1 php public/local/rayeshcore/tests/fixtures/pilot_workload.php
```

| Checkpoint printed by Moodle | Host action |
| --- | --- |
| `queue-filled` | Stop only the dedicated API process and confirm its listener has stopped. Create `api-stopped` in the fixture’s checkpoint directory. |
| `outage-observed` | Restart the API on the same address with its original schema and installation configuration. After it listens, create `api-restarted`. |
| `restart-verified` | Start the detached quiz worker and create `worker-start`. |

The checkpoint directory is `/tmp/rayesh-pilot-` followed by the run identifier inside the Moodle container. Create each named file as `www-data`, for example `docker exec --user www-data rayesh-qualification-web-1 touch /tmp/rayesh-pilot-RUN_ID/api-stopped`. Each stage waits at most 60 seconds. After the run, stop the dedicated processes and remove the disposable PostgreSQL schema. The Moodle fixture removes its courses, users, and checkpoint files.

The drill admits 24 draft jobs across three Moodle courses, rejects a ninth active job in one course, and holds the queue through an actual API stop and restart. It verifies the original scoped receipt after an exact replay and drains to 24 persisted Moodle drafts. Pass requires the same installation and job identities, no added work on replay, 24 worker attempts, and zero remaining queued or running work, failures, retries or expired leases. Moodle’s normal reconciliation code runs in the fixture with polling accelerated to 100 ms and a 30-second drain budget. This is measured local fixture behavior. Deployment capacity depends on provider traffic, production scheduling, infrastructure and accountable operational approval. [Measured synthetic results](evidence/2026-12-02-phase0-workload.json)
