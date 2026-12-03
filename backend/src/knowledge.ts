import { createHash } from 'node:crypto';
import type { Pool, PoolClient } from 'pg';
import { isFingerprint, isLanguage, isRange, isRecord } from './media.ts';
import type { Language, Range } from './media.ts';

type Identity = { publicationId: number; artifactRevisionId: number; sourceRevisionId: number; fingerprint: string };
type Segment = Range & { text: string; language: Language };
type Hit = Identity & Segment;
type Publication = Identity & { courseId: string };
type IndexInput = Publication & { segments: Segment[] };
type SearchInput = { courseId: string; allowed: Identity[]; query: string; limit: number };

const maxAllowed = 32;
const maxSegments = 256;
const maxCandidates = 256;
const maxResultCount = 12;

function safeId(value: unknown): value is number {
    return typeof value === 'number' && Number.isSafeInteger(value) && value > 0;
}

function courseId(value: unknown): value is string {
    return typeof value === 'string' && /^[1-9]\d{0,18}$/.test(value);
}

function plainText(value: unknown, limit: number): value is string {
    return typeof value === 'string' && Boolean(value.trim()) && !/[\u0000\uD800-\uDFFF]/u.test(value) &&
        Buffer.byteLength(value, 'utf8') <= limit;
}

function identity(value: unknown): Identity | undefined {
    if (!isRecord(value)) {
        return;
    }
    const { publicationId, artifactRevisionId, sourceRevisionId, fingerprint } = value;
    if (safeId(publicationId) && safeId(artifactRevisionId) && safeId(sourceRevisionId) && isFingerprint(fingerprint)) {
        return { publicationId, artifactRevisionId, sourceRevisionId, fingerprint };
    }
}

export function publicationInput(value: unknown): Publication | undefined {
    const reference = identity(value);
    if (reference && isRecord(value) && courseId(value.courseId)) {
        return { courseId: value.courseId, ...reference };
    }
}

export function indexInput(value: unknown): IndexInput | undefined {
    const publication = publicationInput(value);
    if (!publication || !isRecord(value) || !Array.isArray(value.segments) ||
        !value.segments.length || value.segments.length > maxSegments) {
        return;
    }
    const segments: Segment[] = [];
    let previousEnd = 0;
    let textBytes = 0;
    for (const segment of value.segments as unknown[]) {
        if (!isRecord(segment)) {
            return;
        }
        const { language, text, startMs, endMs } = segment;
        const timing = { startMs, endMs };
        if (!isLanguage(language) || !plainText(text, 4000) || !isRange(timing) || timing.startMs < previousEnd) {
            return;
        }
        textBytes += Buffer.byteLength(text, 'utf8');
        if (textBytes > 48_000) {
            return;
        }
        segments.push({ ...timing, text, language });
        previousEnd = timing.endMs;
    }
    return { ...publication, segments };
}

export function searchInput(value: unknown): SearchInput | undefined {
    if (!isRecord(value) || !courseId(value.courseId) || !Array.isArray(value.allowed) || value.allowed.length > maxAllowed ||
        !plainText(value.query, 512) || typeof value.limit !== 'number' || !Number.isInteger(value.limit) ||
        value.limit < 1 || value.limit > maxResultCount) {
        return;
    }
    const allowed: Identity[] = [];
    const publications = new Set<number>();
    for (const item of value.allowed as unknown[]) {
        const reference = identity(item);
        if (!reference || publications.has(reference.publicationId)) {
            return;
        }
        publications.add(reference.publicationId);
        allowed.push(reference);
    }
    return { courseId: value.courseId, allowed, query: value.query, limit: value.limit };
}

/** Prepare a searchable token stream without changing the text displayed in the citation. */
export function normalizeKnowledgeText(text: string): string {
    return text.normalize('NFKC').toLowerCase().replace(/[يى]/g, 'ی').replace(/ك/g, 'ک')
        .replace(/[\p{Mark}ـ]/gu, '').replace(/[\u200c\u200d]/g, ' ').replace(/\p{Cf}/gu, '')
        .replace(/[^\p{Letter}\p{Number}]+/gu, ' ').trim();
}

function sparseVector(tokens: string[]): { terms: Map<string, number>; norm: number } {
    const terms = new Map<string, number>();
    for (const token of tokens) {
        terms.set(token, (terms.get(token) ?? 0) + 1);
    }
    const norm = Math.hypot(...terms.values());
    return { terms, norm };
}

/** Use the same transaction lock for both directions of the Publication lifecycle. */
async function lockPublication(client: PoolClient, scope: readonly [string, string, number]): Promise<void> {
    await client.query('SELECT pg_advisory_xact_lock(hashtextextended($1, 0))', [JSON.stringify(['knowledge-publication', ...scope])]);
}

/** Store one exact release atomically. Replay is only allowed with identical source identity and segments. */
export async function writeKnowledge(client: PoolClient, installation: string, input: IndexInput): Promise<boolean> {
    const { courseId, publicationId, artifactRevisionId, sourceRevisionId, fingerprint, segments } = input;
    const scope = [installation, courseId, publicationId] as const;
    await lockPublication(client, scope);
    const revoked = await client.query(`SELECT 1 FROM knowledge_tombstones
        WHERE installation = $1 AND course_id = $2 AND publication_id = $3`, [...scope]);
    if (revoked.rowCount) {
        return false;
    }
    const digest = createHash('sha256').update(JSON.stringify(segments)).digest('hex');
    const result = await client.query(`INSERT INTO knowledge_publications (
          installation, course_id, publication_id, artifact_revision_id, source_revision_id, fingerprint, segment_digest, segment_count
        ) VALUES ($1, $2, $3, $4, $5, $6, $7, $8)
        ON CONFLICT (installation, course_id, publication_id) DO NOTHING`,
        [installation, courseId, publicationId, artifactRevisionId, sourceRevisionId, fingerprint, digest, segments.length]);
    if (!result.rowCount) {
        const existing = await client.query<{ complete: boolean }>(`SELECT p.segment_count = (SELECT count(*) FROM knowledge_segments s
            WHERE s.installation = p.installation AND s.course_id = p.course_id AND s.publication_id = p.publication_id) AS complete
          FROM knowledge_publications p
          WHERE p.installation = $1 AND p.course_id = $2 AND p.publication_id = $3 AND p.artifact_revision_id = $4
            AND p.source_revision_id = $5 AND p.fingerprint = $6 AND p.segment_digest = $7`,
        [installation, courseId, publicationId, artifactRevisionId, sourceRevisionId, fingerprint, digest]);
        if (!existing.rows[0] || existing.rows[0].complete) {
            return Boolean(existing.rows[0]);
        }
        await client.query(`DELETE FROM knowledge_segments
            WHERE installation = $1 AND course_id = $2 AND publication_id = $3`, [...scope]);
    }
    await client.query(`INSERT INTO knowledge_segments
        (installation, course_id, publication_id, start_ms, end_ms, text, language, normalized_text)
      SELECT $1, $2, $3, segment."startMs", segment."endMs", segment.text, segment.language, segment.normalized
      FROM jsonb_to_recordset($4::jsonb) AS segment("startMs" int, "endMs" int, text text, language text, normalized text)`,
    [installation, courseId, publicationId, JSON.stringify(segments.map((segment) => ({
        ...segment, normalized: normalizeKnowledgeText(segment.text),
    })))]);
    return true;
}

/** Record an immutable withdrawal before a delayed writer can restore the scope. */
export async function revokeKnowledge(client: PoolClient, installation: string, input: Publication): Promise<boolean> {
    const { courseId, publicationId, artifactRevisionId, sourceRevisionId, fingerprint } = input;
    const scope = [installation, courseId, publicationId] as const;
    const exact = [...scope, artifactRevisionId, sourceRevisionId, fingerprint];
    await lockPublication(client, scope);
    const conflict = await client.query(`SELECT 1 FROM (
        SELECT artifact_revision_id, source_revision_id, fingerprint FROM knowledge_publications
          WHERE installation = $1 AND course_id = $2 AND publication_id = $3
        UNION ALL
        SELECT artifact_revision_id, source_revision_id, fingerprint FROM knowledge_tombstones
          WHERE installation = $1 AND course_id = $2 AND publication_id = $3
      ) existing WHERE artifact_revision_id <> $4 OR source_revision_id <> $5 OR fingerprint <> $6`, exact);
    if (conflict.rowCount) {
        return false;
    }
    await client.query(`INSERT INTO knowledge_tombstones
        (installation, course_id, publication_id, artifact_revision_id, source_revision_id, fingerprint)
        VALUES ($1, $2, $3, $4, $5, $6) ON CONFLICT (installation, course_id, publication_id) DO NOTHING`, exact);
    await client.query(`DELETE FROM knowledge_publications
        WHERE installation = $1 AND course_id = $2 AND publication_id = $3`, [...scope]);
    return true;
}

type Candidate = Hit & { normalized: string; lexicalRank: number };

/** Scope and compare all expected revisions before ranking a single bounded snapshot of eligible segments. */
export async function readKnowledge(pool: Pool, installation: string, input: SearchInput): Promise<{
    status: 'ready' | 'index_unavailable'; hits: Hit[];
}> {
    if (!input.allowed.length) {
        return { status: 'ready', hits: [] };
    }
    const queryTerms = normalizeKnowledgeText(input.query).split(' ').filter(Boolean).slice(0, 16);
    const expression = [...new Set(queryTerms)].join(' | ');
    const result = await pool.query<{ ready: boolean; candidates: Candidate[] }>(`
      WITH eligible AS MATERIALIZED (
        SELECT p.* FROM jsonb_to_recordset($3::jsonb) AS requested(
          "publicationId" bigint, "artifactRevisionId" bigint, "sourceRevisionId" bigint, fingerprint char(64))
        JOIN knowledge_publications p ON p.publication_id = requested."publicationId"
          AND p.artifact_revision_id = requested."artifactRevisionId" AND p.source_revision_id = requested."sourceRevisionId"
          AND p.fingerprint = requested.fingerprint
        WHERE p.installation = $1 AND p.course_id = $2 AND p.segment_count = (
          SELECT count(*) FROM knowledge_segments s WHERE s.installation = p.installation AND s.course_id = p.course_id
            AND s.publication_id = p.publication_id)
      ), readiness AS (
        SELECT count(*) = $4 AS ready FROM eligible
      ), query AS (
        SELECT CASE WHEN $5 = '' THEN NULL ELSE to_tsquery('simple'::regconfig, $5) END AS tokens
      ), ranked AS (
        SELECT p.publication_id AS "publicationId", p.artifact_revision_id AS "artifactRevisionId",
          p.source_revision_id AS "sourceRevisionId", p.fingerprint, s.start_ms AS "startMs", s.end_ms AS "endMs",
          s.language, s.text, s.normalized_text AS normalized, ts_rank_cd(s.search_vector, q.tokens, 32) AS "lexicalRank"
        FROM readiness r CROSS JOIN query q CROSS JOIN eligible p
        JOIN knowledge_segments s USING (installation, course_id, publication_id)
        WHERE r.ready AND s.search_vector @@ q.tokens
        ORDER BY "lexicalRank" DESC, p.publication_id, s.start_ms
        LIMIT $6
      ) SELECT readiness.ready, COALESCE((SELECT jsonb_agg(item) FROM ranked item), '[]'::jsonb) AS candidates FROM readiness`,
    [installation, input.courseId, JSON.stringify(input.allowed), input.allowed.length, expression, maxCandidates]);
    const { ready, candidates } = result.rows[0];
    if (!ready) {
        return { status: 'index_unavailable', hits: [] };
    }
    const queryVector = sparseVector(queryTerms);
    const ranked = candidates.map(({ normalized, lexicalRank, ...hit }) => {
        const document = sparseVector(normalized.split(' ').filter(Boolean));
        let overlap = 0;
        for (const [token, count] of queryVector.terms) {
            overlap += count * (document.terms.get(token) ?? 0);
        }
        const score = overlap / (queryVector.norm * document.norm) * 0.8 + lexicalRank * 0.2;
        return { score, hit };
    });
    ranked.sort((a, b) => b.score - a.score || a.hit.publicationId - b.hit.publicationId || a.hit.startMs - b.hit.startMs);
    return { status: 'ready', hits: ranked.slice(0, input.limit).map(({ hit }) => hit) };
}
