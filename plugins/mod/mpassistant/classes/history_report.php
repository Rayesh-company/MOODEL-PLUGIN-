<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant;

use local_aiquizgen\moodle_plus_files;
use local_aiquizgen\moodle_plus_operations;
use stdClass;

/** Teacher review of one learner's retained, disclosed turns. */
final class history_report {
    /** Enforce group, activity and retention limits before querying questions. */
    public static function read(stdClass $course, int $learner, int $activity, string $thread, int $days, int $page): array {
        global $DB;

        $activities = moodle_plus_operations::history_activities($course, $learner);
        if (!$activities || ($activity && !isset($activities[$activity]))) {
            throw new \moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        $selected = $activity ? [$activities[$activity]] : $activities;
        $activityids = array_map(static fn($cm) => (int)$cm->instance, $selected);
        $instances = $DB->get_records_list('mpassistant', 'id', $activityids);
        $account = $DB->get_record('user', ['id' => $learner, 'deleted' => 0, 'suspended' => 0], '*', MUST_EXIST);

        [$in, $params] = $DB->get_in_or_equal($activityids, SQL_PARAMS_NAMED, 'activity');
        $now = time();
        $params += ['learner' => $learner, 'course' => $course->id, 'since' => $days ? $now - $days * DAYSECS : 0, 'now' => $now];
        $table = conversation_history::TABLE;
        $from = "FROM {{$table}} t JOIN {mpassistant} a ON a.id = t.assistantid
                WHERE a.course = :course AND a.id $in AND t.userid = :learner AND t.reviewnotice = 1
                  AND t.timecreated >= :since AND t.expiresat > :now";
        if ($thread !== '') {
            $from .= ' AND t.thread = :thread';
            $params['thread'] = $thread;
        }
        $count = $DB->count_records_sql("SELECT COUNT(*) $from", $params);
        $pagesize = 20;
        $page = min($page, intdiv(max(0, $count - 1), $pagesize));
        $records = $DB->get_records_sql("SELECT t.* $from ORDER BY t.timecreated DESC, t.id DESC",
            $params, $page * $pagesize, $pagesize);

        $scopes = [];
        $result = [];
        $files = new moodle_plus_files($course);
        foreach ($records as $record) {
            $instance = $instances[$record->assistantid];
            if (!array_key_exists($instance->id, $scopes)) {
                try {
                    // Resolve as this teacher, then intersect native activities with the student's current access.
                    $scopes[$instance->id] = array_filter(assistant::resolve($instance), static fn(array $source) =>
                        !isset($source['cmid']) || $files->can_read_module($source['cmid'], $learner));
                } catch (\Throwable) {
                    $scopes[$instance->id] = [];
                }
            }
            $scope = $scopes[$instance->id];
            $response = $scope ? conversation_history::replay($record, $scope) : null;
            $result[] = ['record' => $record, 'response' => $response, 'scope' => $scope, 'activity' => $instance->name];
        }

        return ['account' => $account, 'activities' => $activities, 'results' => $result, 'count' => $count,
            'page' => $page, 'pagesize' => $pagesize];
    }
}
