<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\course_visibility;
use local_rayeshcore\release_authorization;
use local_rayeshcore\transcript_publication;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->dirroot . '/course/lib.php');

$courseid = required_param('id', PARAM_INT);
$revisionid = required_param('revision', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = transcript_publication::require_release($courseid);
$release = release_authorization::approved_transcript($courseid, $revisionid);
$params = ['id' => $courseid, 'revision' => $revisionid];
$url = new moodle_url('/local/rayeshcore/publish_transcript.php', $params);
$heading = get_string('transcriptpublish', 'local_rayeshcore');
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($heading);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$title = $DB->get_field('local_rayeshcore_artifacts', 'title', ['id' => $release['revision']->artifactid], MUST_EXIST);
$sectionid = $groupid = 0;
$error = null;
$format = 'timestamped';
if (data_submitted()) {
    require_sesskey();
    $title = required_param('title', PARAM_TEXT);
    $sectionid = required_param('section', PARAM_INT);
    $groupid = required_param('group', PARAM_INT);
    $format = required_param('format', PARAM_ALPHA);
    try {
        $receipt = transcript_publication::publish($courseid, $revisionid, $title, $sectionid, $groupid, format: $format);
        redirect(new moodle_url('/mod/resource/view.php', ['id' => $receipt->nativecmid]),
            get_string('transcriptpublished', 'local_rayeshcore'), null, \core\output\notification::NOTIFY_SUCCESS);
    } catch (moodle_exception $exception) {
        if (!in_array($exception->errorcode, ['releasedestination', 'transcriptpublicationinvalid', 'artifactbusy', 'transcriptalreadyreleased'], true)) {
            throw $exception;
        }
        $error = $exception->errorcode;
    }
}
$sections = [];
foreach (get_fast_modinfo($course)->get_section_info_all() as $section) {
    if (course_visibility::section_is_open($section)) {
        $sections[$section->id] = s(get_section_name($course, $section));
    }
}
$groups = [0 => get_string('releasecourseaudience', 'local_rayeshcore')];
if (!empty($CFG->enableavailability) && isset(core_plugin_manager::instance()->get_enabled_plugins('availability')['group'])) {
    foreach (groups_get_all_groups($courseid) as $group) {
        if (groups_group_visible($group->id, $course)) {
            $groups[$group->id] = s(format_string($group->name, true, ['context' => $context]));
        }
    }
}

echo $OUTPUT->header();
echo $OUTPUT->heading($heading);
echo html_writer::tag('p', html_writer::link(new moodle_url('/local/rayeshcore/transcript.php', $params),
    get_string('transcriptview', 'local_rayeshcore')));
if ($error) {
    echo html_writer::tag('p', s(get_string($error, 'local_rayeshcore')),
        ['class' => 'alert alert-danger', 'role' => 'alert', 'tabindex' => '-1', 'autofocus' => 'autofocus']);
}
echo html_writer::tag('p', s(get_string('transcriptpublishpolicy', 'local_rayeshcore')));
if ($sections) {
    echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out_omit_querystring()]);
    foreach ($params + ['sesskey' => sesskey()] as $name => $value) {
        echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }
    echo html_writer::label(get_string('mediatitle', 'local_rayeshcore'), 'transcript-publish-title');
    echo html_writer::empty_tag('input', ['id' => 'transcript-publish-title', 'type' => 'text', 'name' => 'title',
        'value' => $title, 'class' => 'form-control mb-3', 'required' => 'required', 'maxlength' => 255]);
    echo html_writer::label(get_string('transcriptsection', 'local_rayeshcore'), 'transcript-publish-section');
    echo html_writer::select($sections, 'section', $sectionid, false,
        ['id' => 'transcript-publish-section', 'class' => 'form-select mb-3']);
    echo html_writer::label(get_string('transcriptaudience', 'local_rayeshcore'), 'transcript-publish-group');
    echo html_writer::select($groups, 'group', $groupid, false,
        ['id' => 'transcript-publish-group', 'class' => 'form-select mb-3']);
    echo html_writer::label(get_string('transcriptformat', 'local_rayeshcore'), 'transcript-format');
    echo html_writer::select([
        'plain' => get_string('transcriptformatplain', 'local_rayeshcore'),
        'text' => get_string('transcriptformattext', 'local_rayeshcore'),
        'timestamped' => get_string('transcriptformattimestamped', 'local_rayeshcore'),
    ], 'format', $format, false, ['id' => 'transcript-format', 'class' => 'form-select mb-3']);
    echo html_writer::tag('button', s($heading), ['type' => 'submit', 'class' => 'btn btn-primary']);
    echo html_writer::end_tag('form');
} else {
    echo $OUTPUT->notification(get_string('transcriptdestinationempty', 'local_rayeshcore'), \core\output\notification::NOTIFY_INFO);
}
echo $OUTPUT->footer();
