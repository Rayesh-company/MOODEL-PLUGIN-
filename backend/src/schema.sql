CREATE TABLE IF NOT EXISTS processing_jobs (
    id uuid PRIMARY KEY,
    installation text NOT NULL,
    course_id text NOT NULL,
    workload text NOT NULL CHECK (workload IN ('quiz', 'media', 'assistance')),
    idempotency_key text NOT NULL,
    intent_digest text NOT NULL,
    intent jsonb NOT NULL,
    status text NOT NULL CHECK (status IN ('queued', 'running', 'succeeded', 'failed', 'cancelled')),
    attempt integer NOT NULL DEFAULT 0,
    max_attempts integer NOT NULL CHECK (max_attempts > 0),
    available_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    lease_until timestamptz,
    attempt_token uuid,
    result jsonb,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    CHECK ((status = 'running') = (lease_until IS NOT NULL AND attempt_token IS NOT NULL)),
    UNIQUE (installation, idempotency_key)
);

CREATE INDEX IF NOT EXISTS processing_claim ON processing_jobs (workload, available_at, created_at)
    WHERE status IN ('queued', 'running');

CREATE TABLE IF NOT EXISTS processing_job_media (
    id uuid PRIMARY KEY REFERENCES processing_jobs(id) ON DELETE CASCADE,
    wav bytea NOT NULL CHECK (octet_length(wav) BETWEEN 46 AND 2097152)
);

CREATE OR REPLACE FUNCTION rayesh_clear_terminal_media() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    DELETE FROM processing_job_media WHERE id = NEW.id;
    RETURN NULL;
END;
$$;

CREATE OR REPLACE TRIGGER processing_clear_terminal_media
    AFTER UPDATE OF status ON processing_jobs FOR EACH ROW
    WHEN (NEW.workload = 'media' AND NEW.status IN ('succeeded', 'failed', 'cancelled'))
    EXECUTE FUNCTION rayesh_clear_terminal_media();

ALTER TABLE processing_jobs ADD COLUMN IF NOT EXISTS input_bytes integer;
ALTER TABLE processing_jobs ADD COLUMN IF NOT EXISTS state_changed_at timestamptz;
ALTER TABLE processing_jobs ADD COLUMN IF NOT EXISTS failure_code text;

CREATE INDEX IF NOT EXISTS processing_admissions ON processing_jobs (workload, created_at);
CREATE INDEX IF NOT EXISTS processing_operations ON processing_jobs (installation, state_changed_at);

CREATE TABLE IF NOT EXISTS processing_quota_hours (
    installation text NOT NULL,
    course_id text NOT NULL,
    workload text NOT NULL CHECK (workload IN ('quiz', 'media', 'assistance')),
    hour timestamptz NOT NULL,
    rejected bigint NOT NULL CHECK (rejected > 0),
    PRIMARY KEY (installation, course_id, workload, hour)
);

CREATE INDEX IF NOT EXISTS processing_quota_hours_age ON processing_quota_hours (hour);

CREATE TABLE IF NOT EXISTS processing_cancellations (
    installation text NOT NULL,
    idempotency_key text NOT NULL,
    expires_at timestamptz NOT NULL,
    PRIMARY KEY (installation, idempotency_key)
);

CREATE INDEX IF NOT EXISTS processing_cancellations_expiry ON processing_cancellations (expires_at);

CREATE TABLE IF NOT EXISTS processing_erasures (
    installation text NOT NULL,
    key_digest text NOT NULL,
    expires_at timestamptz NOT NULL,
    PRIMARY KEY (installation, key_digest)
);

CREATE INDEX IF NOT EXISTS processing_erasures_expiry ON processing_erasures (expires_at);

CREATE TABLE IF NOT EXISTS processing_erased_admissions (
    installation text NOT NULL,
    course_id text NOT NULL,
    workload text NOT NULL CHECK (workload IN ('quiz', 'media', 'assistance')),
    expires_at timestamptz NOT NULL,
    admitted integer NOT NULL CHECK (admitted > 0),
    PRIMARY KEY (workload, expires_at, installation, course_id)
);

CREATE INDEX IF NOT EXISTS processing_erased_admissions_expiry ON processing_erased_admissions (expires_at);

CREATE TABLE IF NOT EXISTS processing_installation_identities (
    installation text PRIMARY KEY,
    identity uuid NOT NULL UNIQUE
);

CREATE TABLE IF NOT EXISTS knowledge_publications (
    installation text NOT NULL,
    course_id text NOT NULL,
    publication_id bigint NOT NULL,
    artifact_revision_id bigint NOT NULL,
    source_revision_id bigint NOT NULL,
    fingerprint char(64) NOT NULL,
    segment_digest char(64) NOT NULL,
    segment_count integer NOT NULL CHECK (segment_count BETWEEN 1 AND 256),
    PRIMARY KEY (installation, course_id, publication_id)
);

CREATE TABLE IF NOT EXISTS knowledge_segments (
    installation text NOT NULL,
    course_id text NOT NULL,
    publication_id bigint NOT NULL,
    start_ms integer NOT NULL CHECK (start_ms >= 0),
    end_ms integer NOT NULL CHECK (end_ms > start_ms AND end_ms <= 60000),
    text text NOT NULL,
    language text NOT NULL CHECK (language IN ('fa', 'en')),
    normalized_text text NOT NULL,
    search_vector tsvector GENERATED ALWAYS AS (to_tsvector('simple'::regconfig, normalized_text)) STORED,
    PRIMARY KEY (installation, course_id, publication_id, start_ms),
    FOREIGN KEY (installation, course_id, publication_id) REFERENCES knowledge_publications ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS knowledge_segments_search ON knowledge_segments USING GIN (search_vector);

CREATE TABLE IF NOT EXISTS knowledge_tombstones (
    installation text NOT NULL,
    course_id text NOT NULL,
    publication_id bigint NOT NULL,
    artifact_revision_id bigint NOT NULL,
    source_revision_id bigint NOT NULL,
    fingerprint char(64) NOT NULL,
    PRIMARY KEY (installation, course_id, publication_id)
);

UPDATE processing_jobs SET intent = '{}'::jsonb
    WHERE status IN ('succeeded', 'failed', 'cancelled') AND intent <> '{}'::jsonb;
