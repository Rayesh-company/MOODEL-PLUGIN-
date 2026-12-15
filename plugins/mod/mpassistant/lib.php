<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

use mod_mpassistant\activity;
use mod_mpassistant\assistant;

function mpassistant_supports(string $feature): mixed {
    return match ($feature) {
        FEATURE_MOD_INTRO, FEATURE_SHOW_DESCRIPTION, FEATURE_GROUPS => true,
        FEATURE_MOD_PURPOSE => MOD_PURPOSE_COMMUNICATION,
        default => null,
    };
}

function mpassistant_record(stdClass $data): stdClass {
    $available = assistant::catalog($data->course, $data->mpbook);
    $selected = [];
    foreach ($available as $key => $row) {
        $token = hash('sha256', $key . ':' . $row['revision']);
        if (empty($data->selected[$token])) {
            continue;
        }
        $row['reading'] = $row['kind'] !== 'source' && !empty($data->reading[$token]);
        $row['excerpt'] = !empty($data->excerpt[$token]);
        if ($row['kind'] === 'pdf' && !empty($data->reviewed[$token])) {
            $row['reviewed'] = assistant::reviewed_passages($data->reviewed[$token]);
        }
        $selected[] = $row;
    }
    if (!$selected || count($selected) > 8 || count($selected) !== count(array_filter($data->selected ?? []))) {
        throw new moodle_exception('selection', 'mod_mpassistant');
    }
    $settings = ['notebook' => $data->mpbook, 'sources' => $selected, 'welcome' => $data->welcome,
        'instructions' => $data->instructions, 'language' => $data->uilanguage, 'suggestions' => $data->suggestions,
        'answerpolicy' => ($data->answerpolicy ?? '') === 'adaptive' ? 'adaptive' : 'source_only',
        'limit' => max(0, (int)($data->messagelimit ?? 0))];
    return (object)['course' => $data->course, 'name' => $data->name, 'intro' => $data->intro ?? '',
        'introformat' => $data->introformat ?? FORMAT_HTML, 'retentiondays' => 30, 'timemodified' => time(),
        'restrictactivequiz' => (int)!empty($data->restrictactivequiz),
        'settingsjson' => json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)];
}

function mpassistant_add_instance(stdClass $data, ?moodleform_mod $mform = null): int {
    global $DB;
    activity::require_configuration((int)$data->course);
    $record = mpassistant_record($data);
    $record->timecreated = time();
    return $DB->insert_record('mpassistant', $record);
}

function mpassistant_update_instance(stdClass $data, ?moodleform_mod $mform = null): bool {
    global $DB;
    $cm = get_coursemodule_from_instance('mpassistant', $data->instance, $data->course, false, MUST_EXIST);
    activity::require_configuration((int)$data->course, context_module::instance($cm->id));
    $record = mpassistant_record($data);
    $record->id = $cm->instance;
    $latch = 'suspended_' . $cm->instance;
    if (get_config('mod_mpassistant', $latch) && empty($data->reactivate)) {
        throw new moodle_exception('reactivate', 'mod_mpassistant');
    }
    $saved = $DB->update_record('mpassistant', $record);
    if ($saved && !empty($data->reactivate)) {
        unset_config($latch, 'mod_mpassistant');
    }
    return $saved;
}

function mpassistant_delete_instance(int $id): bool {
    global $DB;
    unset_config('suspended_' . $id, 'mod_mpassistant');
    $DB->delete_records('mpassistant_turn', ['assistantid' => $id]);
    $DB->delete_records('mpassistant_usage', ['assistantid' => $id]);
    return $DB->delete_records('mpassistant', ['id' => $id]);
}
