<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('CLI_SCRIPT', true);
require __DIR__ . '/../../../config.php';
require_once($CFG->libdir . '/clilib.php');

[$options, $unknown] = cli_get_params(['courseid' => null, 'help' => false], ['h' => 'help']);
if ($unknown) {
    cli_error('Unknown options: ' . implode(', ', $unknown));
}
if ($options['help']) {
    cli_writeln('Usage: php public/local/aiquizgen/cli/preservation_baseline.php --courseid=ID');
    cli_writeln('Capture counts and checksums from a quiescent staging copy before and after an in-place migration.');
    exit;
}
$courseid = filter_var($options['courseid'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
if ($courseid === false || $courseid === (int) SITEID || !$DB->record_exists('course', ['id' => $courseid])) {
    cli_error('Provide the ID of an existing course.');
}

// Use native references and attempt records to include bank entries used from outside this course.
$scope = "WITH course_quizzes AS (
              SELECT id, course FROM {quiz} WHERE course = :courseid
          ), quiz_modules AS (
              SELECT cm.id
                FROM {course_modules} cm
                JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                JOIN course_quizzes q ON q.id = cm.instance AND q.course = cm.course
          ), quiz_contexts AS (
              SELECT ctx.id FROM {context} ctx
                JOIN quiz_modules cm ON cm.id = ctx.instanceid
               WHERE ctx.contextlevel = :modulelevel
          ), course_slots AS (
              SELECT id FROM {quiz_slots} WHERE quizid IN (SELECT id FROM course_quizzes)
          ), course_attempts AS (
              SELECT id, uniqueid FROM {quiz_attempts} WHERE quiz IN (SELECT id FROM course_quizzes)
          ), question_attempts AS (
              SELECT id, questionid FROM {question_attempts}
               WHERE questionusageid IN (SELECT uniqueid FROM course_attempts)
          ), attempt_steps AS (
              SELECT id FROM {question_attempt_steps} WHERE questionattemptid IN (SELECT id FROM question_attempts)
          ), legacy_sessions AS (
              SELECT id FROM {local_aiquizgen_sessions} WHERE courseid = :sessioncourseid
          ), legacy_questions AS (
              SELECT moodlequestionid FROM {local_aiquizgen_questions}
               WHERE sessionid IN (SELECT id FROM legacy_sessions)
          ), slot_references AS (
              SELECT id, questionbankentryid FROM {question_references}
               WHERE component = 'mod_quiz' AND questionarea = 'slot'
                 AND itemid IN (SELECT id FROM course_slots) AND usingcontextid IN (SELECT id FROM quiz_contexts)
          ), slot_set_references AS (
              SELECT id FROM {question_set_references}
               WHERE component = 'mod_quiz' AND questionarea = 'slot'
                 AND itemid IN (SELECT id FROM course_slots) AND usingcontextid IN (SELECT id FROM quiz_contexts)
          ), bank_entries AS (
              SELECT questionbankentryid AS id FROM slot_references
              UNION
              SELECT v.questionbankentryid FROM {question_versions} v
                JOIN question_attempts a ON a.questionid = v.questionid
              UNION
              SELECT v.questionbankentryid FROM {question_versions} v
                JOIN legacy_questions l ON l.moodlequestionid = v.questionid
          ), versions AS (
              SELECT id, questionid FROM {question_versions} WHERE questionbankentryid IN (SELECT id FROM bank_entries)
          ), grade_items AS (
              SELECT id FROM {grade_items}
               WHERE courseid = :gradecourseid AND itemtype = 'mod' AND itemmodule = 'quiz'
                 AND iteminstance IN (SELECT id FROM course_quizzes)
          )";

$tables = [
    'quiz' => 'id IN (SELECT id FROM course_quizzes)',
    'course_modules' => 'id IN (SELECT id FROM quiz_modules)',
    'context' => 'id IN (SELECT id FROM quiz_contexts)',
    'quiz_slots' => 'id IN (SELECT id FROM course_slots)',
    'quiz_sections' => 'quizid IN (SELECT id FROM course_quizzes)',
    'quiz_attempts' => 'id IN (SELECT id FROM course_attempts)',
    'question_usages' => 'id IN (SELECT uniqueid FROM course_attempts)',
    'question_attempts' => 'id IN (SELECT id FROM question_attempts)',
    'question_attempt_steps' => 'id IN (SELECT id FROM attempt_steps)',
    'question_attempt_step_data' => 'attemptstepid IN (SELECT id FROM attempt_steps)',
    'question_references' => 'id IN (SELECT id FROM slot_references)',
    'question_set_references' => 'id IN (SELECT id FROM slot_set_references)',
    'question_bank_entries' => 'id IN (SELECT id FROM bank_entries)',
    'question_versions' => 'id IN (SELECT id FROM versions)',
    'question_categories' => 'id IN (SELECT questioncategoryid FROM {question_bank_entries}
                                     WHERE id IN (SELECT id FROM bank_entries))',
    'question' => 'id IN (SELECT questionid FROM versions)',
    'question_answers' => 'question IN (SELECT questionid FROM versions)',
    'question_hints' => 'questionid IN (SELECT questionid FROM versions)',
    'quiz_grades' => 'quiz IN (SELECT id FROM course_quizzes)',
    'grade_items' => 'id IN (SELECT id FROM grade_items)',
    'grade_grades' => 'itemid IN (SELECT id FROM grade_items)',
    'grade_grades_history' => 'itemid IN (SELECT id FROM grade_items)',
    'local_aiquizgen_sessions' => 'id IN (SELECT id FROM legacy_sessions)',
    'local_aiquizgen_questions' => 'sessionid IN (SELECT id FROM legacy_sessions)',
];
$params = [
    'courseid' => $courseid,
    'modulelevel' => CONTEXT_MODULE,
    'sessioncourseid' => $courseid,
    'gradecourseid' => $courseid,
];

$inventory = [];
foreach ($tables as $table => $where) {
    $rows = $DB->get_recordset_sql("$scope SELECT * FROM {{$table}} WHERE $where ORDER BY id", $params);
    $hash = hash_init('sha256');
    $count = 0;
    try {
        foreach ($rows as $record) {
            $fields = (array) $record;
            ksort($fields, SORT_STRING);
            hash_update($hash, json_encode($fields, JSON_THROW_ON_ERROR) . "\n");
            $count++;
        }
    } finally {
        $rows->close();
    }
    $inventory[$table] = ['count' => $count, 'sha256' => hash_final($hash)];
}

$checks = [
    'quiz_without_course_module' => "SELECT COUNT(*) FROM course_quizzes q
        WHERE NOT EXISTS (SELECT 1 FROM {course_modules} cm JOIN quiz_modules m ON m.id = cm.id WHERE cm.instance = q.id)",
    'attempt_without_question_usage' => 'SELECT COUNT(*) FROM course_attempts a
        WHERE NOT EXISTS (SELECT 1 FROM {question_usages} u WHERE u.id = a.uniqueid)',
    'published_session_without_course_quiz' => "SELECT COUNT(*) FROM {local_aiquizgen_sessions} s
        WHERE s.id IN (SELECT id FROM legacy_sessions) AND s.status = 'published'
          AND NOT EXISTS (SELECT 1 FROM course_quizzes q WHERE q.id = s.quizid)",
    'mapped_question_without_version' => 'SELECT COUNT(*) FROM legacy_questions l
        WHERE l.moodlequestionid IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM {question_versions} v WHERE v.questionid = l.moodlequestionid)',
    'bank_entry_without_category' => 'SELECT COUNT(*) FROM {question_bank_entries} b
        WHERE b.id IN (SELECT id FROM bank_entries)
          AND NOT EXISTS (SELECT 1 FROM {question_categories} c WHERE c.id = b.questioncategoryid)',
    'bank_entry_in_non_module_context' => 'SELECT COUNT(*) FROM {question_bank_entries} b
        JOIN {question_categories} c ON c.id = b.questioncategoryid
        JOIN {context} ctx ON ctx.id = c.contextid
        WHERE b.id IN (SELECT id FROM bank_entries)
          AND ctx.contextlevel <> :bankmodulelevel',
    'bank_entry_without_category_context' => 'SELECT COUNT(*) FROM {question_bank_entries} b
        JOIN {question_categories} c ON c.id = b.questioncategoryid
        WHERE b.id IN (SELECT id FROM bank_entries)
          AND NOT EXISTS (SELECT 1 FROM {context} ctx WHERE ctx.id = c.contextid)',
];
$integrity = [];
$checkparams = $params + ['bankmodulelevel' => CONTEXT_MODULE];
foreach ($checks as $name => $query) {
    $integrity[$name] = (int) $DB->get_field_sql("$scope $query", $checkparams, MUST_EXIST);
}

echo json_encode([
    'schema' => 1,
    'courseid' => $courseid,
    'inventory' => $inventory,
    'integrity' => $integrity,
], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
