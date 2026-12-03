<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

use mod_rayeshassistant\activity;
use mod_rayeshassistant\conversation_history;

/** Declare the native capabilities supported by the Assistant. */
function rayeshassistant_supports(string $feature): mixed {
    return match ($feature) {
        FEATURE_MOD_INTRO, FEATURE_SHOW_DESCRIPTION, FEATURE_GROUPS, FEATURE_BACKUP_MOODLE2 => true,
        FEATURE_MOD_PURPOSE => MOD_PURPOSE_COMMUNICATION,
        default => null,
    };
}

/** Add a course-scoped instance and its approved source selection atomically. */
function rayeshassistant_add_instance(stdClass $data, ?moodleform_mod $mform = null): int {
    global $DB;

    activity::require_configuration((int) $data->course);
    $settings = activity::normalize((int) $data->course, (array) $data);
    $transaction = $DB->start_delegated_transaction();
    $now = time();
    $id = $DB->insert_record('rayeshassistant', (object) [
        'course' => $data->course, 'name' => $settings['name'], 'intro' => $data->intro ?? '',
        'introformat' => $data->introformat ?? FORMAT_PLAIN, 'mode' => $settings['mode'],
        'retentiondays' => $settings['retentiondays'], 'timecreated' => $now, 'timemodified' => $now,
    ]);
    foreach ($settings['sourceids'] as $publicationid) {
        $DB->insert_record('rayeshassistant_source', (object) ['assistantid' => $id, 'publicationid' => $publicationid]);
    }
    $transaction->allow_commit();
    return (int) $id;
}

/** Update only the exact existing native instance, preserving its course and identity. */
function rayeshassistant_update_instance(stdClass $data, ?moodleform_mod $mform = null): bool {
    global $DB;

    $cm = get_coursemodule_from_id('rayeshassistant', $data->coursemodule, $data->course, false, MUST_EXIST);
    $instance = $DB->get_record('rayeshassistant', ['id' => $cm->instance, 'course' => $cm->course], '*', MUST_EXIST);
    if ($cm->deletioninprogress || (int) $data->instance !== (int) $instance->id) {
        throw new moodle_exception('activityunavailable', 'mod_rayeshassistant');
    }
    activity::require_configuration((int) $cm->course, context_module::instance($cm->id));
    $settings = activity::normalize((int) $cm->course, (array) $data);
    return conversation_history::with_retention_lock((int) $instance->id, static function () use ($DB, $cm, $data, $settings): bool {
        $instance = $DB->get_record('rayeshassistant', ['id' => $cm->instance, 'course' => $cm->course], '*', MUST_EXIST);
        $transaction = $DB->start_delegated_transaction();
        $DB->update_record('rayeshassistant', (object) [
            'id' => $instance->id, 'name' => $settings['name'], 'intro' => $data->intro ?? $instance->intro,
            'introformat' => $data->introformat ?? $instance->introformat, 'mode' => $settings['mode'],
            'retentiondays' => $settings['retentiondays'], 'timemodified' => time(),
        ]);
        $retention = $settings['retentiondays'];
        if (!$retention) {
            $DB->delete_records('rayeshassistant_turn', ['assistantid' => $instance->id]);
        } else if ($retention < (int) $instance->retentiondays) {
            $DB->delete_records_select('rayeshassistant_turn', 'assistantid = ? AND timecreated <= ?',
                [$instance->id, time() - $retention * DAYSECS]);
        }
        $DB->delete_records('rayeshassistant_source', ['assistantid' => $instance->id]);
        foreach ($settings['sourceids'] as $publicationid) {
            $DB->insert_record('rayeshassistant_source', (object) ['assistantid' => $instance->id, 'publicationid' => $publicationid]);
        }
        $transaction->allow_commit();
        return true;
    });
}

/** Delete this module's settings and scope through the native delete lifecycle. */
function rayeshassistant_delete_instance(int $id): bool {
    global $DB;

    return conversation_history::with_retention_lock($id, static function () use ($DB, $id): bool {
        if (!$DB->record_exists('rayeshassistant', ['id' => $id])) {
            return false;
        }
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('rayeshassistant_source', ['assistantid' => $id]);
        $DB->delete_records('rayeshassistant_turn', ['assistantid' => $id]);
        $DB->delete_records(\mod_rayeshassistant\restore_scope::TABLE, ['assistantid' => $id]);
        $DB->delete_records('rayeshassistant', ['id' => $id]);
        $transaction->allow_commit();
        return true;
    });
}
