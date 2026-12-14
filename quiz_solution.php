<?php
// This file is part of Moodle - https://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use local_aiquizgen\moodle_plus_quiz_review as review;
use mod_quiz\quiz_attempt;

require_once(__DIR__ . '/../../config.php');
require_once($CFG->libdir . '/filelib.php');

require_login();
$file = get_file_argument();
$parts = $file ? explode('/', ltrim($file, '/')) : [];
$attemptid = $file ? (int)array_shift($parts) : required_param('attempt', PARAM_INT);
$row = $DB->get_record('quiz_attempts', ['id' => $attemptid, 'userid' => $USER->id, 'preview' => 0,
    'state' => quiz_attempt::FINISHED], 'id,quiz');
if (!$row) {
    throw new moodle_exception('quiz_solution_unavailable', 'local_aiquizgen');
}
$attempt = quiz_attempt::create($row->id);
$cm = $attempt->get_cm();
require_login($attempt->get_course(), false, $cm);
require_capability('mod/quiz:reviewmyattempts', $attempt->get_context());
if (!is_enrolled($attempt->get_context(), $USER, '', true) || !$PAGE->cm->uservisible
        || !review::managed($cm->id, $attempt->get_courseid())) {
    throw new moodle_exception('quiz_solution_unavailable', 'local_aiquizgen');
}
$lock = review::lock($cm->id, $USER->id);
if (!$lock) {
    throw new moodle_exception('quiz_solution_unavailable', 'local_aiquizgen');
}

$storedfile = null;
try {
    // Load the native attempt again inside the lock to pick up any new override or attempt.
    $attempt = quiz_attempt::create($row->id);
    $settings = $attempt->get_quiz();
    $options = review::solution_options($settings);
    $quiz = $attempt->get_quizobj();
    if (!$options || !$attempt->is_own_attempt() || $attempt->get_state() !== quiz_attempt::FINISHED) {
        throw new moodle_exception('quiz_solution_unavailable', 'local_aiquizgen');
    }
    if ($settings->timeclose && time() >= $settings->timeclose && !$file) {
        $destination = $attempt->review_url();
    } else {
        if (!review::can_open_early($quiz, review::attempts($quiz, $USER->id), time())) {
            // After closing, attachments can use the native review options as well.
            if (!$file || !$settings->timeclose || time() < $settings->timeclose) {
                throw new moodle_exception('quiz_solution_unavailable', 'local_aiquizgen');
            }
        }
        // The native renderer and question file checker consult the same request-local options.
        foreach (get_object_vars($options) as $name => $value) {
            $attempt->get_display_options(true)->$name = $value;
        }
        if ($file) {
            if (count($parts) < 7) {
                send_file_not_found();
            }
            [$contextid, $component, $filearea, $usageid, $slot] = array_splice($parts, 0, 5);
            if ($usageid !== (string)$attempt->get_uniqueid() || !ctype_digit($slot)
                    || !in_array((int)$slot, array_map('intval', $attempt->get_slots()), true) || !ctype_digit($contextid)
                    || !preg_match('/\A[a-z][a-z0-9_]*\z/', $filearea) || !ctype_digit($parts[0])) {
                send_file_not_found();
            }
            $question = $attempt->get_question_attempt((int)$slot)->get_question();
            $validarea = $component === 'question' && str_starts_with($filearea, 'response_')
                ? (int)$contextid === $attempt->get_context()->id
                : ((int)$contextid === (int)$question->contextid
                    && in_array($component, ['question', 'qtype_' . $question->qtype->name()], true));
            $forcedownload = optional_param('forcedownload', false, PARAM_BOOL);
            if (!$validarea || !$attempt->check_file_access((int)$slot, true, (int)$contextid, $component,
                    $filearea, $parts, $forcedownload)) {
                send_file_not_found();
            }
            $storedfile = get_file_storage()->get_file_by_hash(sha1("/$contextid/$component/$filearea/" . implode('/', $parts)));
            if (!$storedfile || $storedfile->is_directory()) {
                send_file_not_found();
            }
        }
        review::record_exposure($cm->id, $USER->id, $row->id);
    }
} finally {
    $lock->release();
}

if (isset($destination)) {
    redirect($destination);
}
if ($storedfile) {
    send_stored_file($storedfile, 0, 0, $forcedownload);
}

$PAGE->set_url(new moodle_url('/local/aiquizgen/quiz_solution.php', ['attempt' => $attemptid]));
$PAGE->set_cacheable(false);
$PAGE->set_title(get_string('quiz_solution_attempt', 'local_aiquizgen', $attempt->get_attempt_number()));
$PAGE->set_heading($attempt->get_course()->fullname);
$attempt->get_access_manager(time())->setup_attempt_page($PAGE);
$attempt->setup_attempt_layout();
$attempt->get_html_head_contributions('all', true);
$renderer = $PAGE->get_renderer('mod_quiz');
$usageid = $attempt->get_uniqueid();
$base = preg_quote($CFG->wwwroot . '/pluginfile.php', '~');
$solutionbase = $CFG->wwwroot . '/local/aiquizgen/quiz_solution.php/' . $attemptid;
echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('quiz_solution_attempt', 'local_aiquizgen', $attempt->get_attempt_number()));
foreach ($attempt->get_slots() as $slot) {
    $html = $attempt->render_question($slot, true, $renderer);
    $prefix = "~$base(/\\d+/[a-z0-9_]+/[a-z0-9_]+/$usageid/$slot/)~";
    echo preg_replace_callback($prefix, static fn(array $match): string => $solutionbase . $match[1], $html);
}
echo html_writer::link($attempt->view_url(), get_string('quiz_solution_back', 'local_aiquizgen'));
echo $OUTPUT->footer();
