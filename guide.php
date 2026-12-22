<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License v3 or later.

use local_aiquizgen\guide;
use local_aiquizgen\moodle_plus_access;
use local_aiquizgen\moodle_plus_quizzes;

require_once(__DIR__ . '/../../config.php');
$id = required_param('id', PARAM_INT);
header('Cache-Control: private, no-store');
if (!moodle_plus_access::is_enabled_for($id)) {
    http_response_code(404);
    exit;
}
if (optional_param('key', 0, PARAM_BOOL)) {
    require_login(null, false, null, false, true);
    if (!is_siteadmin() && !moodle_plus_access::is_operator(context_course::instance($id))) {
        http_response_code(403);
        exit;
    }
    header('Content-Type: application/json');
    echo json_encode(['account' => guide::account()]);
    exit;
}
$course = get_course($id);
require_login($course, false);
$context = context_course::instance($id);
if (isguestuser() || (!is_enrolled($context, $USER, '', true) && !is_siteadmin())) {
    throw new moodle_exception('moodleplusaccessdenied', 'local_aiquizgen');
}
$PAGE->set_url('/local/aiquizgen/guide.php', ['id' => $id]);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(guide::label());
$PAGE->set_heading(format_string($course->fullname));
echo $OUTPUT->header();
echo $OUTPUT->heading(guide::label());
$mode = is_siteadmin() && !\core\session\manager::is_loggedinas() ? 'admin' :
    (\local_aiquizgen\moodle_plus_access::is_operator(context_course::instance($id)) ? 'teacher' : 'student');
echo guide::script($mode);
echo html_writer::div('', '', ['id' => 'mp-guide-home']);
echo $OUTPUT->heading(get_string('activities'), 3);
$pages = $DB->get_fieldset_select('local_aiquizgen_mpexport', 'cmid', 'courseid = ? AND timereleased > 0', [$id]);
$quizzes = $DB->get_fieldset_select(moodle_plus_quizzes::TABLE, 'cmid', 'courseid = ? AND released > 0', [$id]);
foreach (get_fast_modinfo($course)->get_cms() as $cm) {
    if (!$cm->is_visible_on_course_page() || !$cm->uservisible || !$cm->url) {
        continue;
    }
    if ($cm->modname === 'mpassistant' || ($cm->modname === 'page' && in_array($cm->id, $pages))
            || ($cm->modname === 'quiz' && in_array($cm->id, $quizzes))) {
        echo html_writer::div(html_writer::link($cm->url, $cm->get_formatted_name()), 'mb-2');
    }
}
echo html_writer::link(new moodle_url('/course/view.php', ['id' => $id]), get_string('backtocourse'), ['class' => 'btn btn-secondary mt-3']);
echo $OUTPUT->footer();
