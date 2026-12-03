<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\course_knowledge;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
require_capability('local/rayeshcore:release', $context);
$url = new moodle_url('/local/rayeshcore/knowledge.php', ['id' => $courseid]);
$heading = get_string('courseknowledge', 'local_rayeshcore');
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($heading);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$error = null;
if (data_submitted()) {
    require_sesskey();
    try {
        course_knowledge::index($courseid, required_param('publication', PARAM_INT));
        redirect($url, get_string('courseknowledgeindexed', 'local_rayeshcore'), null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $exception) {
        if (!in_array($exception->errorcode, ['processingunavailable', 'processingconflict', 'processinginvalid',
                'sourceunavailable', 'sourcechanged', 'artifactunavailable'], true)) {
            throw $exception;
        }
        $error = $exception->errorcode;
    }
}
$publications = course_knowledge::publications($courseid);

echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
echo html_writer::tag('p', html_writer::link(new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]),
    get_string('pluginname', 'local_rayeshcore')));
if ($error) {
    echo html_writer::tag('p', s(get_string($error, 'local_rayeshcore')),
        ['class' => 'alert alert-danger', 'role' => 'alert', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
}
if (!$publications) {
    echo html_writer::tag('p', s(get_string('courseknowledgeempty', 'local_rayeshcore')));
} else {
    $items = [];
    foreach ($publications as $publication) {
        $name = s(format_string($publication->name, true, ['context' => $context]));
        $action = match ($publication->state) {
            'ready' => s(get_string('courseknowledgeindexed', 'local_rayeshcore')),
            'revoking', 'revoked' => s(get_string('courseknowledgeretired', 'local_rayeshcore')),
            default => $OUTPUT->single_button(new moodle_url($url, ['publication' => $publication->id]),
                get_string('courseknowledgeindex', 'local_rayeshcore'), 'post'),
        };
        $items[] = html_writer::span($name) . ' ' . $action;
    }
    echo html_writer::alist($items);
}
echo $OUTPUT->footer();
