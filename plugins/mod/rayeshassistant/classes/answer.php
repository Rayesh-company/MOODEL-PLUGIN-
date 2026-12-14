<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace mod_rayeshassistant;

use local_rayeshcore\course_knowledge;
use moodle_exception;

/** Returns exact, grounded course evidence in the configured teaching mode. */
final class answer {
    public const MAX_QUESTION_BYTES = 512;

    /**
     * Buffer an answer only after Moodle authorizes the exact native activity.
     *
     * @param int $cmid Moodle Assistant course-module ID
     * @param string $question learner question
     * @return array response status, mode and exact citations
     */
    public static function ask(int $cmid, string $question): array {
        $question = trim($question);
        $access = activity::require_view($cmid);
        if ($question === '' || strlen($question) > self::MAX_QUESTION_BYTES || !mb_check_encoding($question, 'UTF-8')
                || str_contains($question, "\0")) {
            throw new moodle_exception('invalidquestion', 'mod_rayeshassistant');
        }
        $courseid = (int) $access['course']->id;
        $instance = $access['instance'];
        if (assessment_policy::blocks($courseid)) {
            return self::outcome('protected', $instance->mode);
        }
        $publicationids = activity::publication_ids((int) $instance->id);
        if (!$publicationids) {
            return self::outcome('unavailable', $instance->mode);
        }
        $unavailable = self::outcome('unavailable', $instance->mode);
        $scopecheck = self::dispatch_check($cmid, self::outcome('abstain', $instance->mode), $publicationids);
        $result = course_knowledge::search($courseid, $question, 3, $publicationids, true, $scopecheck);
        if ($result['status'] !== 'ready') {
            return self::release_buffered($cmid, $unavailable, $publicationids);
        }
        $response = self::release_buffered($cmid, [
            'status' => $result['hits'] ? 'grounded' : 'abstain',
            'mode' => $instance->mode,
            'citations' => $result['hits'],
        ], $publicationids);
        if (!in_array($response['status'], ['grounded', 'abstain'], true)) {
            return $response;
        }
        try {
            $text = \local_aiquizgen\ai_service::answer_chat($question, $response['mode'], $response['citations'], true,
                self::dispatch_check($cmid, $response, $publicationids));
        } catch (moodle_exception) {
            return self::release_buffered($cmid, $unavailable, $publicationids);
        }
        $response += $text;
        $response['status'] = match (true) {
            $text['answer'] !== '' => 'grounded',
            $text['general'] !== '' => 'general',
            $text['clarification'] !== '' => 'clarify',
            default => 'abstain',
        };
        return self::release_buffered($cmid, $response, $publicationids);
    }

    /** Recheck a buffered payload immediately before each provider dispatch. */
    private static function dispatch_check(int $cmid, array $response, array $publicationids): callable {
        return static function () use ($cmid, $response, $publicationids): void {
            $current = self::release_buffered($cmid, $response, $publicationids);
            if ($current['status'] !== $response['status']) {
                throw new moodle_exception('activityunavailable', 'mod_rayeshassistant');
            }
        };
    }

    /**
     * Recheck native activity, actor and exact citations before releasing content.
     *
     * @param int $cmid Moodle Assistant course-module ID
     * @param array $response provisional answer generated in this request
     * @param int[]|null $publicationids publication scope captured at request start
     * @return array final authorized outcome
     */
    public static function release_buffered(int $cmid, array $response, ?array $publicationids = null): array {
        $access = activity::refresh_view($cmid);
        if (!$access) {
            return self::outcome('unavailable', $response['mode']);
        }
        $courseid = (int) $access['course']->id;
        if (assessment_policy::blocks($courseid)) {
            return self::outcome('protected', $access['instance']->mode);
        }
        if ($access['instance']->mode !== $response['mode']) {
            return self::outcome('unavailable', $access['instance']->mode);
        }
        $scope = activity::publication_ids((int) $access['instance']->id);
        if (!$scope || ($publicationids !== null && $scope !== $publicationids)) {
            return self::outcome('unavailable', $response['mode']);
        }
        if (!$response['citations']) {
            return $response;
        }
        $citations = course_knowledge::reauthorize($courseid, $response['citations'], $scope);
        if (count($citations) !== count($response['citations'])) {
            return self::outcome('unavailable', $response['mode']);
        }
        return ['status' => $response['status'], 'mode' => $response['mode'], 'citations' => $citations]
            + array_intersect_key($response, array_flip(['answer', 'general', 'clarification']));
    }

    /** @return array Explicit response carrying no private source text. */
    public static function outcome(string $status, string $mode): array {
        return ['status' => $status, 'mode' => $mode, 'citations' => []];
    }
}
