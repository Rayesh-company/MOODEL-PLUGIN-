<?php
namespace local_rayeshcore;

/** Approved excerpts from a native course document, anchored to pages and paragraphs. */
final class document_evidence {
    public static function segments(array $pages): array {
        $segments = [];
        foreach ($pages as $page) {
            $paragraph = 0;
            foreach (preg_split('/\R\s*\R/u', trim($page['text']), -1, PREG_SPLIT_NO_EMPTY) as $block) {
                foreach (mb_str_split($block, 700) as $excerpt) {
                    if (trim($excerpt) !== '') {
                        $segments[] = ['page' => (int) $page['page'], 'paragraph' => ++$paragraph,
                            'language' => preg_match('/\p{Arabic}/u', $excerpt) ? 'fa' : 'und', 'text' => trim($excerpt)];
                    }
                }
            }
        }
        return $segments;
    }

    /** Bind teacher review to the extraction profile while retaining legacy unversioned form tokens. */
    public static function review_hash(string $segmenthash, ?string $extractorprofile): string {
        return $extractorprofile === null ? $segmenthash : hash('sha256', "document-review:$extractorprofile:$segmenthash");
    }

    /** @return string[] Current profile-specific receipt key followed by the historical candidate. */
    public static function receipt_keys(int $courseid, int $sourceid, string $segmenthash, ?string $extractorprofile): array {
        return [hash('sha256', "document-profile:$courseid:$sourceid:$segmenthash:$extractorprofile"),
            hash('sha256', "document:$courseid:$sourceid:$segmenthash")];
    }

    public static function release(int $courseid, int $sourceid, array $segments, string $expected,
            ?string $extractorprofile = null): int {
        global $DB, $USER;
        $context = studio_access::require_course($courseid);
        foreach (['manageartifacts', 'approve', 'release'] as $permission) {
            require_capability("local/rayeshcore:$permission", $context);
        }
        $hash = hash('sha256', json_encode($segments, JSON_THROW_ON_ERROR));
        if (!$segments || !hash_equals($expected, $hash)) {
            throw new \moodle_exception('sourcechanged', 'local_rayeshcore');
        }
        if (!in_array($extractorprofile, [null, source_preparation::PDF_PROFILE], true)) {
            throw new \moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        [$key, $historic] = self::receipt_keys($courseid, $sourceid, $hash, $extractorprofile);
        $lock = \core\lock\lock_config::get_lock_factory('local_rayeshcore_sources')->get_lock($key, 10);
        if (!$lock) {
            throw new \moodle_exception('sourcebusy', 'local_rayeshcore');
        }
        try {
            $file = source_registry::resolve($courseid, $sourceid);
            $cm = get_fast_modinfo($courseid)->get_cm(\context::instance_by_id($file->get_contextid())->instanceid);
            $existing = $DB->get_records_sql(
                "SELECT pub.receiptkey, pub.id, revision.payloadjson
                   FROM {local_rayeshcore_publications} pub
                   JOIN {local_rayeshcore_artifact_revs} revision ON revision.id = pub.revisionid
                  WHERE pub.receiptkey IN (:currentkey, :historickey) AND pub.component = 'local_rayeshcore_document'",
                ['currentkey' => $key, 'historickey' => $historic],
            );
            foreach ([$key, $historic] as $candidate) {
                if (isset($existing[$candidate])) {
                    $payload = json_decode($existing[$candidate]->payloadjson, true, flags: JSON_THROW_ON_ERROR);
                    if (($payload['extractorProfile'] ?? null) === $extractorprofile) {
                        return (int) $existing[$candidate]->id;
                    }
                }
            }
            $transaction = $DB->start_delegated_transaction();
            $title = \core_text::substr($file->get_filename(), 0, 250);
            if ($extractorprofile === source_preparation::PDF_PROFILE) {
                $title = \core_text::substr($title, 0, 190) . ' · ' . get_string('pdfupdatedpublication', 'local_rayeshcore');
            }
            if (isset($segments[0]['startMs'])) {
                $title = \core_text::substr($title, 0, 180) . ' · ' . get_string('videoslidetext', 'local_rayeshcore');
            }
            $package = artifact_registry::create_package($courseid, $title);
            $artifact = artifact_registry::create_artifact($courseid, $package->id, 'document', $title);
            $payload = ['kind' => 'document', 'sourceRevisionId' => $sourceid, 'segments' => $segments];
            if ($extractorprofile !== null) {
                $payload['extractorProfile'] = $extractorprofile;
            }
            $revision = artifact_registry::add_revision($courseid, $artifact->id, $payload, [$sourceid]);
            $now = time();
            $approval = $DB->insert_record('local_rayeshcore_approvals', (object) ['revisionid' => $revision->id,
                'contenthash' => $revision->contenthash, 'approvedby' => $USER->id, 'timecreated' => $now]);
            $pub = $DB->insert_record('local_rayeshcore_publications', (object) ['revisionid' => $revision->id,
                'approvalid' => $approval, 'receiptkey' => $key, 'component' => 'local_rayeshcore_document', 'nativecmid' => $cm->id,
                'nativeinstanceid' => $cm->instance, 'status' => 'published', 'nativehash' => $hash,
                'timecreated' => $now, 'timemodified' => $now]);
            $transaction->allow_commit();
            return (int) $pub;
        } finally {
            $lock->release();
        }
    }
}
