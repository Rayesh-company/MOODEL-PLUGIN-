<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\quiz_publication;
use local_rayeshcore\release_authorization;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$authorizationid = required_param('authorization', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = context_course::instance($courseid);
if (!get_config('local_rayeshcore', 'version') || !class_exists(release_authorization::class)) {
    throw new moodle_exception('quizpublicationinvalid', 'local_aiquizgen');
}
$release = release_authorization::for_publication($courseid, $authorizationid);
$url = new moodle_url('/local/aiquizgen/publish.php', ['id' => $courseid, 'authorization' => $authorizationid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('quizpublicationheading', 'local_aiquizgen'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

if (data_submitted()) {
    require_sesskey();
    $receipt = quiz_publication::publish($courseid, $authorizationid);
    redirect(new moodle_url('/mod/quiz/view.php', ['id' => $receipt->nativecmid]),
        get_string('publish_success_message', 'local_aiquizgen'), null, \core\output\notification::NOTIFY_SUCCESS);
}

$settings = $release['settings'];
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('quizpublicationheading', 'local_aiquizgen'));
echo html_writer::tag('p', s(get_string('quizpublicationsummary', 'local_aiquizgen', (object) [
    'title' => $settings['title'],
    'revision' => $release['revision']->revisionno,
    'purpose' => get_string('quizpublication_' . $settings['purpose'], 'local_aiquizgen'),
])));
echo $OUTPUT->single_button($url, get_string('quizpublicationactivate', 'local_aiquizgen'), 'post');
echo $OUTPUT->footer();
