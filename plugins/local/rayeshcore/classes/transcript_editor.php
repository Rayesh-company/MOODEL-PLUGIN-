<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use moodle_exception;
use stdClass;

/** Review and correct one exact transcript while preserving recording provenance. */
final class transcript_editor {
    /** Read one course-scoped revision and its live recording through the review permission. */
    public static function read(int $courseid, int $revisionid): array {
        $revision = artifact_registry::get_revision($courseid, $revisionid);
        $draft = json_decode($revision->payloadjson, true, flags: JSON_THROW_ON_ERROR);
        $sourceids = json_decode($revision->sourcejson, true, flags: JSON_THROW_ON_ERROR);
        if (($draft['kind'] ?? '') !== 'transcript_candidate' || !is_int($sourceid = $draft['sourceRevisionId'] ?? null)
                || $sourceids !== [$sourceid] || !is_array($range = $draft['requestedRange'] ?? null)) {
            throw new moodle_exception('artifactunavailable', 'local_rayeshcore');
        }
        if (!empty($draft['localmedia'])) {
            global $DB;
            $file = source_registry::resolve($courseid, $sourceid);
            $recording = ['file' => $file, 'durationms' => $draft['durationMs'], 'fingerprint' =>
                $DB->get_field('local_rayeshcore_source_revs', 'fingerprint', ['id' => $sourceid, 'courseid' => $courseid], MUST_EXIST)];
        } else {
            $recording = media_source::resolve_for_review($courseid, $sourceid);
        }
        $draft = transcript_candidate::validate($draft, $sourceid, $recording['fingerprint'], $recording['durationms'], $range);
        return ['revision' => $revision, 'draft' => $draft, 'recording' => $recording];
    }

    /** Return revision summaries after the caller has resolved the exact review snapshot. */
    public static function history(stdClass $revision): array {
        global $DB;

        return $DB->get_records('local_rayeshcore_artifact_revs', ['artifactid' => $revision->artifactid],
            'revisionno DESC', 'id, revisionno');
    }

    /** Save text and language corrections to unchanged time anchors, optionally filling exact gaps. */
    public static function save(int $courseid, int $revisionid, array $fields): stdClass {
        require_capability('local/rayeshcore:manageartifacts', studio_access::require_course($courseid));
        $review = self::read($courseid, $revisionid);
        $draft = $review['draft'];
        $segments = $draft['segments'];
        $gaps = $draft['coverage']['missingRanges'];
        $expected = [];
        foreach (['segment' => $segments, 'gap' => $gaps] as $kind => $intervals) {
            foreach ($intervals as $index => $unused) {
                $expected[] = $kind . $index . 'text';
                $expected[] = $kind . $index . 'language';
            }
        }
        if (array_diff($expected, array_keys($fields)) || array_diff(array_keys($fields), $expected)) {
            throw new moodle_exception('processinginvalid', 'local_rayeshcore');
        }
        foreach ($segments as $index => &$segment) {
            $text = $fields['segment' . $index . 'text'];
            $language = $fields['segment' . $index . 'language'];
            if ($text !== $segment['text'] || $language !== $segment['language']) {
                unset($segment['confidence']);
            }
            $segment['text'] = $text;
            $segment['language'] = $language;
        }
        unset($segment);
        foreach ($gaps as $index => $gap) {
            $text = $fields['gap' . $index . 'text'];
            if (is_string($text) && trim($text) === '') {
                continue;
            }
            $segments[] = $gap + ['text' => $text, 'language' => $fields['gap' . $index . 'language']];
        }
        usort($segments, static fn(array $a, array $b): int => $a['startMs'] <=> $b['startMs']);
        $corrected = transcript_candidate::revise_segments($draft, $segments);
        return artifact_registry::add_revision($courseid, (int) $review['revision']->artifactid, $corrected,
            [$draft['sourceRevisionId']], $revisionid);
    }
}
