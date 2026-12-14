<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace mod_mpassistant;

use html_writer;
use moodle_url;
use stdClass;

/** Ratings and optional comments attached to the learner's existing conversation turn. */
final class feedback {
    private const LIMIT = 500;

    /** Update a turn that the current viewer can still read in this thread. */
    public static function save(stdClass $instance, array $history, int $turnid, string $choice, string $comment): bool {
        global $DB, $USER;
        if (!in_array($turnid, array_column($history, 'id'), true) || !($values = self::values($choice, $comment))) {
            return false;
        }
        [$rating, $comment] = $values;
        $table = conversation_history::TABLE;
        $now = time();
        $DB->execute("UPDATE {{$table}} SET feedbackrating = ?, feedbackcomment = ?, feedbacktime = ?
                       WHERE id = ? AND assistantid = ? AND userid = ? AND expiresat > ?",
            [$rating, $comment, $rating === null ? null : $now, $turnid, $instance->id, $USER->id, $now]);
        return true;
    }

    /** Validate the same choices and comment limit for live and preview answers. */
    public static function values(string $choice, string $comment): ?array {
        if (!in_array($choice, ['up', 'down', 'clear'], true)) {
            return null;
        }
        $comment = trim($comment);
        if ($choice !== 'clear' && (!mb_check_encoding($comment, 'UTF-8') || \core_text::strlen($comment) > self::LIMIT)) {
            return null;
        }
        $rating = match ($choice) {
            'up' => 1,
            'down' => -1,
            'clear' => null,
        };
        return [$rating, $rating === null || $comment === '' ? null : $comment];
    }

    /** Fetch feedback only, without returning the author's identity or conversation. */
    public static function review(array $access, int $page, int $pagesize): array {
        global $DB;
        require_capability('mod/mpassistant:reviewfeedback', $access['context']);
        $cm = get_fast_modinfo($access['course'])->get_cm($access['cm']->id);
        $instance = $access['instance'];
        $table = conversation_history::TABLE;
        $where = 'assistantid = :assistant AND feedbackrating IS NOT NULL AND expiresat > :now';
        $params = ['assistant' => $instance->id, 'now' => time()];

        if (groups_get_activity_groupmode($cm) == SEPARATEGROUPS
                && !has_capability('moodle/site:accessallgroups', $access['context'])) {
            $groups = groups_get_activity_allowed_groups($cm);
            if (!$groups) {
                return [0, []];
            }
            [$allowed, $groupids] = $DB->get_in_or_equal(array_keys($groups), SQL_PARAMS_NAMED, 'groupid');
            $where .= " AND EXISTS (SELECT 1 FROM {groups_members} gm WHERE gm.userid = t.userid AND gm.groupid $allowed)";
            $params += $groupids;
        }

        $count = $DB->count_records_sql("SELECT COUNT(*) FROM {{$table}} t WHERE $where", $params);
        $rows = $DB->get_records_sql("SELECT id, feedbackrating, feedbackcomment, feedbacktime FROM {{$table}} t
                          WHERE $where ORDER BY feedbacktime DESC, id DESC", $params, $page * $pagesize, $pagesize);
        return [$count, $rows];
    }

    /** Render a native form that also works with JavaScript disabled. */
    public static function form(moodle_url $url, string $thread, array $turn, array $labels, bool $saved): string {
        $id = $turn['id'];
        $rating = $turn['rating'];
        $summary = match ($rating) {
            1 => $labels['feedback'] . ' · ' . $labels['helpful'],
            -1 => $labels['feedback'] . ' · ' . $labels['unhelpful'],
            default => $labels['feedback'],
        };
        $html = html_writer::start_tag('details', ['class' => 'mp-feedback'] + ($saved ? ['open' => 'open'] : []));
        $html .= html_writer::tag('summary', s($summary));
        $html .= html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false), 'class' => 'mt-2']);
        foreach (['turn' => $id, 'thread' => $thread, 'sesskey' => sesskey()] as $name => $value) {
            $html .= html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        if ($saved) {
            $html .= html_writer::div(s($labels['feedbacksaved']), 'small text-success mb-1', ['role' => 'status']);
        }
        $html .= html_writer::label($labels['feedbackcomment'], 'mp-comment-' . $id);
        $html .= html_writer::tag('textarea', s($turn['comment']), ['id' => 'mp-comment-' . $id, 'name' => 'comment',
            'class' => 'form-control', 'dir' => 'auto', 'rows' => 2, 'maxlength' => self::LIMIT]);
        $html .= html_writer::div(s($labels['feedbackprivacy']), 'small text-muted');
        $html .= html_writer::start_div('mp-feedback-actions');
        foreach (['up' => $labels['helpful'], 'down' => $labels['unhelpful']] as $choice => $label) {
            $class = ($choice === 'up' && $rating === 1) || ($choice === 'down' && $rating === -1)
                ? 'btn-primary' : 'btn-outline-secondary';
            $html .= html_writer::tag('button', s($label),
                ['type' => 'submit', 'name' => 'choice', 'value' => $choice, 'class' => 'btn btn-sm ' . $class]);
        }
        if ($rating !== null) {
            $html .= html_writer::tag('button', s($labels['feedbackclear']), ['type' => 'submit', 'name' => 'choice',
                'value' => 'clear', 'class' => 'btn btn-sm btn-link']);
        }
        return $html . html_writer::end_div() . html_writer::end_tag('form') . html_writer::end_tag('details');
    }
}
