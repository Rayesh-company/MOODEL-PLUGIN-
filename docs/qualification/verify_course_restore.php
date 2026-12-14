<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CLI_SCRIPT', true);
require __DIR__ . '/../../../../config.php';
require_once($CFG->libdir . '/clilib.php');
require_once(__DIR__ . '/legacy_question_assets.php');

[$options, $unknown] = cli_get_params(['source' => null, 'restored' => null, 'question-assets' => false, 'help' => false],
    ['h' => 'help']);
if ($unknown) {
    cli_error('Unknown options: ' . implode(', ', $unknown));
}
if ($options['help']) {
    cli_writeln('Usage: php public/local/aiquizgen/docs/qualification/verify_course_restore.php --source=ID --restored=ID');
    cli_writeln('Use --question-assets for the repair fixture with files and tags on both question versions.');
    exit;
}

if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
    || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD')) {
    cli_error('Run this verification only in the isolated Rayesh qualification instance.');
}

$sourceid = filter_var($options['source'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
$restoredid = filter_var($options['restored'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);
if ($sourceid === false || $restoredid === false || $sourceid === $restoredid) {
    cli_error('Provide distinct source and restored course IDs.');
}

/**
 * Capture the version pins and grades of one synthetic qualification quiz.
 *
 * @param int $courseid ID of a synthetic qualification course
 * @param bool $questionassets verify fixtures with a file and tag on every version
 * @return array Native Quiz and Question Bank IDs and the comparable quiz data
 */
function qualification_quiz_snapshot(int $courseid, bool $questionassets): array {
    global $DB;

    $quiz = $DB->get_record('quiz', ['course' => $courseid], 'id, grade, sumgrades', MUST_EXIST);
    $quizmodule = get_coursemodule_from_instance('quiz', $quiz->id, $courseid, false, MUST_EXIST);
    $quizcontext = context_module::instance($quizmodule->id);
    $slot = $DB->get_record('quiz_slots', ['quizid' => $quiz->id], 'id, slot, page, maxmark', MUST_EXIST);
    $reference = $DB->get_record('question_references', [
        'usingcontextid' => $quizcontext->id,
        'component' => 'mod_quiz',
        'questionarea' => 'slot',
        'itemid' => $slot->id,
    ], 'questionbankentryid, version', MUST_EXIST);
    $entry = $DB->get_record('question_bank_entries', ['id' => $reference->questionbankentryid], '*', MUST_EXIST);
    $category = $DB->get_record('question_categories', ['id' => $entry->questioncategoryid], 'id, contextid');
    if (!$category) {
        cli_error("Course $courseid has a Question Bank entry with a missing category.");
    }
    $bankcontext = context::instance_by_id($category->contextid, IGNORE_MISSING);
    if (!$bankcontext || $bankcontext->contextlevel !== CONTEXT_MODULE) {
        cli_error("Course $courseid has a Question Bank entry outside an activity context.");
    }
    $bank = get_coursemodule_from_id('qbank', $bankcontext->instanceid, $courseid, false, MUST_EXIST);

    $versions = [];
    $pinnedversion = (int) $reference->version;
    $pinnedquestionid = null;
    foreach ($DB->get_records('question_versions', ['questionbankentryid' => $entry->id], 'version') as $version) {
        $question = $DB->get_record('question', ['id' => $version->questionid], 'qtype, name, questiontext', MUST_EXIST);
        $snapshot = [
            'number' => (int) $version->version,
            'status' => $version->status,
            'question' => (array) $question,
        ];
        $optionstable = match ($question->qtype) {
            'shortanswer' => 'qtype_shortanswer_options',
            'multichoice' => 'qtype_multichoice_options',
            'match' => 'qtype_match_options',
            'ordering' => 'qtype_ordering_options',
            'essay' => 'qtype_essay_options',
            default => null,
        };
        if ($optionstable) {
            $typeoptions = (array) $DB->get_record($optionstable, ['questionid' => $version->questionid], '*', MUST_EXIST);
            unset($typeoptions['id'], $typeoptions['questionid']);
            $snapshot['type options'] = $typeoptions;
        }
        if (in_array($question->qtype, ['shortanswer', 'multichoice', 'ordering'], true)) {
            $answers = $DB->get_records('question_answers', ['question' => $version->questionid], 'id',
                'id, answer, answerformat, fraction, feedback, feedbackformat');
            $snapshot['answers'] = array_map(static fn(stdClass $answer): array => [
                $answer->answer, (int) $answer->answerformat, (float) $answer->fraction,
                $answer->feedback, (int) $answer->feedbackformat,
            ], array_values($answers));
        }
        if ($question->qtype === 'match') {
            $pairs = $DB->get_records('qtype_match_subquestions', ['questionid' => $version->questionid], 'id',
                'id, questiontext, questiontextformat, answertext');
            $snapshot['pairs'] = array_map(static fn(stdClass $pair): array => [
                $pair->questiontext, (int) $pair->questiontextformat, $pair->answertext,
            ], array_values($pairs));
        }
        if ($questionassets) {
            $tags = \core_tag_tag::get_item_tags_array('core_question', 'question', $version->questionid);
            $tagid = array_search('Synthetic repair tag', $tags, true);
            if ($tagid === false || !$DB->record_exists('tag_instance', [
                'component' => 'core_question', 'itemtype' => 'question', 'itemid' => $version->questionid,
                'contextid' => $bankcontext->id, 'tagid' => $tagid,
            ])) {
                cli_error("Course $courseid lacks a tag on question version {$version->version}.");
            }
            $files = [];
            foreach (qualification_legacy_question_assets((int) $version->questionid, $question->qtype) as $filename => $area) {
                $file = get_file_storage()->get_file(
                    $bankcontext->id, $area['component'], $area['filearea'], $area['itemid'], '/', $filename,
                );
                if (!$file) {
                    cli_error("Course $courseid lacks the $filename attachment on question version {$version->version}.");
                }
                $files[$filename] = $file->get_contenthash();
            }
            $snapshot['fixture files'] = $files;
        }
        $versions[] = $snapshot;
        if ((int) $version->version === $pinnedversion) {
            $pinnedquestionid = (int) $version->questionid;
        }
    }
    if ($pinnedquestionid === null || $versions[array_key_last($versions)]['number'] <= $pinnedversion) {
        cli_error("Course $courseid lacks a pinned question and its later version.");
    }

    $attempt = $DB->get_record('quiz_attempts', ['quiz' => $quiz->id, 'preview' => 0], '*', MUST_EXIST);
    $questionattempt = $DB->get_record('question_attempts', ['questionusageid' => $attempt->uniqueid, 'slot' => $slot->slot],
        'id, questionid', MUST_EXIST);
    if ($attempt->state !== 'finished' || $attempt->sumgrades === null || (int) $questionattempt->questionid !== $pinnedquestionid) {
        cli_error("Course $courseid lacks a finished attempt on the pinned question.");
    }
    $attemptmetadata = [];
    if ($versions[0]['question']['qtype'] === 'essay') {
        $quizattempt = \mod_quiz\quiz_attempt::create($attempt->id);
        $questionattempt = $quizattempt->get_question_attempt(1);
        if ($questionattempt->get_state()->get_summary_state() !== 'manuallygraded') {
            cli_error("Course $courseid lacks a manually graded essay summary.");
        }
        $attemptmetadata = ['essay mark' => (float) $questionattempt->get_mark(),
            'essay comment' => $questionattempt->get_manual_comment()[0]];
    }
    $gradeitem = $DB->get_record('grade_items', [
        'courseid' => $courseid,
        'itemtype' => 'mod',
        'itemmodule' => 'quiz',
        'iteminstance' => $quiz->id,
    ], 'id, grademax', MUST_EXIST);
    $quizgrade = $DB->get_field('quiz_grades', 'grade', ['quiz' => $quiz->id, 'userid' => $attempt->userid], MUST_EXIST);
    $finalgrade = $DB->get_field('grade_grades', 'finalgrade', ['itemid' => $gradeitem->id, 'userid' => $attempt->userid],
        MUST_EXIST);
    if ($quizgrade === null || $finalgrade === null) {
        cli_error("Course $courseid lacks recorded quiz and Gradebook grades.");
    }

    return [
        'quizid' => (int) $quiz->id,
        'bankid' => (int) $bank->id,
        'semantics' => [
            'slot' => [(int) $slot->slot, (int) $slot->page, (float) $slot->maxmark],
            'pinned version' => $pinnedversion,
            'question versions' => $versions,
            'attempt mark' => (float) $attempt->sumgrades,
            'attempt metadata' => $attemptmetadata,
            'quiz grade' => [(float) $quizgrade, (float) $quiz->grade, (float) $quiz->sumgrades],
            'Gradebook grade' => [(float) $finalgrade, (float) $gradeitem->grademax],
        ],
    ];
}

$source = qualification_quiz_snapshot($sourceid, $options['question-assets']);
$restored = qualification_quiz_snapshot($restoredid, $options['question-assets']);
if ($source['quizid'] === $restored['quizid'] || $source['bankid'] === $restored['bankid']) {
    cli_error('The restored course does not have distinct native Quiz and Question Bank activities.');
}
foreach ($source['semantics'] as $field => $before) {
    if ($restored['semantics'][$field] !== $before) {
        cli_error("Course restore changed $field.");
    }
}
cli_writeln('The restored fixture preserves Question Bank versions, the pinned attempt and Quiz and Gradebook grades.');
if ($options['question-assets']) {
    cli_writeln('The restored fixture preserves both question attachments and tags.');
}
