<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant;

use moodle_exception;

/** Rehearse a published selection against a learner's permissions in the teacher's own session. */
final class preview {
    private function __construct(public readonly string $token, public readonly int $learnerid) {
    }

    public static function require_teacher(array $access): void {
        if (\core\session\manager::is_loggedinas()) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        activity::require_configuration($access['course']->id, $access['context']);
        require_capability('moodle/course:viewparticipants', $access['context']->get_course_context());
    }

    /** Null means the roster is not group-restricted. An empty list means no group is accessible. */
    private static function groups(array $access): ?array {
        $cm = get_fast_modinfo($access['course'])->get_cm($access['cm']->id);
        if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS
                || has_capability('moodle/site:accessallgroups', $access['context'])) {
            return null;
        }
        return array_keys(groups_get_activity_allowed_groups($cm));
    }

    /** Recheck a single learner on each preview request using current enrolment and group membership. */
    private static function eligible(array $access, int $learnerid): bool {
        global $DB;

        $context = $access['context'];
        if ($learnerid <= 0 || !is_enrolled($context, $learnerid, 'mod/mpassistant:view', true)
                || activity::is_staff($context, $learnerid)
                || !$DB->record_exists('user', ['id' => $learnerid, 'deleted' => 0, 'suspended' => 0])) {
            return false;
        }
        $groups = self::groups($access);
        return $groups === null || (bool)array_intersect($groups, array_keys(groups_get_all_groups($access['course']->id, $learnerid)));
    }

    /** Return the names the editing teacher can choose for a rehearsal. */
    public static function learners(array $access): array {
        $groups = self::groups($access);
        if ($groups === []) {
            return [];
        }
        $context = $access['context'];
        $fields = 'u.id, u.suspended, u.firstname, u.lastname, u.firstnamephonetic, u.lastnamephonetic, '
            . 'u.middlename, u.alternatename';
        $candidates = get_enrolled_users($context, 'mod/mpassistant:view', $groups ?? 0, $fields, '', 0, 0, true);
        $learners = [];
        foreach ($candidates as $user) {
            if (!$user->suspended && !activity::is_staff($context, $user->id)) {
                $learners[$user->id] = fullname($user);
            }
        }
        natcasesort($learners);
        return $learners;
    }

    public static function start(array $access, int $learnerid): self {
        global $SESSION, $USER;

        self::require_teacher($access);
        if (!self::eligible($access, $learnerid)) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        $token = bin2hex(random_bytes(16));
        $SESSION->mpassistant_preview = [
            'token' => $token, 'teacher' => $USER->id, 'learner' => $learnerid, 'cmid' => $access['cm']->id,
            'sequence' => 0, 'day' => 0, 'questions' => 0, 'threads' => [],
        ];
        return new self($token, $learnerid);
    }

    public static function load(array $access, string $token): self {
        global $SESSION, $USER;

        self::require_teacher($access);
        $state = $SESSION->mpassistant_preview ?? [];
        if ($token === '' || ($state['token'] ?? '') !== $token || $state['teacher'] != $USER->id
                || $state['cmid'] != $access['cm']->id || !self::eligible($access, $state['learner'])) {
            throw new moodle_exception('activityunavailable', 'mod_mpassistant');
        }
        return new self($token, $state['learner']);
    }

    /** Bypass just the Assistant's own hidden flag so that a draft can be rehearsed before publication. */
    public function can_access(array $access): bool {
        if (!$access['course']->visible && !has_capability('moodle/course:viewhiddencourses',
                $access['context']->get_course_context(), $this->learnerid)) {
            return false;
        }
        $cm = get_fast_modinfo($access['course'], $this->learnerid)->get_cm($access['cm']->id);
        if ($cm->visible) {
            return $cm->uservisible;
        }
        return !$cm->deletioninprogress && !$cm->is_user_access_restricted_by_capability()
            && ($cm->available || has_capability('moodle/course:ignoreavailabilityrestrictions', $cm->context, $this->learnerid));
    }

    public function recent(array $scope): array {
        global $SESSION;

        $recent = [];
        foreach (array_reverse($SESSION->mpassistant_preview['threads'], true) as $thread => $rows) {
            foreach ($rows as $row) {
                if ($turn = conversation_history::format_turn($row, $scope)) {
                    $recent[$thread][] = $turn;
                }
            }
        }
        return $recent;
    }

    public function limited(int $limit, int $day): bool {
        global $SESSION;

        $state = $SESSION->mpassistant_preview;
        return $limit > 0 && $state['day'] === $day && $state['questions'] >= $limit;
    }

    public function remember(string $thread, string $question, array $response, array $scope, int $day): void {
        global $SESSION;

        $state = &$SESSION->mpassistant_preview;
        if ($state['day'] !== $day) {
            $state['day'] = $day;
            $state['questions'] = 0;
        }
        $state['questions']++;
        $row = conversation_history::record($question, $response, $scope);
        $row->id = ++$state['sequence'];
        $rows = $state['threads'][$thread] ?? [];
        unset($state['threads'][$thread]);
        $rows[] = $row;
        $state['threads'][$thread] = array_slice($rows, -30);
        $state['threads'] = array_slice($state['threads'], -5, null, true);
    }

    public function save_feedback(string $thread, int $turnid, string $choice, string $comment): bool {
        global $SESSION;

        $values = feedback::values($choice, $comment);
        if (!$values) {
            return false;
        }
        foreach ($SESSION->mpassistant_preview['threads'][$thread] ?? [] as $row) {
            if ($row->id === $turnid) {
                [$row->feedbackrating, $row->feedbackcomment] = $values;
                return true;
            }
        }
        return false;
    }
}
