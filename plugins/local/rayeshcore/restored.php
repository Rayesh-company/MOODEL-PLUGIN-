<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\restore_links;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
$url = new moodle_url('/local/rayeshcore/restored.php', ['id' => $courseid]);
$title = get_string('restoredlinks', 'local_rayeshcore');
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

if (data_submitted()) {
    require_sesskey();
    $source = restore_links::register_source($courseid, required_param('mapping', PARAM_INT));
    redirect($url, get_string('sourceregistered', 'local_rayeshcore', $source->id), null,
        \core\output\notification::NOTIFY_SUCCESS);
}
$records = restore_links::list_for_course($courseid);
echo $OUTPUT->header();
echo $OUTPUT->heading($title);
if (!$records) {
    echo $OUTPUT->notification(get_string('restoredlinksempty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
} else {
    $table = new html_table();
    $table->head = [get_string('restoreditem', 'local_rayeshcore'), get_string('sourcelifecyclestate', 'local_rayeshcore')];
    foreach ($records as $record) {
        $label = s(get_string('restored_' . $record->kind, 'local_rayeshcore', $record->id));
        $state = s(get_string('restored_' . $record->status, 'local_rayeshcore'));
        if ($record->status === 'mapped' && $record->kind === 'publication' && $record->cmid) {
            $label = html_writer::link(new moodle_url('/mod/quiz/view.php', ['id' => $record->cmid]), $label);
        } else if ($record->status === 'pending' && $record->kind === 'transcript') {
            $label = html_writer::link(new moodle_url('/mod/resource/view.php', ['id' => $record->cmid]), $label);
            $state = s(get_string('restored_transcriptpending', 'local_rayeshcore'));
        } else if (in_array($record->status, ['pending', 'unresolved'], true) && $record->kind === 'source' && $record->cmid) {
            $cm = get_fast_modinfo($course)->get_cms()[$record->cmid] ?? null;
            if ($cm && $cm->modname === 'resource' && $cm->uservisible
                    && has_all_capabilities(['mod/resource:view', 'local/rayeshcore:ingestsource'], $cm->context)) {
                $state .= ' ' . $OUTPUT->single_button(new moodle_url($url, ['mapping' => $record->id]),
                    get_string('restoredreauthorize', 'local_rayeshcore'), 'post');
            }
        }
        $table->data[] = [$label, $state];
    }
    echo html_writer::table($table);
}
echo $OUTPUT->footer();
