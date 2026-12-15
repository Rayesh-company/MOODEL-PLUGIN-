<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_rayeshcore\course_jobs;
use local_rayeshcore\draft_editor;
use local_rayeshcore\studio_access;

require_once(__DIR__ . '/../../config.php');

$courseid = required_param('id', PARAM_INT);
$revisionid = required_param('revision', PARAM_INT);
$course = get_course($courseid);
require_login($course, false);
$context = studio_access::require_course($courseid);
$snapshot = draft_editor::read($courseid, $revisionid);
$revision = $snapshot['revision'];
$draft = $snapshot['draft'];
$artifact = $DB->get_record('local_rayeshcore_artifacts', ['id' => $revision->artifactid], 'id, title, packageid', MUST_EXIST);
$title = format_string($artifact->title, true, ['context' => $context]);
$url = new moodle_url('/local/rayeshcore/review.php', ['id' => $courseid, 'revision' => $revisionid]);
$PAGE->set_url($url);
$PAGE->set_context($context);
$PAGE->set_pagelayout('incourse');
$PAGE->set_title($title);
$PAGE->set_heading(format_string($course->fullname, true, ['context' => $context]));

$history = draft_editor::history($courseid, $revisionid);
$latest = (int) array_key_first($history) === $revisionid;
$canedit = $latest && has_capability('local/rayeshcore:manageartifacts', $context);
$canreviewrelease = $latest && has_any_capability(['local/rayeshcore:approve', 'local/rayeshcore:release'], $context);
$regenerabletypes = $canedit ? course_jobs::available_question_types() : [];

echo $OUTPUT->header();
echo html_writer::start_div('rayesh-quiz-review');
echo html_writer::start_div('d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4');
echo html_writer::start_div();
echo $OUTPUT->heading($title);
echo html_writer::div(s(get_string('quizreviewsummary', 'local_rayeshcore', (object) [
    'count' => count($draft['questions']),
    'revision' => $revision->revisionno,
])), 'text-muted');
echo html_writer::end_div();
if ($canreviewrelease) {
    echo html_writer::link(
        new moodle_url('/local/rayeshcore/release.php', ['id' => $courseid, 'revision' => $revisionid]),
        get_string('releaseheading', 'local_rayeshcore'),
        ['class' => 'btn btn-primary'],
    );
}
echo html_writer::end_div();
if (count($history) > 1) {
    $revisions = [];
    foreach ($history as $previous) {
        $revisions[] = html_writer::link(
            new moodle_url($url, ['revision' => $previous->id]),
            s(get_string('quizrevisionnumber', 'local_rayeshcore', $previous->revisionno)),
            (int) $previous->id === $revisionid ? ['aria-current' => 'page'] : [],
        );
    }
    echo html_writer::tag('details',
        html_writer::tag('summary', s(get_string('quizreviewversions', 'local_rayeshcore')))
        . html_writer::alist($revisions, ['class' => 'mt-2 mb-0']),
        ['class' => 'mb-3']);
}
$coverage = get_string('quizdraftcoverage', 'local_rayeshcore', (object) [
    'source' => $draft['sourceRevisionId'],
    'processed' => $draft['coverage']['processedBytes'],
    'total' => $draft['coverage']['totalBytes'],
]);
echo html_writer::tag('details',
    html_writer::tag('summary', s(get_string('quizreviewcoverage', 'local_rayeshcore')))
    . html_writer::tag('p', s($coverage), ['class' => 'mt-2 mb-0', 'dir' => 'auto']),
    ['class' => 'mb-4']);
foreach ($draft['questions'] as $index => $question) {
    echo html_writer::start_tag('section', ['class' => 'card mb-3', 'aria-labelledby' => 'quiz-question-' . $index]);
    echo html_writer::start_div('card-body');
    echo html_writer::start_div('d-flex flex-wrap justify-content-between align-items-start gap-2 mb-3');
    echo html_writer::start_div();
    echo html_writer::tag('h3', s($question['name']), ['class' => 'h5 mb-1', 'id' => 'quiz-question-' . $index, 'dir' => 'auto']);
    echo html_writer::div(s(get_string('pluginname', 'qtype_' . $question['qtype']))
        . ' · ' . s(get_string('quizdraftmark', 'local_rayeshcore')) . ' ' . s($question['mark']), 'small text-muted');
    echo html_writer::end_div();
    if ($canedit) {
        $editurl = new moodle_url('/local/rayeshcore/edit.php', ['id' => $courseid, 'revision' => $revisionid, 'question' => $index]);
        echo html_writer::start_div('d-flex flex-wrap gap-2');
        echo html_writer::link(
            $editurl,
            get_string('draftedit_heading', 'local_rayeshcore'),
            ['class' => 'btn btn-sm btn-outline-secondary',
                'aria-label' => get_string('quizreviewedit', 'local_rayeshcore', $question['name'])],
        );
        if (in_array($question['qtype'], $regenerabletypes, true)) {
            echo html_writer::start_tag('form', ['method' => 'post', 'action' => $editurl->out_omit_querystring()]);
            $params = $editurl->params() + ['sesskey' => sesskey(), 'submission' => bin2hex(random_bytes(24))];
            foreach ($params as $name => $value) {
                echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
            }
            echo html_writer::tag('button', s(get_string('quizreviewregenerate', 'local_rayeshcore')), [
                'class' => 'btn btn-sm btn-outline-secondary', 'type' => 'submit', 'name' => 'action', 'value' => 'regenerate',
                'aria-label' => get_string('quizreviewregeneratefor', 'local_rayeshcore', $question['name']),
            ]);
            echo html_writer::end_tag('form');
        }
        echo html_writer::end_div();
    }
    echo html_writer::end_div();
    echo html_writer::tag('p', s($question['questiontext']), ['dir' => 'auto']);
    $answers = match ($question['qtype']) {
        'multichoice' => array_map(static function (array $answer): string {
            $text = s($answer['text']);
            if ($answer['iscorrect']) {
                $text .= ' ' . html_writer::span(get_string('correct', 'question'), 'badge bg-success');
            }
            if (($answer['feedback'] ?? '') !== '') {
                $text .= ' ' . html_writer::span(s($answer['feedback']), 'text-muted');
            }
            return $text;
        }, $question['answers']),
        'truefalse' => array_map(static function (bool $answer) use ($question): string {
            $key = $answer ? 'true' : 'false';
            $text = s(get_string($key, 'qtype_truefalse'));
            if ($answer === $question['correctanswer']) {
                $text .= ' ' . html_writer::span(get_string('correct', 'question'), 'badge bg-success');
            }
            if ($question['feedback' . $key] !== '') {
                $text .= ' ' . html_writer::span(s($question['feedback' . $key]), 'text-muted');
            }
            return $text;
        }, [true, false]),
        'shortanswer' => array_map('s', $question['acceptedanswers']),
        'essay' => [s($question['rubric'])],
        'match' => array_map(static fn(array $pair): string => s($pair['question']) . ' → ' . s($pair['answer']), $question['pairs']),
        'ordering' => array_map('s', $question['items']),
        default => [],
    };
    if ($answers) {
        echo html_writer::tag('h4', s(get_string('quizreviewanswers', 'local_rayeshcore')), ['class' => 'h6']);
        echo html_writer::alist($answers, ['dir' => 'auto'], $question['qtype'] === 'ordering' ? 'ol' : 'ul');
    }
    if ($question['generalfeedback'] !== '') {
        echo html_writer::tag('h4', s(get_string('generalfeedback', 'question')), ['class' => 'h6']);
        echo html_writer::tag('p', s($question['generalfeedback']), ['dir' => 'auto']);
    }
    echo html_writer::tag('details',
        html_writer::tag('summary', s(get_string('quizdraftreading', 'local_rayeshcore')))
        . html_writer::tag('blockquote', s($question['evidence']['quote']), ['class' => 'mt-2 mb-0', 'dir' => 'auto']),
        ['class' => 'border-top pt-3']);
    echo html_writer::end_div();
    echo html_writer::end_tag('section');
}
echo html_writer::end_div();
echo $OUTPUT->footer();
