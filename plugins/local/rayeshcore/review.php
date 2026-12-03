<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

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

echo $OUTPUT->header();
echo $OUTPUT->heading($title);
$history = draft_editor::history($courseid, $revisionid);
$latest = (int) array_key_first($history) === $revisionid;
if ($latest && has_any_capability(['local/rayeshcore:approve', 'local/rayeshcore:release'], $context)) {
    echo html_writer::tag('p', html_writer::link(
        new moodle_url('/local/rayeshcore/release.php', ['id' => $courseid, 'revision' => $revisionid]),
        get_string('releaseheading', 'local_rayeshcore'),
    ));
}
if (count($history) > 1) {
    $revisions = [];
    foreach ($history as $previous) {
        $revisions[] = html_writer::link(
            new moodle_url($url, ['revision' => $previous->id]),
            s(get_string('quizrevisionnumber', 'local_rayeshcore', $previous->revisionno)),
            (int) $previous->id === $revisionid ? ['aria-current' => 'page'] : [],
        );
    }
    echo html_writer::alist($revisions);
}
echo html_writer::tag('p', s(get_string('quizdraftcoverage', 'local_rayeshcore', (object) [
    'source' => $draft['sourceRevisionId'],
    'processed' => $draft['coverage']['processedBytes'],
    'total' => $draft['coverage']['totalBytes'],
])));
foreach ($draft['questions'] as $index => $question) {
    echo html_writer::start_tag('section', ['class' => 'mb-4']);
    echo $OUTPUT->heading(s($question['name']), 3);
    echo html_writer::tag('p', s($question['questiontext']));
    echo html_writer::tag('p', s(get_string('quizdraftmark', 'local_rayeshcore')) . ' ' . s($question['mark']));
    echo html_writer::tag('p', s($question['generalfeedback']));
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
        echo html_writer::alist($answers, [], $question['qtype'] === 'ordering' ? 'ol' : 'ul');
    }
    echo html_writer::tag('h4', get_string('quizdraftreading', 'local_rayeshcore'));
    echo html_writer::tag('blockquote', s($question['evidence']['quote']));
    if ($latest && has_capability('local/rayeshcore:manageartifacts', $context)) {
        echo html_writer::link(
            new moodle_url('/local/rayeshcore/edit.php', ['id' => $courseid, 'revision' => $revisionid, 'question' => $index]),
            get_string('draftedit_heading', 'local_rayeshcore'),
        );
    }
    echo html_writer::end_tag('section');
}
echo $OUTPUT->footer();
