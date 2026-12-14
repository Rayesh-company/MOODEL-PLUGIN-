<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen;

/** Moodle activity and usage totals for the current reporting window. */
final class moodle_plus_operations {
    private const USAGE = 'mpassistant_usage';
    public const WINDOWS = [7, 30, 90, 365];
    private const QUESTION_METRICS = ['questions', 'grounded', 'abstained', 'unfinished', 'inputtokens', 'outputtokens', 'incomplete'];

    public static function can_view_course(\context_course $context): bool {
        return moodle_plus_access::is_enabled_for((int)$context->instanceid)
            && moodle_plus_access::is_operator($context)
            && has_capability('local/aiquizgen:generate', $context);
    }

    public static function assistant_ready(): bool {
        global $DB;
        return class_exists(\mod_mpassistant\usage::class) && $DB->get_manager()->table_exists(self::USAGE);
    }

    /** Native logstore may be disabled or have a shorter reporting window. */
    public static function has_view_log(): bool {
        return isset(get_log_manager()->get_readers()['logstore_standard']);
    }

    /** Read the native Moodle event counts. Module-scoped rows can be intersected with the current learner roster. */
    private static function engagement(int $course, int $since, int $until, ?int $activity = null): array {
        global $DB;
        $params = ['course' => $course, 'since' => $since, 'until' => $until, 'contextlevel' => CONTEXT_MODULE];
        $scope = '';
        $byuser = '';
        $key = 'MIN(id) AS rowkey';
        if ($activity !== null) {
            $scope = ' AND contextinstanceid = :activity';
            $params['activity'] = $activity;
            $byuser = 'GROUP BY userid';
            $key = 'userid';
        }
        return $DB->get_records_sql("SELECT $key,
                   COUNT(CASE WHEN target = 'course_module' AND action = 'viewed' THEN 1 END) AS activityviews,
                   COUNT(CASE WHEN target = 'citation' AND action = 'previewed' THEN 1 END) AS citationpreviews,
                   COUNT(CASE WHEN target = 'citation_original' AND action = 'opened' THEN 1 END) AS sourceopens
              FROM {logstore_standard_log}
             WHERE courseid = :course AND contextlevel = :contextlevel AND component = 'mod_mpassistant'
               AND timecreated >= :since AND timecreated < :until
               AND ((target = 'course_module' AND action = 'viewed')
                    OR (target = 'citation' AND action = 'previewed')
                    OR (target = 'citation_original' AND action = 'opened')) $scope $byuser", $params);
    }

    private static function usage_totals(string $where, array $params, ?string $by = null): array {
        global $DB;
        $table = self::USAGE;
        $select = $by === 'userid' ? 'userid,' : 'MIN(id) AS rowkey,';
        $group = $by === 'userid' ? 'GROUP BY userid' : '';
        return $DB->get_records_sql("SELECT $select COUNT(*) AS questions,
                COUNT(DISTINCT CASE WHEN ispreview = 0 THEN userid ELSE NULL END) AS askers,
                SUM(CASE WHEN ispreview = 1 THEN 1 ELSE 0 END) AS previews,
                SUM(CASE WHEN status = 'grounded' THEN 1 ELSE 0 END) AS grounded,
                SUM(CASE WHEN status = 'abstain' THEN 1 ELSE 0 END) AS abstained,
                SUM(CASE WHEN status IN ('failed', 'withheld', 'pending') THEN 1 ELSE 0 END) AS unfinished,
                SUM(inputtokens) AS inputtokens, SUM(outputtokens) AS outputtokens,
                SUM(CASE WHEN unknowncalls IS NULL OR unknowncalls > 0 THEN 1 ELSE 0 END) AS incomplete,
                MAX(timecreated) AS lastquestion
                FROM {{$table}} WHERE $where $group", $params);
    }

    public static function empty_usage(): array {
        return ['questions' => 0, 'askers' => 0, 'previews' => 0, 'grounded' => 0, 'abstained' => 0, 'unfinished' => 0,
            'inputtokens' => null, 'outputtokens' => null, 'incomplete' => 0];
    }

    /** Site totals reuse the separate native records. Publication and creation are independent counts. */
    public static function site_course(int $course, int $since, int $until): array {
        global $DB;

        self::require_site_course($course);

        $counters = [
            'legacyquizzes' => ['local_aiquizgen_sessions', 'timecreated'],
            'quizdrafts' => ['local_aiquizgen_mpquiz', 'timecreated'],
            'quizzesreleased' => ['local_aiquizgen_mpquiz', 'released'],
            'transformations' => ['local_aiquizgen_mpoutput', 'timecreated'],
            'outputsreleased' => ['local_aiquizgen_mpexport', 'timereleased'],
        ];
        $params = ['course' => $course, 'since' => $since, 'until' => $until];
        $totals = [];
        foreach ($counters as $metric => [$table, $date]) {
            $totals[$metric] = $DB->count_records_select($table, "courseid = :course AND $date >= :since AND $date < :until", $params);
        }
        $assistant = self::empty_usage();
        if (self::assistant_ready()) {
            $rows = self::usage_totals('courseid = :course AND timecreated >= :since AND timecreated < :until', $params);
            foreach ($assistant as $metric => $empty) {
                $assistant[$metric] = reset($rows)->$metric ?? $empty;
            }
        }
        $engagement = ['citationpreviews' => null, 'sourceopens' => null];
        if (self::has_view_log()) {
            $counts = self::engagement($course, $since, $until);
            foreach ($engagement as $metric => $empty) {
                $engagement[$metric] = (int)(reset($counts)->$metric ?? 0);
            }
        }
        return $totals + $assistant + $engagement;
    }

    /** Attribute only operations which already record a Moodle actor. */
    public static function site_actors(int $course, int $since, int $until): array {
        global $DB;
        self::require_site_course($course);
        $params = ['course' => $course, 'since' => $since, 'until' => $until];
        $filter = 'courseid = :course AND timecreated >= :since AND timecreated < :until';
        $legacy = $DB->get_records_sql("SELECT userid, COUNT(*) AS legacyquizzes
            FROM {local_aiquizgen_sessions} WHERE $filter GROUP BY userid", $params);
        $preview = self::assistant_ready() ? self::usage_totals($filter . ' AND ispreview = 1', $params, 'userid') : [];
        $actors = $legacy + $preview;
        if (!$actors) {
            return [];
        }
        $users = $DB->get_records_list('user', 'id', array_keys($actors), '',
            'id, firstname, lastname, firstnamephonetic, lastnamephonetic, middlename, alternatename, deleted');
        $results = [];
        foreach ($actors as $userid => $actor) {
            $user = $users[$userid] ?? null;
            $results[] = [
                'actor' => $user && !$user->deleted ? fullname($user) : '#' . (int)$userid,
                'legacyquizzes' => (int)($legacy[$userid]->legacyquizzes ?? 0),
                'previews' => (int)($preview[$userid]->previews ?? 0),
                'inputtokens' => $preview[$userid]->inputtokens ?? null,
                'outputtokens' => $preview[$userid]->outputtokens ?? null,
                'incomplete' => (int)($preview[$userid]->incomplete ?? 0),
            ];
        }
        return $results;
    }

    private static function require_site_course(int $course): void {
        if (!is_siteadmin() || \core\session\manager::is_loggedinas() || !moodle_plus_access::is_enabled_for($course)) {
            throw new \moodle_exception('moodleplusaccessdenied', 'local_aiquizgen');
        }
    }

    /** Only the teacher's own visible assistants can be selected. */
    public static function assistants(\stdClass $course): array {
        if (!self::can_view_course(\context_course::instance($course->id))) {
            throw new \moodle_exception('moodleplusaccessdenied', 'local_aiquizgen');
        }
        if (!self::assistant_ready()) {
            return [];
        }
        $allowed = array_filter(get_fast_modinfo($course)->get_instances_of('mpassistant'), static fn($cm) =>
            $cm->uservisible && !$cm->deletioninprogress && has_capability('mod/mpassistant:reviewfeedback', $cm->context));
        $indexed = [];
        foreach ($allowed as $cm) {
            $indexed[$cm->id] = $cm;
        }
        return $indexed;
    }

    /** Scope personal history to visible course activities and this teacher's current learner roster. */
    public static function history_activities(\stdClass $course, int $learner, int $activity = 0): array {
        if (\core\session\manager::is_loggedinas()) {
            return [];
        }
        return array_filter(self::assistants($course), static function(\cm_info $cm) use ($learner, $activity): bool {
            return (!$activity || $cm->id === $activity)
                && has_capability('mod/mpassistant:reviewconversations', $cm->context)
                && isset(self::eligible($cm, false)[$learner]);
        });
    }

    /** Get the current active learner roster visible to this editor for one assistant. */
    private static function eligible(\cm_info $cm, bool $withlearners): array {
        $modinfo = get_fast_modinfo($cm->course);
        $section = $modinfo->get_section_info($cm->sectionnum);
        if (!$modinfo->get_course()->visible || !$cm->visible || !$section->visible) {
            return [];
        }
        $groups = 0;
        if (groups_get_activity_groupmode($cm) == SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', $cm->context)) {
            $groups = array_keys(groups_get_activity_allowed_groups($cm));
            if (!$groups) {
                return [];
            }
        }
        $fields = 'u.id, u.suspended';
        if ($withlearners) {
            $fields .= ', u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, u.middlename, u.alternatename';
        }
        $users = get_enrolled_users($cm->context, 'mod/mpassistant:view', $groups, $fields, '', 0, 0, true);
        $users = array_filter($users, static fn($user) => !$user->suspended);
        $users = (new \core_availability\info_module($cm))->filter_user_list($users);
        $users = (new \core_availability\info_section($section))->filter_user_list($users);
        $staff = get_enrolled_users($cm->context, 'mod/mpassistant:configure', 0, 'u.id', '', 0, 0, true)
            + get_enrolled_users($cm->context, 'mod/quiz:grade', 0, 'u.id', '', 0, 0, true);
        $learners = array_diff_key($users, $staff);
        if (!empty($cm->availability) || !empty($section->availability)) {
            // The roster filters omit conditions such as availability dates.
            foreach (array_keys($learners) as $userid) {
                if (!get_fast_modinfo($cm->course, $userid)->get_cm($cm->id)->uservisible) {
                    unset($learners[$userid]);
                }
            }
        }
        return $learners;
    }

    /** Intersect existing operational metadata with current, group-scoped account access. */
    public static function teacher_course(\stdClass $course, int $activity, int $since, int $until, bool $withlearners = false): array {
        global $DB;
        $assistants = self::assistants($course);
        if ($activity) {
            if (!isset($assistants[$activity])) {
                throw new \moodle_exception('moodleplusaccessdenied', 'local_aiquizgen');
            }
            $assistants = [$activity => $assistants[$activity]];
        }

        $hasviews = self::has_view_log();
        $eligible = $viewers = $askers = [];
        $totals = self::empty_usage();
        $totals['citationpreviews'] = $totals['sourceopens'] = $hasviews ? 0 : null;
        $learnerusage = [];
        $reviewable = [];
        foreach ($assistants as $cm) {
            $roster = self::eligible($cm, $withlearners);
            if (!$roster) {
                continue;
            }
            $eligible += $roster;
            if ($withlearners && !\core\session\manager::is_loggedinas()
                    && has_capability('mod/mpassistant:reviewconversations', $cm->context)) {
                $reviewable += $roster;
            }
            $params = ['course' => $course->id, 'activity' => $cm->id, 'since' => $since, 'until' => $until];
            $usage = self::usage_totals('courseid = :course AND cmid = :activity AND ispreview = 0
                AND timecreated >= :since AND timecreated < :until', $params, 'userid');
            $learners = array_intersect_key($usage, $roster);
            $askers += $learners;
            foreach ($learners as $userid => $row) {
                foreach (self::QUESTION_METRICS as $metric) {
                    if ($row->$metric !== null) {
                        $value = (int)$row->$metric;
                        $totals[$metric] = ($totals[$metric] ?? 0) + $value;
                        if ($withlearners) {
                            $learnerusage[$userid][$metric] = ($learnerusage[$userid][$metric] ?? 0) + $value;
                        }
                    }
                }
                if ($withlearners) {
                    $learnerusage[$userid]['lastquestion'] = max((int)$row->lastquestion, $learnerusage[$userid]['lastquestion'] ?? 0);
                }
            }
            if ($hasviews) {
                $events = array_intersect_key(self::engagement($course->id, $since, $until, $cm->id), $roster);
                foreach ($events as $userid => $row) {
                    if ($row->activityviews) {
                        $viewers[$userid] = true;
                    }
                    foreach (['citationpreviews', 'sourceopens'] as $metric) {
                        $totals[$metric] += (int)$row->$metric;
                        if ($withlearners) {
                            $learnerusage[$userid][$metric] = ($learnerusage[$userid][$metric] ?? 0) + (int)$row->$metric;
                        }
                    }
                }
            }
        }
        $totals['askers'] = count($askers);
        $report = ['eligible' => count($eligible), 'viewers' => $hasviews ? count($viewers) : null] + $totals;
        if ($withlearners) {
            $report['learners'] = self::learner_rows($eligible, $learnerusage, $viewers, $hasviews, $reviewable);
        }
        return $report;
    }

    /** Combine each eligible user's records across the authorized assistants, including zero activity. */
    private static function learner_rows(array $eligible, array $usage, array $viewers, bool $hasviews, array $reviewable): array {
        $result = [];
        foreach ($eligible as $userid => $account) {
            $metrics = $usage[$userid] ?? [];
            $asked = !empty($metrics['questions']);
            $result[$userid] = (object)($metrics + [
                'id' => (int)$userid,
                'name' => fullname($account),
                'reviewable' => isset($reviewable[$userid]),
                'viewed' => $hasviews ? isset($viewers[$userid]) : null,
                'citationpreviews' => $hasviews ? 0 : null,
                'sourceopens' => $hasviews ? 0 : null,
                'lastquestion' => null,
                // Zero questions contribute zero tokens. A dispatched request can have unmeasured usage.
                'inputtokens' => $asked ? null : 0,
                'outputtokens' => $asked ? null : 0,
            ] + self::empty_usage());
        }
        \core_collator::asort_objects_by_property($result, 'name');
        return $result;
    }
}
