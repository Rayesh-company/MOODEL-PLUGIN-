<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use local_rayeshcore\course_knowledge;
use moodle_exception;

/** Authorizes exact course evidence and any Generated Explain answer before release. */
final class answer {
    public const MAX_QUESTION_BYTES = 512;

    /**
     * Prepare and release an answer for this request.
     *
     * @param int $cmid Moodle Assistant course-module ID
     * @param string $question learner question
     * @param generated_explain|null $explain configured Generated Explain service
     * @return array final authorized outcome
     */
    public static function ask(int $cmid, string $question, ?generated_explain $explain = null): array {
        return self::release_buffered($cmid, self::prepare($cmid, $question, $explain));
    }

    /**
     * Prepare the response for an authorized activity. Call release_buffered immediately before using it.
     *
     * @param int $cmid Moodle Assistant course-module ID
     * @param string $question learner question
     * @param generated_explain|null $explain configured Generated Explain service
     * @param bool $references request the extractive Find References operation
     * @param bool $defer submit Generated Explain for later collection
     * @return array provisional response
     */
    public static function prepare(
        int $cmid,
        string $question,
        ?generated_explain $explain = null,
        bool $references = false,
        bool $defer = false,
    ): array {
        $question = trim($question);
        $access = activity::require_view($cmid);
        if ($question === '' || strlen($question) > self::MAX_QUESTION_BYTES || !mb_check_encoding($question, 'UTF-8')
                || str_contains($question, "\0")) {
            throw new moodle_exception('invalidquestion', 'mod_rayeshassistant');
        }
        $courseid = (int) $access['course']->id;
        $instance = $access['instance'];
        if (assessment_policy::blocks($courseid)) {
            generated_explain::discard_pending($cmid);
            return self::outcome('protected', $instance->mode);
        }
        $publicationids = activity::publication_ids((int) $instance->id);
        if (!$publicationids) {
            return self::outcome('unavailable', $instance->mode);
        }
        $pilot = !$references && $instance->mode === 'explain' ? generated_explain::pilot_publication($cmid) : null;
        if ($pilot !== null) {
            if (!in_array($pilot, $publicationids, true)) {
                return self::outcome('unavailable', $instance->mode);
            }
            return ($explain ?? new generated_explain())->prepare($cmid, $courseid, $pilot, $question, $defer);
        }
        $result = course_knowledge::search($courseid, $question, 3, $publicationids);
        if ($result['status'] !== 'ready') {
            return self::outcome('unavailable', $instance->mode);
        }
        $response = [
            'status' => $result['hits'] ? 'grounded' : 'abstain',
            'mode' => $instance->mode,
            'citations' => $result['hits'],
        ];
        return $references ? $response + ['references' => true] : $response;
    }

    /** Collect this learner's provisional response from the current pilot activity. */
    public static function poll(int $cmid): array {
        $access = activity::require_view($cmid);
        $courseid = (int) $access['course']->id;
        $instance = $access['instance'];
        if (assessment_policy::blocks($courseid)) {
            generated_explain::discard_pending($cmid);
            return self::outcome('protected', $instance->mode);
        }
        $pilot = $instance->mode === 'explain' ? generated_explain::pilot_publication($cmid) : null;
        if ($pilot === null || !in_array($pilot, activity::publication_ids((int) $instance->id), true)) {
            generated_explain::discard_pending($cmid);
            return self::outcome('unavailable', $instance->mode);
        }
        return generated_explain::collect($cmid, $courseid, $pilot);
    }

    /**
     * Recheck native activity, actor and exact citations before releasing content.
     *
     * @param int $cmid Moodle Assistant course-module ID
     * @param array $response provisional answer generated in this request
     * @return array final authorized outcome
     */
    public static function release_buffered(int $cmid, array $response): array {
        $access = activity::refresh_view($cmid);
        if (!$access) {
            generated_explain::discard_pending($cmid);
            return self::outcome('unavailable', $response['mode']);
        }
        $courseid = (int) $access['course']->id;
        if (assessment_policy::blocks($courseid)) {
            generated_explain::discard_pending($cmid);
            return self::outcome('protected', $access['instance']->mode);
        }
        if ($access['instance']->mode !== $response['mode']) {
            generated_explain::discard_pending($cmid);
            return self::outcome('unavailable', $access['instance']->mode);
        }
        if ($response['status'] === 'buffered') {
            $scope = activity::publication_ids((int) $access['instance']->id);
            return generated_explain::release($cmid, $courseid, $response['generation'], $scope);
        }
        if (isset($response['generated'])) {
            // A previously released result no longer carries the manifest required for another release.
            return self::outcome('unavailable', $response['mode']);
        }
        if (!$response['citations']) {
            return $response;
        }
        $scope = activity::publication_ids((int) $access['instance']->id);
        $citations = course_knowledge::reauthorize($courseid, $response['citations'], $scope);
        if (count($citations) !== count($response['citations'])) {
            return self::outcome('unavailable', $response['mode']);
        }
        $released = ['status' => 'grounded', 'mode' => $response['mode'], 'citations' => $citations];
        return empty($response['references']) ? $released : $released + ['references' => true];
    }

    /** @return array Explicit response carrying no private source text. */
    public static function outcome(string $status, string $mode): array {
        return ['status' => $status, 'mode' => $mode, 'citations' => []];
    }
}
