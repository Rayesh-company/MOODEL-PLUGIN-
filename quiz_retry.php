<?php
// This file is part of Moodle - https://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\moodle_plus_quiz_review as review;
use mod_quiz\quiz_settings;

require_once(__DIR__ . '/../../config.php');

$id = required_param('id', PARAM_INT);
$quiz = quiz_settings::create_for_cmid($id);
$course = $quiz->get_course();
$cm = $quiz->get_cm();
$context = $quiz->get_context();
require_login($course, false, $cm);
require_capability('mod/quiz:manageoverrides', $context);
if (!review::managed($id, $course->id)) {
    throw new moodle_exception('quiz_solution_unavailable', 'local_aiquizgen');
}
$url = new moodle_url('/local/aiquizgen/quiz_retry.php', ['id' => $id]);
$PAGE->set_url($url);
$PAGE->set_cacheable(false);
$PAGE->set_title(get_string('quiz_retry_manage', 'local_aiquizgen'));
$PAGE->set_heading($course->fullname);

/** Recalculate the learner's effective allowance and the action the teacher can take. */
function local_aiquizgen_retry_state(quiz_settings $quiz, stdClass $exposure): ?array {
    $cm = $quiz->get_cm();
    $userid = (int)$exposure->userid;
    if (!is_enrolled($quiz->get_context(), $userid, 'mod/quiz:attempt', true)
            || !groups_user_groups_visible($quiz->get_course(), $userid, $cm)
            || !get_fast_modinfo($quiz->get_course(), $userid)->get_cm($cm->id)->uservisible) {
        return null;
    }
    $effective = quiz_settings::create_for_cmid($cm->id, $userid);
    $attempts = review::attempts($effective, $userid);
    $limit = $effective->get_num_attempts_allowed();
    $close = (int)$effective->get_quiz()->timeclose;
    $allowance = review::allowance($effective);
    if ($attempts['active']) {
        return null;
    }
    $closed = $close && $close <= time();
    $change = $closed || ($limit && $attempts['used'] >= $limit);
    if (!$change && hash_equals($exposure->approval, $allowance)) {
        return null;
    }
    $state = implode(':', [$exposure->id, $attempts['used'], $allowance, (int)$closed, $exposure->approval]);
    return ['limit' => $limit, 'close' => $close, 'used' => $attempts['used'], 'allowance' => $allowance,
        'change' => $change, 'closed' => $closed,
        'signature' => hash_hmac('sha256', $state, sesskey())];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_sesskey();
    $userid = required_param('learner', PARAM_INT);
    $signature = required_param('confirm', PARAM_ALPHANUM);
    $lock = review::lock($id, $userid);
    if (!$lock) {
        throw new moodle_exception('quiz_retry_changed', 'local_aiquizgen');
    }
    try {
        $exposure = review::exposure($id, $userid);
        $state = $exposure ? local_aiquizgen_retry_state($quiz, $exposure) : null;
        if (!$state || !hash_equals($state['signature'], $signature)) {
            throw new moodle_exception('quiz_retry_changed', 'local_aiquizgen');
        }
        $approval = $state['allowance'];
        $transaction = $DB->start_delegated_transaction();
        try {
            if ($state['change']) {
                $limit = $state['used'] + 1;
                $close = $state['close'];
                if ($state['closed']) {
                    $value = required_param('newdeadline', PARAM_TEXT);
                    $date = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, core_date::get_user_timezone_object());
                    if (!$date || $date->format('Y-m-d\TH:i') !== $value || $date->getTimestamp() <= time()) {
                        throw new moodle_exception('quiz_retry_deadline_error', 'local_aiquizgen');
                    }
                    $close = $date->getTimestamp();
                }
                $override = $DB->get_record('quiz_overrides', ['quiz' => $quiz->get_quizid(), 'userid' => $userid]) ?: new stdClass();
                $override->userid = $userid;
                $override->attempts = $limit;
                if ($state['closed']) {
                    $override->timeclose = $close;
                }
                $quiz->get_override_manager()->save_override((array)$override);
                $effective = quiz_settings::create_for_cmid($id, $userid);
                if ((int)$effective->get_num_attempts_allowed() !== $limit || (int)$effective->get_quiz()->timeclose !== $close) {
                    throw new moodle_exception('quiz_retry_changed', 'local_aiquizgen');
                }
                $approval = review::allowance($effective);
            }
            $DB->set_field(review::TABLE, 'approval', $approval, ['id' => $exposure->id]);
            $transaction->allow_commit();
        } catch (Throwable $error) {
            $transaction->rollback($error);
        }
    } finally {
        $lock->release();
    }
    redirect($url, get_string('quiz_retry_confirmed', 'local_aiquizgen'), null, \core\output\notification::NOTIFY_SUCCESS);
}

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('quiz_retry_manage', 'local_aiquizgen'));
echo html_writer::tag('p', get_string('quiz_retry_instruction', 'local_aiquizgen'));
$overrides = new moodle_url('/mod/quiz/overrides.php', ['cmid' => $id, 'mode' => 'user']);
echo html_writer::link($overrides, get_string('overrides', 'quiz'));

$visible = false;
foreach ($DB->get_records(review::TABLE, ['cmid' => $id], 'timecreated DESC, id DESC') as $exposure) {
    $state = local_aiquizgen_retry_state($quiz, $exposure);
    if (!$state) {
        continue;
    }
    $visible = true;
    $learner = core_user::get_user($exposure->userid, '*', MUST_EXIST);
    $summary = (object)['used' => $state['used'], 'limit' => $state['limit'] ?: get_string('unlimited'),
        'close' => $state['close'] ? userdate($state['close']) : get_string('quiz_retry_nodeadline', 'local_aiquizgen')];
    echo html_writer::start_div('border rounded p-3 my-3');
    echo $OUTPUT->heading(fullname($learner), 3);
    echo html_writer::tag('p', get_string('quiz_retry_warning', 'local_aiquizgen'));
    echo html_writer::tag('p', s(get_string('quiz_retry_allowance', 'local_aiquizgen', $summary)));
    $params = ['learner' => $learner->id, 'confirm' => $state['signature']];
    if ($state['closed']) {
        $fieldid = 'quiz-retry-deadline-' . $learner->id;
        echo html_writer::start_tag('form', ['method' => 'post', 'action' => $url->out(false)]);
        foreach ($params + ['sesskey' => sesskey()] as $name => $value) {
            echo html_writer::empty_tag('input', ['type' => 'hidden', 'name' => $name, 'value' => $value]);
        }
        echo html_writer::label(get_string('quiz_retry_deadline', 'local_aiquizgen', core_date::get_user_timezone()), $fieldid);
        echo html_writer::empty_tag('input', ['type' => 'datetime-local', 'name' => 'newdeadline',
            'id' => $fieldid, 'class' => 'form-control w-auto mb-2', 'required' => 'required']);
        echo html_writer::tag('button', get_string('quiz_retry_one', 'local_aiquizgen'), ['type' => 'submit', 'class' => 'btn btn-secondary']);
        echo html_writer::end_tag('form');
    } else {
        $label = $state['change'] ? 'quiz_retry_one' : 'quiz_retry_confirm';
        echo $OUTPUT->single_button(new moodle_url($url, $params), get_string($label, 'local_aiquizgen'), 'post');
    }
    echo html_writer::end_div();
}
if (!$visible) {
    echo html_writer::tag('p', get_string('quiz_retry_none', 'local_aiquizgen'), ['class' => 'mt-3']);
}
echo html_writer::div(html_writer::link($quiz->view_url(), get_string('quiz_solution_back', 'local_aiquizgen')), 'mt-3');
echo $OUTPUT->footer();
