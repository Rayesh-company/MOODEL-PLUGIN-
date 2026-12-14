<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\operator_reports;
use local_rayeshcore\processing_client;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/adminlib.php');

$courseid = optional_param('course', 0, PARAM_INT);
admin_externalpage_setup('local_rayeshcore_operations', '', ['course' => $courseid]);
$url = new moodle_url('/local/rayeshcore/operations.php');
$local = operator_reports::local_health($courseid > 0 ? $courseid : 0);
$processing = null;
try {
    $processing = processing_client::operations($courseid);
} catch (moodle_exception) {
    // The local snapshot is still useful if the remote service is unavailable.
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('operations', 'local_rayeshcore'));
echo html_writer::tag('form',
    html_writer::tag('label', get_string('operationscoursefilter', 'local_rayeshcore'), ['for' => 'reportcourse']) . ' ' .
    html_writer::empty_tag('input', ['id' => 'reportcourse', 'name' => 'course', 'type' => 'number', 'min' => 1,
        'value' => $courseid > 0 ? $courseid : '']) . ' ' .
    html_writer::tag('button', get_string('filter'), ['type' => 'submit', 'class' => 'btn btn-secondary']),
    ['method' => 'get', 'action' => $url->out_omit_querystring(), 'class' => 'mb-3'],
);

echo html_writer::tag('p', s(get_string('operationsunresolvedjobs', 'local_rayeshcore', $local['unresolvedjobs'])));

if ($local['erasure'] !== null) {
    echo $OUTPUT->heading(get_string('processing_erasure_task', 'local_rayeshcore'), 3);
    echo html_writer::tag('p', s(get_string('processing_erasure_totals', 'local_rayeshcore', (object) $local['erasure'])));
}

echo $OUTPUT->heading(get_string('operationsprocessing', 'local_rayeshcore'), 3);
if (!$processing) {
    echo $OUTPUT->notification(get_string('processingunavailable', 'local_rayeshcore'), \core\output\notification::NOTIFY_WARNING);
} else {
    echo html_writer::tag('p', s(get_string('operationswindow', 'local_rayeshcore')));
    $table = new html_table();
    $table->head = [get_string('operationsmeasure', 'local_rayeshcore')];
    foreach ($processing['workloads'] as $workload) {
        $pool = $workload['workload'];
        $state = in_array($pool, $processing['enabledWorkloads'], true) ? 'operationsenabled' : 'operationsdisabled';
        $table->head[] = s(get_string('operationspool_' . $pool, 'local_rayeshcore') . ' · ' . get_string($state, 'local_rayeshcore'));
    }
    foreach (operator_reports::MEASURES as $field) {
        $values = array_map(static fn(array $workload): string => s((string) $workload[$field]), $processing['workloads']);
        $table->data[] = [get_string('operationsmeasure_' . strtolower($field), 'local_rayeshcore'), ...$values];
    }
    echo html_writer::table($table);
    echo $OUTPUT->heading(get_string('operationsbackendfailures', 'local_rayeshcore'), 3);
    if ($processing['failures']) {
        $table = new html_table();
        $table->head = array_map(static fn(string $label): string => get_string($label, 'local_rayeshcore'),
            ['operationsbackendid', 'operationscourse', 'operationspool', 'operationsattempt', 'operationsoutcome']);
        foreach ($processing['failures'] as $failure) {
            $table->data[] = [s($failure['jobId']), s($failure['courseId']),
                s(get_string('operationspool_' . $failure['workload'], 'local_rayeshcore')),
                s((string) $failure['attempt']), s($failure['code'])];
        }
        echo html_writer::table($table);
    } else {
        echo html_writer::tag('p', get_string('operationsnone', 'local_rayeshcore'));
    }
}

foreach (['states' => 'operationslocaljobs', 'publications' => 'operationspublications'] as $section => $label) {
    echo $OUTPUT->heading(get_string($label, 'local_rayeshcore'), 3);
    if (!$local[$section]) {
        echo html_writer::tag('p', get_string('operationsnone', 'local_rayeshcore'));
        continue;
    }
    $table = new html_table();
    $table->head = [get_string('operationsoutcome', 'local_rayeshcore'), get_string('operationstotal', 'local_rayeshcore')];
    foreach ($local[$section] as $entry) {
        $table->data[] = [s($entry->state ?? $entry->status), s((string) $entry->total)];
    }
    echo html_writer::table($table);
}

echo $OUTPUT->heading(get_string('operationslocalfailures', 'local_rayeshcore'), 3);
if ($local['failures']) {
    $table = new html_table();
    $table->head = array_map(static fn(string $label): string => get_string($label, 'local_rayeshcore'),
        ['operationsmoodleid', 'operationsbackendid', 'operationscourse', 'operationsdispatchtries', 'operationsoutcome']);
    foreach ($local['failures'] as $failure) {
        $table->data[] = [s((string) $failure->id), s($failure->backendid ?? '—'), s((string) $failure->courseid),
            s((string) $failure->dispatchtries), s($failure->state)];
    }
    echo html_writer::table($table);
} else {
    echo html_writer::tag('p', get_string('operationsnone', 'local_rayeshcore'));
}
echo $OUTPUT->footer();
