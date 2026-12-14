<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use local_rayeshcore\course_knowledge;
use moodle_exception;
use moodle_url;
use stored_file;

/** Address an exact approved passage within one native Assistant activity. */
final class citation_link {
    /**
     * Open the exact approved passage requested by the current learner.
     *
     * @param int $cmid Current Assistant course-module ID.
     * @return array{access: array, citation: array, destination: array|null, transcript: array|null}
     */
    public static function open_request(int $cmid): array {
        global $PAGE;

        $access = activity::require_view($cmid);
        $courseid = (int) $access['course']->id;
        $instance = $access['instance'];
        $scope = activity::publication_ids((int) $instance->id);
        $PAGE->set_cacheable(false);
        if (assessment_policy::blocks($courseid)) {
            throw new moodle_exception('citationunavailable', 'mod_rayeshassistant');
        }

        $transcriptview = optional_param('transcript', false, PARAM_BOOL);
        $resolved = course_knowledge::resolve_citation($courseid, self::request_anchor(), $scope, $transcriptview);
        if (!$resolved || !hash_equals(hash('sha256', $resolved['citation']['text']), required_param('passageHash', PARAM_RAW))) {
            throw new moodle_exception('citationunavailable', 'mod_rayeshassistant');
        }
        $response = answer::release_buffered($cmid, [
            'status' => 'grounded', 'mode' => $instance->mode, 'citations' => [$resolved['citation']],
        ], $scope);
        if ($response['status'] !== 'grounded' || ($transcriptview && !$resolved['segments'])) {
            throw new moodle_exception('citationunavailable', 'mod_rayeshassistant');
        }
        $citation = $response['citations'][0];
        $transcript = null;
        if ($resolved['publishedtranscript']) {
            $url = self::url($cmid, $citation);
            $url->param('transcript', 1);
            $url->set_anchor(self::transcript_anchor($citation));
            $transcript = ['url' => $url, 'segments' => $resolved['segments']];
        }
        return [
            'access' => $access,
            'citation' => $citation,
            'destination' => $transcript ? null : self::source_destination($courseid, $cmid, $citation),
            'transcript' => $transcript,
        ];
    }

    /** Read the exact Publication, revisions and Knowledge Segment location from the request. */
    private static function request_anchor(): array {
        $anchor = [
            'publicationId' => required_param('publicationId', PARAM_INT),
            'artifactRevisionId' => required_param('artifactRevisionId', PARAM_INT),
            'sourceRevisionId' => required_param('sourceRevisionId', PARAM_INT),
            'fingerprint' => required_param('fingerprint', PARAM_RAW),
            'language' => required_param('language', PARAM_RAW),
        ];
        $paragraph = optional_param('paragraph', null, PARAM_INT);
        if ($paragraph !== null) {
            $anchor['paragraph'] = $paragraph;
            $anchor['page'] = required_param('page', PARAM_INT);
        } else {
            $anchor['startMs'] = required_param('startMs', PARAM_INT);
            $anchor['endMs'] = required_param('endMs', PARAM_INT);
        }
        return $anchor;
    }

    public static function url(int $cmid, array $citation): moodle_url {
        $keys = ['publicationId', 'artifactRevisionId', 'sourceRevisionId', 'fingerprint', 'language',
            'page', 'paragraph', 'startMs', 'endMs'];
        return new moodle_url('/mod/rayeshassistant/citation.php',
            ['id' => $cmid, 'passageHash' => hash('sha256', $citation['text'])]
                + array_intersect_key($citation, array_flip($keys)));
    }

    /**
     * Resolve a browser-readable source for a citation the caller has just authorized.
     *
     * @param int $courseid current Moodle course
     * @param int $cmid current Assistant activity
     * @param array $citation authorized exact citation
     * @return array{file: stored_file, url: moodle_url}|null
     */
    private static function source_destination(int $courseid, int $cmid, array $citation): ?array {
        global $CFG, $DB;

        $context = \context_module::instance($citation['cmid']);
        // A separately released transcript belongs to its own File. Its recording has a different context.
        $source = $DB->get_record('local_rayeshcore_source_revs', [
            'id' => $citation['sourceRevisionId'], 'courseid' => $courseid, 'cmid' => $citation['cmid'],
            'contextid' => $context->id, 'component' => 'mod_resource', 'filearea' => 'content',
            'itemid' => 0, 'timewithdrawn' => null,
        ]);
        if (!$source) {
            return null;
        }
        $storage = get_file_storage();
        $file = $storage->get_file($context->id, 'mod_resource', 'content', 0, $source->filepath, $source->filename);
        if (!$file || $file->is_external_file() || !hash_equals($source->nativehash, $file->get_contenthash())) {
            return null;
        }
        $fragment = self::source_fragment($file, $citation);
        if ($fragment === null) {
            return null;
        }

        require_once($CFG->dirroot . '/mod/resource/locallib.php');
        require_once($CFG->libdir . '/resourcelib.php');
        $module = get_coursemodule_from_id('resource', $citation['cmid'], $courseid);
        $resource = $module ? $DB->get_record('resource', ['id' => $module->instance, 'course' => $courseid]) : false;
        if (!$resource) {
            return null;
        }
        $files = $storage->get_area_files($context->id, 'mod_resource', 'content', 0, 'sortorder DESC, id ASC', false);
        $primary = reset($files);
        $resource->mainfile = $primary ? $primary->get_filename() : '';
        if ((int) resource_get_final_display_type($resource) === RESOURCELIB_DISPLAY_DOWNLOAD) {
            return null;
        }
        $url = self::url($cmid, $citation);
        $url->param('source', 1);
        $url->set_anchor($fragment);
        return ['file' => $file, 'url' => $url];
    }

    /** Construct a browser-supported fragment for the exact authorized anchor and file type. */
    private static function source_fragment(stored_file $file, array $citation): ?string {
        $mime = $file->get_mimetype();
        if ($mime === 'application/pdf' && ($citation['page'] ?? 0) > 0) {
            return 'page=' . $citation['page'];
        }
        if (!isset($citation['startMs'], $citation['endMs']) || !in_array($mime, [
            'audio/wav', 'audio/x-wav', 'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/webm', 'video/mp4', 'video/webm',
        ], true)) {
            return null;
        }
        return sprintf('t=%.3F,%.3F', $citation['startMs'] / 1000, $citation['endMs'] / 1000);
    }

    public static function range(array $citation): string {
        if (isset($citation['paragraph'])) {
            return get_string($citation['page'] ? 'documentpage' : 'documentparagraph',
                'mod_rayeshassistant', (object) $citation);
        }
        return self::time($citation['startMs']) . ' – ' . self::time($citation['endMs']);
    }

    /** Return the stable HTML fragment of one approved transcript interval. */
    public static function transcript_anchor(array $segment): string {
        return 'transcript-segment-' . $segment['startMs'] . '-' . $segment['endMs'];
    }

    /** @return string Exact visible millisecond anchor. */
    private static function time(int $milliseconds): string {
        return sprintf('%02d:%02d.%03d', intdiv($milliseconds, 60000), intdiv($milliseconds % 60000, 1000), $milliseconds % 1000);
    }
}
