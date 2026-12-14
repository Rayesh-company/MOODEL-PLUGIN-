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
    private const LIMIT = 32;
    private const ASSISTANT_SEGMENTS = 128;
    private const ASSISTANT_BYTES = 32768;

    /** List eligible native transcripts for an authorized course releaser. */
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
     * @return array publication IDs to native titles
     */
    public static function configuration_options(int $courseid): array {
        if (!self::actor_has_access($courseid)) {
            return [];
        }
        $options = [];
        foreach (self::eligible_publications($courseid) as $row) {
            if ($row->state === 'ready') {
                $options[(int) $row->id] = $row->name;
            }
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
        $identity = self::identity($snapshot);
        $anchors = array_map(static fn(array $segment): array =>
            $identity + self::public_segment($segment) + ['cmid' => $snapshot['cmid']], $snapshot['segments']);
        return ['status' => 'ready', 'publicationid' => $publicationid, 'origin' => $row->processingorigin, 'anchors' => $anchors];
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

    private static function authorize_groups(int $courseid, array $groups, array $publicationids, bool $verifytext): array {
        reload_all_capabilities();
        \course_modinfo::clear_instance_cache($courseid);
        if (!self::actor_has_access($courseid)) {
            return [];
        }
        $validated = [];
        $snapshots = [];
        foreach ($groups as $key => $anchors) {
            $validated[$key] = self::resolve_group($courseid, $anchors, $publicationids, $verifytext, $snapshots);
        }
        return $validated;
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

    private static function eligible_publications(int $courseid): array {
        global $DB;

        $rows = $DB->get_records_sql(
            "SELECT pub.id, res.name, k.state
               FROM {local_rayeshcore_publications} pub
               JOIN {resource} res ON res.id = pub.nativeinstanceid AND res.course = :courseid
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
          LEFT JOIN {local_rayeshcore_knowledge} k ON k.publicationid = pub.id
              WHERE pub.component = 'mod_resource' AND pub.status = 'published' AND a.kind = 'transcript'
           ORDER BY pub.id DESC",
            ['courseid' => $courseid],
            0,
            100,
        );
        return array_filter($rows, static fn(stdClass $row): bool => self::eligible_snapshot($courseid, (int) $row->id) !== null);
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
                $origin = processing_client::installation_id();
                $row = $DB->get_record(self::TABLE, ['publicationid' => $publicationid, 'courseid' => $courseid]);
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
     * @return array status and eligible exact anchors
     */
    public static function search(int $courseid, string $query, int $limit = 6, ?array $publicationids = null): array {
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
        $origin = null;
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
                if ($origin !== null && $row->processingorigin !== $origin) {
                    return self::unavailable();
                }
                $origin = $row->processingorigin;
                $eligible[$id] = self::identity($row);
                if (count($eligible) === self::LIMIT) {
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
            $response = processing_client::knowledge('search', [
                'courseId' => (string) $courseid, 'allowed' => array_values($eligible), 'query' => $query, 'limit' => $limit,
            ], $origin);
        } catch (moodle_exception) {
            return self::unavailable();
        }
        if (self::matching_identity(['status' => 'index_unavailable', 'hits' => []], $response)) {
            foreach (array_keys($eligible) as $id) {
                $DB->set_field(self::TABLE, 'state', 'pending', [
                    'courseid' => $courseid, 'publicationid' => $id, 'processingorigin' => $origin, 'state' => 'ready',
                ]);
            }
            return self::unavailable();
        }
        if (($response['status'] ?? '') !== 'ready' || !is_array($hits = $response['hits'] ?? null)
                || !array_is_list($hits) || count($hits) > $limit) {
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
                    'processingorigin' => $origin, 'state' => 'ready']);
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
        $payload = ['courseId' => (string) $row->courseid] + $identity;
        $response = processing_client::knowledge('index',
            $payload + ['segments' => array_map(self::public_segment(...), $snapshot['segments'])], $row->processingorigin);
        if (!self::matching_identity(['status' => 'ready'] + $payload, $response)) {
            throw new moodle_exception('processingunavailable', 'local_rayeshcore');
        }
    }

    /** @internal Retire an exact knowledge copy without sending any source content. */
    public static function revoke_snapshot(stdClass $row): void {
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
            "SELECT pub.id, pub.nativecmid, pub.nativeinstanceid, pub.receiptkey, pub.approvalid, pub.nativehash,
                    r.id AS revisionid, r.payloadjson, r.sourcejson, r.contenthash,
                    approval.contenthash AS approvalhash, approval.approvedby
               FROM {local_rayeshcore_publications} pub
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
               JOIN {local_rayeshcore_approvals} approval ON approval.id = pub.approvalid AND approval.revisionid = r.id
              WHERE p.courseid = :courseid AND pub.id = :publicationid AND pub.component = 'mod_resource'
                AND pub.status = 'published' AND r.provenance = 'source_linked' AND a.kind = 'transcript'",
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
                || !self::matches_release_scope($row, $cm, $actor)
                || ($actor && (!$cm->uservisible || !has_capability('mod/resource:view', $cm->context)))) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        $draft = json_decode($row->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        $sources = json_decode($row->sourcejson, true, flags: JSON_THROW_ON_ERROR);
        if (($draft['kind'] ?? '') !== 'transcript_candidate' || !is_int($sourceid = $draft['sourceRevisionId'] ?? null)
                || $sources !== [$sourceid] || source_lifecycle::withdrawal_reason($courseid, $sourceid) !== null) {
            throw new moodle_exception('sourceunavailable', 'local_rayeshcore');
        }
        $expected = transcript_files::render($draft)[transcript_files::TEXT];
        $fingerprint = hash('sha256', $expected);
        if (!$row->nativehash || !transcript_publication::matches_published_files($cm, $row->nativehash, $expected)) {
            throw new moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        return ['publicationId' => (int) $row->id, 'artifactRevisionId' => (int) $row->revisionid, 'sourceRevisionId' => $sourceid,
            'fingerprint' => $fingerprint, 'cmid' => (int) $cm->id, 'segments' => $draft['segments']];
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
        return array_intersect_key($segment, array_flip(['startMs', 'endMs', 'text', 'language']));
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
