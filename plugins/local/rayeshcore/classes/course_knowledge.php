<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use context_course;
use core\lock\lock_config;
use moodle_exception;
use stdClass;

/** Qualifies a published transcript for deterministic scoped retrieval. */
final class course_knowledge {
    public const TABLE = 'local_rayeshcore_knowledge';
    public const MAX_PUBLICATIONS = 32;
    private const LOCAL_ORIGIN = 'moodle-local';
    private const ASSISTANT_SEGMENTS = 128;
    private const ASSISTANT_BYTES = 32768;

    /** List eligible course publications for an authorized course releaser. */
    public static function publications(int $courseid): array {
        require_capability('local/rayeshcore:release', studio_access::require_course($courseid));
        return self::eligible_publications($courseid);
    }

    /**
     * List titles available to an authorized Moodle activity configuration form.
     * The calling form must check Assistant configuration capability before using this internal list.
     *
     * @internal
     * @param int $courseid native course ID
     * @param int[]|null $publicationids optional subset to validate when saving a configuration
     * @return array publication IDs to native titles
     */
    public static function configuration_options(int $courseid, ?array $publicationids = null): array {
        if (!self::actor_has_access($courseid)) {
            return [];
        }
        $options = [];
        foreach (self::eligible_publications($courseid, readyonly: true, publicationids: $publicationids) as $row) {
            $options[(int) $row->id] = $row->name;
        }
        return $options;
    }

    /**
     * Reauthorize buffered citations without sending a second processing request.
     * Call at the final render boundary and when replaying private history.
     *
     * @param int $courseid current Moodle course
     * @param array $anchors exact citations previously returned by search
     * @param int[] $publicationids current assistant scope
     * @return array surviving citations in presentation order
     */
    public static function reauthorize(int $courseid, array $anchors, array $publicationids): array {
        return self::authorize_groups($courseid, [$anchors], $publicationids, true)[0] ?? [];
    }

    /**
     * Read the complete approved transcript for one learner and its bound processing installation.
     *
     * @param int $courseid current Moodle course
     * @param int $publicationid selected approved transcript
     * @return array status, and the complete ordered manifest when ready
     */
    public static function assistant_evidence(int $courseid, int $publicationid): array {
        global $DB, $USER;

        reload_all_capabilities();
        \cache::make('core', 'user_group_groupings')->delete($USER->id);
        \course_modinfo::clear_instance_cache($courseid);
        $unavailable = ['status' => 'unavailable', 'anchors' => []];
        if (!self::actor_has_access($courseid)) {
            return $unavailable;
        }
        $row = $DB->get_record(self::TABLE, ['courseid' => $courseid, 'publicationid' => $publicationid, 'state' => 'ready']);
        $snapshot = $row ? self::eligible_snapshot($courseid, $publicationid) : null;
        if (!$snapshot || self::identity($snapshot) !== self::identity($row) || !$snapshot['segments']
                || !is_string($row->processingorigin) || $row->processingorigin === '') {
            return $unavailable;
        }
        if (count($snapshot['segments']) > self::ASSISTANT_SEGMENTS
                || array_sum(array_map(static fn(array $segment): int => strlen($segment['text']), $snapshot['segments']))
                    > self::ASSISTANT_BYTES) {
            return ['status' => 'oversized', 'anchors' => []];
        }
        $origin = $row->processingorigin;
        if (in_array($origin, [self::LOCAL_ORIGIN, 'avalai-embedding-001'], true)) {
            try {
                $origin = processing_client::installation_id();
            } catch (moodle_exception) {
                return $unavailable;
            }
        }
        $identity = self::identity($snapshot);
        $anchors = array_map(static fn(array $segment): array =>
            $identity + self::public_segment($segment) + ['cmid' => $snapshot['cmid']], $snapshot['segments']);
        return ['status' => 'ready', 'publicationid' => $publicationid, 'origin' => $origin, 'anchors' => $anchors];
    }

    /** Recheck every input segment and the bound installation without truncating to the display citation limit. */
    public static function reauthorize_assistant_evidence(int $courseid, array $manifest, array $publicationids): bool {
        $id = $manifest['publicationid'] ?? null;
        return ($manifest['status'] ?? null) === 'ready' && is_int($id) && in_array($id, $publicationids, true)
            && self::assistant_evidence($courseid, $id) === $manifest;
    }

    /**
     * Resolve stored citation identities for a page of private conversation turns.
     * Each turn retains its own response and missing citations are omitted.
     *
     * @param int $courseid current Moodle course
     * @param array $turns citation lists keyed by local turn ID
     * @param int[] $publicationids current assistant scope
     * @return array verified citation lists keyed by local turn ID
     */
    public static function reauthorize_history(int $courseid, array $turns, array $publicationids): array {
        return self::authorize_groups($courseid, $turns, $publicationids, false);
    }

    /**
     * Resolve an exact current citation and its optional, separately published TXT transcript.
     * The caller still enforces the Assistant activity and assessment policy before content is returned.
     *
     * @param int $courseid Current Moodle course.
     * @param array $anchor Exact citation identity without its text.
     * @param int[] $publicationids Current Assistant publication selection.
     * @param bool $includetranscript Include the approved segments for a published TXT.
     * @return array{citation: array, publishedtranscript: bool, segments: array}|null
     */
    public static function resolve_citation(int $courseid, array $anchor, array $publicationids, bool $includetranscript): ?array {
        if (!self::refresh_actor_access($courseid)) {
            return null;
        }
        $snapshots = [];
        $citation = self::resolve_group($courseid, [$anchor], $publicationids, false, $snapshots)[0] ?? null;
        if (!$citation) {
            return null;
        }
        $snapshot = $snapshots[$citation['publicationId']];
        $publishedtranscript = $snapshot['publishedtranscript'] ?? false;
        return [
            'citation' => $citation,
            'publishedtranscript' => $publishedtranscript,
            'segments' => $includetranscript && $publishedtranscript
                ? array_map(self::public_segment(...), $snapshot['segments']) : [],
        ];
    }

    private static function authorize_groups(int $courseid, array $groups, array $publicationids, bool $verifytext): array {
        if (!self::refresh_actor_access($courseid)) {
            return [];
        }
        $validated = [];
        $snapshots = [];
        foreach ($groups as $key => $anchors) {
            $validated[$key] = self::resolve_group($courseid, $anchors, $publicationids, $verifytext, $snapshots);
        }
        return $validated;
    }

    /** Refresh the actor's current Moodle authorization before resolving Publication snapshots. */
    private static function refresh_actor_access(int $courseid): bool {
        reload_all_capabilities();
        \course_modinfo::clear_instance_cache($courseid);
        return self::actor_has_access($courseid);
    }

    /** Resolve citations using native snapshots shared only within this authorization pass. */
    private static function resolve_group(
        int $courseid,
        array $anchors,
        array $publicationids,
        bool $verifytext,
        array &$snapshots,
    ): array {
        global $DB;
        $validated = [];
        foreach (array_slice($anchors, 0, 12) as $anchor) {
            $id = $anchor['publicationId'] ?? null;
            if (!is_int($id) || !in_array($id, $publicationids, true)) {
                continue;
            }
            if (!array_key_exists($id, $snapshots)) {
                $snapshots[$id] = $DB->record_exists(self::TABLE, [
                    'courseid' => $courseid, 'publicationid' => $id, 'state' => 'ready',
                ]) ? self::eligible_snapshot($courseid, $id) : null;
            }
            $snapshot = $snapshots[$id];
            if (!$snapshot || !self::matching_identity(self::identity($snapshot), $anchor)) {
                continue;
            }
            foreach ($snapshot['segments'] as $segment) {
                $expected = self::public_segment($segment);
                if (!$verifytext) {
                    unset($expected['text']);
                }
                if (self::matching_identity($expected, $anchor)) {
                    $validated[] = self::identity($snapshot) + self::public_segment($segment) + ['cmid' => $snapshot['cmid']];
                    break;
                }
            }
        }
        return $validated;
    }

    /** Authorize an approved Studio transcript for Assistant retrieval through its original course file. */
    public static function index_transcript_source(int $courseid, int $revisionid): void {
        global $DB;

        $release = release_authorization::approved_transcript($courseid, $revisionid);
        $draft = $release['draft'];
        if (empty($draft['localmedia'])) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        $sourceid = (int) $draft['sourceRevisionId'];
        $publication = source_lifecycle::with_lock($sourceid, static function () use (
            $DB, $courseid, $revisionid, $sourceid
        ): int {
            $release = release_authorization::approved_transcript($courseid, $revisionid);
            $file = source_registry::resolve($courseid, $sourceid);
            $cm = get_fast_modinfo($courseid)->get_cm(\context::instance_by_id($file->get_contextid())->instanceid);
            $key = hash('sha256', "assistant-transcript:$courseid:$sourceid:$revisionid");
            $existing = $DB->get_field('local_rayeshcore_publications', 'id', ['receiptkey' => $key]);
            if ($existing) {
                return (int) $existing;
            }
            return $DB->insert_record('local_rayeshcore_publications', (object) [
                'revisionid' => $revisionid, 'approvalid' => $release['approval']->id, 'receiptkey' => $key,
                'component' => 'local_rayeshcore_transcript', 'nativecmid' => $cm->id, 'nativeinstanceid' => $cm->instance,
                'status' => 'published', 'nativehash' => $release['revision']->contenthash,
                'timecreated' => time(), 'timemodified' => time(),
            ]);
        });
        self::index($courseid, $publication);
    }

    private static function eligible_publications(int $courseid, bool $readyonly = false, ?array $publicationids = null): array {
        global $DB;

        $params = ['courseid' => $courseid];
        $filter = '';
        if ($readyonly) {
            $filter .= ' AND k.state = :readystate';
            $params['readystate'] = 'ready';
        }
        if ($publicationids !== null) {
            if (!$publicationids) {
                return [];
            }
            [$insql, $selectedparams] = $DB->get_in_or_equal($publicationids, SQL_PARAMS_NAMED, 'publication');
            $filter .= " AND pub.id $insql";
            $params += $selectedparams;
        }
        $rows = $DB->get_recordset_sql(
            "SELECT pub.id, CASE WHEN pub.component = 'local_rayeshcore_document' THEN a.title ELSE res.name END AS name, k.state
               FROM {local_rayeshcore_publications} pub
               JOIN {resource} res ON res.id = pub.nativeinstanceid AND res.course = :courseid
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
          LEFT JOIN {local_rayeshcore_knowledge} k ON k.publicationid = pub.id AND k.courseid = res.course
              WHERE pub.status = 'published' AND ((pub.component IN ('mod_resource', 'local_rayeshcore_transcript') AND a.kind = 'transcript')
                 OR (pub.component = 'local_rayeshcore_document' AND a.kind = 'document'))
                    $filter
           ORDER BY pub.id DESC",
            $params,
        );
        $eligible = [];
        try {
            foreach ($rows as $row) {
                if (self::eligible_snapshot($courseid, (int) $row->id) !== null) {
                    $eligible[$row->id] = $row;
                }
            }
        } finally {
            $rows->close();
        }
        return $eligible;
    }

    /**
     * Index one explicit student-facing release and retain the processing destination for lifecycle work.
     *
     * @param int $courseid native course ID
     * @param int $publicationid published native transcript receipt
     * @return stdClass local knowledge receipt
     */
    public static function index(int $courseid, int $publicationid): stdClass {
        global $DB;

        require_capability('local/rayeshcore:release', studio_access::require_course($courseid));
        $snapshot = self::snapshot($courseid, $publicationid, true);
        $lock = lock_config::get_lock_factory('local_rayeshcore_knowledge')->get_lock((string) $publicationid, 10);
        if (!$lock) {
            throw new moodle_exception('processingconflict', 'local_rayeshcore');
        }
        try {
            return source_lifecycle::with_lock($snapshot['sourceRevisionId'], static function () use (
                $DB, $courseid, $publicationid
            ): stdClass {
                $snapshot = self::snapshot($courseid, $publicationid, true);
                $identity = self::identity($snapshot);
                $row = $DB->get_record(self::TABLE, ['publicationid' => $publicationid, 'courseid' => $courseid]);
                $origin = $row->processingorigin ?? 'avalai-embedding-001';
                if ($row && ($row->processingorigin !== $origin || self::identity($row) !== $identity
                        || !in_array($row->state, ['pending', 'ready'], true))) {
                    throw new moodle_exception('processingconflict', 'local_rayeshcore');
                }
                if (!$row) {
                    $row = (object) [
                        'courseid' => $courseid, 'publicationid' => $publicationid, 'revisionid' => $identity['artifactRevisionId'],
                        'sourceid' => $identity['sourceRevisionId'], 'fingerprint' => $identity['fingerprint'],
                        'processingorigin' => $origin, 'state' => 'pending', 'timemodified' => time(),
                    ];
                    $row->id = $DB->insert_record(self::TABLE, $row);
                }
                self::write_snapshot($row, $snapshot);
                self::snapshot($courseid, $publicationid, true);
                $row->state = 'ready';
                $row->timemodified = time();
                $DB->update_record(self::TABLE, $row);
                return $row;
            });
        } finally {
            $lock->release();
        }
    }

    /**
     * Query for the current actor, checking Moodle access again after the backend responds.
     *
     * @param int $courseid native course ID
     * @param string $query bounded natural language search
     * @param int $limit maximum number of anchors
     * @param int[]|null $publicationids optional configured Assistant release scope
     * @param bool $expandcontext include neighboring approved passages
     * @param callable|null $beforedispatch recheck the caller's current activity scope and policy
     * @return array status and eligible exact anchors, or scope_required if the eligible scope exceeds the limit
     */
    public static function search(int $courseid, string $query, int $limit = 6, ?array $publicationids = null,
            bool $expandcontext = false, ?callable $beforedispatch = null): array {
        global $DB;

        if (!self::actor_has_access($courseid)) {
            throw new moodle_exception('studiounavailable', 'local_rayeshcore');
        }
        $query = trim($query);
        if ($query === '' || strlen($query) > 512 || !mb_check_encoding($query, 'UTF-8') || str_contains($query, "\0")
                || $limit < 1 || $limit > 12) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        $eligible = [];
        $documents = [];
        $origins = [];
        $rows = $DB->get_recordset('local_rayeshcore_knowledge', ['courseid' => $courseid, 'state' => 'ready'], 'id DESC');
        try {
            foreach ($rows as $row) {
                $id = (int) $row->publicationid;
                if ($publicationids !== null && !in_array($id, $publicationids, true)) {
                    continue;
                }
                $snapshot = self::eligible_snapshot($courseid, $id);
                if (!$snapshot || self::identity($snapshot) !== self::identity($row)) {
                    continue;
                }
                if (count($eligible) === self::MAX_PUBLICATIONS) {
                    return ['status' => 'scope_required', 'hits' => []];
                }
                $eligible[$id] = self::identity($row);
                $origins[$id] = $row->processingorigin;
                $documents[$id] = $snapshot;
                if ($publicationids !== null && count($eligible) === count($publicationids)) {
                    break;
                }
            }
        } finally {
            $rows->close();
        }
        if (!$eligible) {
            return self::unavailable();
        }
        try {
            $queryvector = avalai_embeddings::vectors([$query], 'RETRIEVAL_QUERY', $beforedispatch)[0];
            $ranked = [];
            foreach ($documents as $id => $document) {
                $identity = $eligible[$id];
                $origin = $origins[$id];
                $vectors = avalai_embeddings::document($courseid, $document, static function () use (
                    $courseid, $id, $identity, $origin, $beforedispatch
                ): void {
                    global $DB, $USER;
                    // Recheck the approved revision before sending each uncached batch.
                    if ($beforedispatch !== null) {
                        $beforedispatch();
                    } else {
                        reload_all_capabilities();
                        \cache::make('core', 'user_group_groupings')->delete($USER->id);
                        \course_modinfo::clear_instance_cache($courseid);
                    }
                    $row = $DB->get_record(self::TABLE, ['courseid' => $courseid, 'publicationid' => $id,
                        'processingorigin' => $origin, 'state' => 'ready']);
                    if (!$row || self::identity($row) !== $identity || !self::actor_has_access($courseid)
                            || self::identity(self::snapshot($courseid, $id, true)) !== $identity) {
                        throw new moodle_exception('sourcechanged', 'local_rayeshcore');
                    }
                });
                foreach ($document['segments'] as $i => $segment) {
                    $score = array_sum(array_map(static fn($a, $b) => $a * $b, $vectors[$i], $queryvector));
                    if ($score >= 0.45) {
                        $ranked[] = ['score' => $score, 'publication' => $id, 'position' => $i,
                            'hit' => $eligible[$id] + self::public_segment($segment)];
                    }
                }
            }
            usort($ranked, static fn($a, $b) => $b['score'] <=> $a['score']);
            $hits = $expandcontext ? self::context_hits($ranked, $documents, $eligible, $limit)
                : array_column(array_slice($ranked, 0, $limit), 'hit');
        } catch (moodle_exception) {
            return self::unavailable();
        }
        $verified = [];
        $snapshots = [];
        reload_all_capabilities();
        if (!self::actor_has_access($courseid)) {
            return self::unavailable();
        }
        \course_modinfo::clear_instance_cache($courseid);
        foreach ($hits as $hit) {
            if (!is_array($hit) || !is_int($id = $hit['publicationId'] ?? null)
                    || !isset($eligible[$id]) || !self::matching_identity($eligible[$id], $hit)) {
                return self::unavailable();
            }
            if (!array_key_exists($id, $snapshots)) {
                $current = $DB->get_record(self::TABLE, ['courseid' => $courseid, 'publicationid' => $id,
                    'processingorigin' => $origins[$id], 'state' => 'ready']);
                $snapshots[$id] = $current && self::identity($current) === $eligible[$id]
                    ? self::eligible_snapshot($courseid, $id) : null;
            }
            $snapshot = $snapshots[$id];
            if (!$snapshot || self::identity($snapshot) !== $eligible[$id]) {
                continue;
            }
            foreach ($snapshot['segments'] as $segment) {
                $anchor = self::public_segment($segment);
                if (self::matching_identity($anchor, $hit)) {
                    $verified[] = $eligible[$id] + $anchor + ['cmid' => $snapshot['cmid']];
                    continue 2;
                }
            }
            return self::unavailable();
        }
        return ['status' => 'ready', 'hits' => $verified];
    }

    /** Preserve original anchors while supplying neighboring explanation within a bounded evidence budget. */
    private static function context_hits(array $ranked, array $documents, array $eligible, int $limit): array {
        $hits = [];
        $bytes = 0;
        $windows = 0;
        foreach ($ranked as $candidate) {
            $id = $candidate['publication'];
            $position = $candidate['position'];
            if (isset($hits["$id:$position"])) {
                continue;
            }
            $segments = $documents[$id]['segments'];
            $center = $segments[$position];
            $positions = range(max(0, $position - 1), min(count($segments) - 1, $position + 2));
            foreach ($positions as $index) {
                $segment = $segments[$index];
                $key = "$id:$index";
                $near = isset($center['page'])
                    ? abs($segment['page'] - $center['page']) <= 1
                    : $segment['startMs'] <= $center['endMs'] + 45000
                        && $segment['endMs'] >= $center['startMs'] - 45000;
                if (!$near || isset($hits[$key]) || $bytes + strlen($segment['text']) > 24000) {
                    continue;
                }
                $hits[$key] = $eligible[$id] + self::public_segment($segment);
                $bytes += strlen($segment['text']);
                if (count($hits) === 12) {
                    return array_values($hits);
                }
            }
            if (++$windows >= $limit) {
                break;
            }
        }
        return array_values($hits);
    }

    /** Look at current neutral provenance for an index maintenance task. */
    public static function indexable(int $courseid, int $publicationid): ?array {
        try {
            return self::snapshot($courseid, $publicationid, false);
        } catch (moodle_exception $exception) {
            if (in_array($exception->errorcode, ['artifactunavailable', 'sourceunavailable', 'sourcechanged'], true)) {
                return null;
            }
            throw $exception;
        }
    }

    /** @internal Rebuild only the exact existing approved version against its original processing installation. */
    public static function write_snapshot(stdClass $row, array $snapshot): void {
        $identity = self::identity($row);
        if ($identity !== self::identity($snapshot)) {
            throw new moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        avalai_embeddings::document((int) $row->courseid, $snapshot);
    }

    /** @internal Retire an exact knowledge copy without sending any source content. */
    public static function revoke_snapshot(stdClass $row): void {
        avalai_embeddings::forget((int) $row->courseid, self::identity($row));
        if (in_array($row->processingorigin, [self::LOCAL_ORIGIN, 'avalai-embedding-001'], true)) {
            return;
        }
        $payload = ['courseId' => (string) $row->courseid] + self::identity($row);
        $response = processing_client::knowledge('revoke', $payload, $row->processingorigin);
        if (!self::matching_identity(['status' => 'revoked'] + $payload, $response)) {
            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
        }
    }

    /** Check the actor's current native activity audience before returning even an individual anchor. */
    private static function eligible_snapshot(int $courseid, int $publicationid): ?array {
        try {
            return self::snapshot($courseid, $publicationid, true);
        } catch (moodle_exception) {
            return null;
        }
    }

    /**
     * Confirm the exact original Source Revision, reviewer receipt and current native published bytes.
     * Native group availability always applies to actor requests. The neutral path is internal maintenance only.
     */
    private static function snapshot(int $courseid, int $publicationid, bool $actor): array {
        global $DB;

        $row = $DB->get_record_sql(
            "SELECT pub.id, pub.nativecmid, pub.nativeinstanceid, pub.receiptkey, pub.approvalid, pub.nativehash, pub.component,
                    r.id AS revisionid, r.payloadjson, r.sourcejson, r.contenthash, a.kind,
                    approval.contenthash AS approvalhash, approval.approvedby
               FROM {local_rayeshcore_publications} pub
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
               JOIN {local_rayeshcore_approvals} approval ON approval.id = pub.approvalid AND approval.revisionid = r.id
              WHERE p.courseid = :courseid AND pub.id = :publicationid
                AND pub.status = 'published' AND r.provenance = 'source_linked'
                AND ((pub.component IN ('mod_resource', 'local_rayeshcore_transcript') AND a.kind = 'transcript')
                 OR (pub.component = 'local_rayeshcore_document' AND a.kind = 'document'))",
            ['courseid' => $courseid, 'publicationid' => $publicationid],
        );
        if (!$row || !$row->approvedby || !hash_equals($row->approvalhash, $row->contenthash)
                || !hash_equals($row->contenthash, hash('sha256', $row->payloadjson . "\n" . $row->sourcejson))) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        $course = $DB->get_record('course', ['id' => $courseid]);
        if (!$course || !$course->visible) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        $cm = get_fast_modinfo($course, $actor ? 0 : -1)->get_cms()[$row->nativecmid] ?? null;
        if (!$cm || (int) $cm->instance !== (int) $row->nativeinstanceid
                || $cm->modname !== 'resource' || !$cm->visible || !$cm->visibleoncoursepage || $cm->deletioninprogress
                || !course_visibility::section_is_open($cm->get_section_info())
                || ($row->kind === 'transcript' && $row->component === 'mod_resource' && !self::matches_release_scope($row, $cm, $actor))
                || ($actor && (!$cm->uservisible || !has_capability('mod/resource:view', $cm->context)))) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        $draft = json_decode($row->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        $sources = json_decode($row->sourcejson, true, flags: JSON_THROW_ON_ERROR);
        if ($row->kind === 'document') {
            $sourceid = $draft['sourceRevisionId'] ?? null;
            $profile = $draft['extractorProfile'] ?? null;
            $hash = hash('sha256', json_encode($draft['segments'], JSON_THROW_ON_ERROR));
            if (($draft['kind'] ?? '') !== 'document' || !is_int($sourceid) || $sources !== [$sourceid]
                    || !hash_equals($row->nativehash, $hash)
                    || !in_array($profile, [null, source_preparation::PDF_PROFILE], true)
                    || !in_array($row->receiptkey, document_evidence::receipt_keys($courseid, $sourceid, $hash, $profile), true)
                    || !$DB->record_exists('local_rayeshcore_source_revs', ['id' => $sourceid, 'courseid' => $courseid, 'cmid' => $cm->id])
                    || source_lifecycle::withdrawal_reason($courseid, $sourceid) !== null) {
                throw new moodle_exception('sourcechanged', 'local_rayeshcore');
            }
            return ['publicationId' => (int) $row->id, 'artifactRevisionId' => (int) $row->revisionid,
                'sourceRevisionId' => $sourceid, 'fingerprint' => $hash, 'cmid' => (int) $cm->id, 'segments' => $draft['segments']];
        }
        if (($draft['kind'] ?? '') !== 'transcript_candidate' || !is_int($sourceid = $draft['sourceRevisionId'] ?? null)
                || $sources !== [$sourceid] || source_lifecycle::withdrawal_reason($courseid, $sourceid) !== null) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        if ($row->component === 'local_rayeshcore_transcript') {
            $source = $DB->get_record('local_rayeshcore_source_revs',
                ['id' => $sourceid, 'courseid' => $courseid, 'cmid' => $cm->id]);
            if (!$source || empty($draft['localmedia']) || !hash_equals($source->fingerprint, $draft['fingerprint'])
                    || !hash_equals($row->contenthash, $row->nativehash)
                    || !hash_equals($row->receiptkey, hash('sha256', "assistant-transcript:$courseid:$sourceid:$row->revisionid"))
                    || !source_registry::inspect_revision($source, $cm)[0]) {
                throw new moodle_exception('sourcechanged', 'local_rayeshcore');
            }
            return ['publicationId' => (int) $row->id, 'artifactRevisionId' => (int) $row->revisionid,
                'sourceRevisionId' => $sourceid, 'fingerprint' => $row->contenthash, 'cmid' => (int) $cm->id,
                'segments' => $draft['segments']];
        }
        $expected = transcript_files::render($draft)[transcript_files::TEXT];
        $fingerprint = hash('sha256', $expected);
        if (!$row->nativehash || !transcript_publication::matches_published_files($cm, $row->nativehash,
                [$expected, transcript_files::render($draft, 'plain')[transcript_files::TEXT]])) {
            throw new moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        return ['publicationId' => (int) $row->id, 'artifactRevisionId' => (int) $row->revisionid, 'sourceRevisionId' => $sourceid,
            'fingerprint' => $fingerprint, 'cmid' => (int) $cm->id, 'segments' => $draft['segments'], 'publishedtranscript' => true];
    }

    /**
     * Verify the published native audience still matches the immutable release intent.
     * Do not interpret a later manual widening as approval to retrieve the content.
     */
    private static function matches_release_scope(stdClass $publication, \cm_info $cm, bool $actor): bool {
        global $CFG, $DB, $USER;

        foreach ($DB->get_records('local_rayeshcore_release_auths', ['approvalid' => $publication->approvalid]) as $auth) {
            if (!hash_equals($publication->receiptkey, hash('sha256', "transcript:$publication->approvalid:$auth->settingshash"))
                    || !hash_equals($auth->settingshash, hash('sha256', $auth->settingsjson))) {
                continue;
            }
            $settings = json_decode($auth->settingsjson, true);
            if (($settings['type'] ?? '') !== 'transcript' || ($settings['sectionid'] ?? null) !== (int) $cm->section
                    || !is_int($groupid = $settings['groupid'] ?? null)) {
                return false;
            }
            if ($groupid === 0) {
                return course_visibility::unrestricted($cm->availability);
            }
            if (empty($CFG->enableavailability)
                    || !isset(\core_plugin_manager::instance()->get_enabled_plugins('availability')['group'])
                    || !$DB->record_exists('groups', ['id' => $groupid, 'courseid' => $cm->course])) {
                return false;
            }
            if ($actor && !groups_is_member($groupid, (int) $USER->id)
                    && !has_capability('moodle/site:accessallgroups', $cm->context)) {
                return false;
            }
            $expected = \core_availability\tree::get_root_json([\availability_group\condition::get_json($groupid)]);
            return json_decode($cm->availability ?? '') == $expected;
        }
        return false;
    }

    /** Check active course participation without promoting an inactive enrollment to a staff viewer. */
    private static function actor_has_access(int $courseid): bool {
        global $DB, $USER;

        $context = context_course::instance($courseid);
        if ($courseid === (int) SITEID || !get_course($courseid, false)->visible
                || !$DB->record_exists('user', ['id' => $USER->id, 'deleted' => 0, 'suspended' => 0])) {
            return false;
        }
        if (enrol_get_enrolment_end($courseid, $USER->id) !== false) {
            return true;
        }
        $enrolled = $DB->record_exists_sql('SELECT 1 FROM {user_enrolments} ue JOIN {enrol} e ON e.id = ue.enrolid
            WHERE ue.userid = :userid AND e.courseid = :courseid', ['userid' => $USER->id, 'courseid' => $courseid]);
        return !$enrolled && is_viewing($context);
    }

    /** Project only the exact anchor and its authorized displayed text. */
    private static function public_segment(array $segment): array {
        return array_intersect_key($segment, array_flip(['startMs', 'endMs', 'page', 'paragraph', 'text', 'language']));
    }

    /** Project an immutable backend identity from a snapshot or local index receipt. */
    private static function identity(array|stdClass $row): array {
        return is_array($row) ? array_intersect_key($row, array_flip(['publicationId', 'artifactRevisionId', 'sourceRevisionId',
            'fingerprint'])) : ['publicationId' => (int) $row->publicationid, 'artifactRevisionId' => (int) $row->revisionid,
            'sourceRevisionId' => (int) $row->sourceid, 'fingerprint' => $row->fingerprint];
    }

    /** Verify exact values without depending on JSON object key ordering. */
    private static function matching_identity(array $expected, array $actual): bool {
        foreach ($expected as $name => $value) {
            if (($actual[$name] ?? null) !== $value) {
                return false;
            }
        }
        return true;
    }

    /** Return a neutral result when nothing fully qualified can answer the search. */
    private static function unavailable(): array {
        return ['status' => 'index_unavailable', 'hits' => []];
    }
}
