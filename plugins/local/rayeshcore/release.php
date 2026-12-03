<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\artifact_registry;
use local_rayeshcore\form\authorize_release;
use local_rayeshcore\release_authorization;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$revisionid = required_param('revision', PARAM_INT);
$authorizationid = optional_param('authorized', 0, PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
if (!has_any_capability(['local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
    require_capability('local/rayeshcore:approve', $context);
}

$url = new moodle_url('/local/rayeshcore/release.php', ['id' => $courseid, 'revision' => $revisionid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title(get_string('releaseheading', 'local_rayeshcore'));
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$approval = release_authorization::approval_for($courseid, $revisionid);
$revision = artifact_registry::get_revision($courseid, $revisionid);
if (data_submitted() && ($action = optional_param('approve', '', PARAM_ALPHANUM)) !== '') {
    require_sesskey();
    release_authorization::approve($courseid, $revisionid, $action);
    redirect($url, get_string('releaseapproved', 'local_rayeshcore'));
}
$title = $DB->get_field('local_rayeshcore_artifacts', 'title', ['id' => $revision->artifactid], MUST_EXIST);
$canrelease = has_capability('local/rayeshcore:release', $context);
$options = $approval && $canrelease ? release_authorization::destination_options($courseid) : [];
$form = null;
if (!empty($options['sections']) && !empty($options['banks']) && !empty($options['audiences'])) {
    $form = new authorize_release($url, [
        'courseid' => $courseid,
        'revisionid' => $revisionid,
        'options' => $options,
        'title' => $title,
    ]);
    if ($data = $form->get_data()) {
        $settings = [
            'title' => $data->title,
            'sectionid' => (int) $data->sectionid,
            'bankcmid' => (int) $data->bankcmid,
            'purpose' => $data->purpose,
            'groupid' => (int) $data->groupid,
            'timeopen' => (int) $data->timeopen,
            'timeclose' => (int) $data->timeclose,
            'timelimit' => (int) $data->timelimit,
            'attempts' => (int) $data->attempts,
            'grade' => $data->purpose === 'practice' ? 0 : (float) $data->grade,
        ];
        if ($data->feedback !== '') {
            $settings['feedback'] = $data->feedback;
        }
        $authorization = release_authorization::authorize($courseid, $revisionid, $settings);
        redirect(new moodle_url($url, ['authorized' => $authorization->id]));
    }
}
$confirmation = $authorizationid > 0 ? release_authorization::for_publication($courseid, $authorizationid) : null;
if ($confirmation && (int) $confirmation['revision']->id !== $revisionid) {
    throw new moodle_exception('releasedestination', 'local_rayeshcore');
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('releaseheading', 'local_rayeshcore'));
echo html_writer::tag('p', s(get_string('releaseexactrevision', 'local_rayeshcore', (object) [
    'title' => $title,
    'number' => $revision->revisionno,
])));
echo html_writer::link(
    new moodle_url('/local/rayeshcore/review.php', ['id' => $courseid, 'revision' => $revisionid]),
    get_string('quizdraftreview', 'local_rayeshcore'),
);
if ($approval) {
    echo $OUTPUT->notification(get_string('releaseapproved', 'local_rayeshcore'), \core\output\notification::NOTIFY_SUCCESS);
} else if (has_capability('local/rayeshcore:approve', $context)) {
    echo $OUTPUT->single_button(
        new moodle_url($url, ['approve' => $revision->contenthash]),
        get_string('releaseapprove', 'local_rayeshcore'),
        'post',
    );
} else {
    echo $OUTPUT->notification(get_string('releaseunapproved', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
if ($confirmation) {
    echo $OUTPUT->notification(get_string('releaseauthorized', 'local_rayeshcore', (object) [
        'id' => $authorizationid,
        'title' => s($confirmation['settings']['title']),
    ]), \core\output\notification::NOTIFY_SUCCESS);
    $quizplugin = core_plugin_manager::instance()->get_plugin_info('local_aiquizgen');
    if ($quizplugin && $quizplugin->versiondb) {
        echo $OUTPUT->single_button(
            new moodle_url('/local/aiquizgen/publish.php', ['id' => $courseid, 'authorization' => $authorizationid]),
            get_string('releasecontinue', 'local_rayeshcore'),
            'get',
        );
    }
}
if ($form) {
    $form->display();
} else if ($approval && $canrelease) {
    echo $OUTPUT->notification(get_string('releasedestinationempty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->footer();
