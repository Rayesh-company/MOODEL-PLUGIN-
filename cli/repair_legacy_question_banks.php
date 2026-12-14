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
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/course/lib.php');

/**
 * Verify that every bank entry in this category has an unambiguous Rayesh quiz owner.
 *
 * @param int $categoryid legacy category ID
 * @param int $courseid expected course ID
 * @return int number of eligible bank entries
 */
function local_aiquizgen_legacy_category_entries(int $categoryid, int $courseid): int {
    global $DB;

    $entries = $DB->get_fieldset_select('question_bank_entries', 'id', 'questioncategoryid = ?', [$categoryid]);
    if (!$entries) {
        throw new RuntimeException('The category has no question bank entries to repair.');
    }

    // Require a published Rayesh mapping to an actual fixed slot in this course for each entry.
    $owned = $DB->get_fieldset_sql(
        "SELECT DISTINCT b.id
           FROM {question_bank_entries} b
           JOIN {question_versions} v ON v.questionbankentryid = b.id
           JOIN {local_aiquizgen_questions} l ON l.moodlequestionid = v.questionid
           JOIN {local_aiquizgen_sessions} s ON s.id = l.sessionid
           JOIN {quiz} q ON q.id = s.quizid AND q.course = s.courseid
           JOIN {quiz_slots} slot ON slot.quizid = q.id
           JOIN {question_references} r ON r.itemid = slot.id AND r.questionbankentryid = b.id
           JOIN {context} ctx ON ctx.id = r.usingcontextid AND ctx.contextlevel = :modulelevel
           JOIN {course_modules} cm ON cm.id = ctx.instanceid AND cm.instance = q.id AND cm.course = q.course
           JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
          WHERE s.status = 'published' AND s.courseid = :courseid AND b.questioncategoryid = :categoryid
                AND r.component = 'mod_quiz' AND r.questionarea = 'slot'",
        ['modulelevel' => CONTEXT_MODULE, 'courseid' => $courseid, 'categoryid' => $categoryid]
    );
    if (array_diff($entries, $owned)) {
        throw new RuntimeException('Some entries do not have a proven Rayesh quiz owner in the selected course.');
    }

    // Bank entries can be reused. Moving such a category must not change access for another course or component.
    $foreign = $DB->record_exists_sql(
        "SELECT r.id
           FROM {question_references} r
           JOIN {question_bank_entries} b ON b.id = r.questionbankentryid
          WHERE b.questioncategoryid = :categoryid
            AND NOT EXISTS (
                SELECT 1
                  FROM {context} ctx
                  JOIN {course_modules} cm ON cm.id = ctx.instanceid AND cm.course = :courseid
                  JOIN {modules} m ON m.id = cm.module AND m.name = 'quiz'
                  JOIN {quiz_slots} slot ON slot.quizid = cm.instance AND slot.id = r.itemid
                 WHERE ctx.id = r.usingcontextid AND ctx.contextlevel = :modulelevel
                   AND r.component = 'mod_quiz' AND r.questionarea = 'slot'
            )",
        ['categoryid' => $categoryid, 'courseid' => $courseid, 'modulelevel' => CONTEXT_MODULE]
    );
    if ($foreign) {
        throw new RuntimeException('The category has a question reference outside the selected course quiz scope.');
    }

    $types = $DB->get_fieldset_sql(
        "SELECT DISTINCT q.qtype
           FROM {question_bank_entries} b
           JOIN {question_versions} v ON v.questionbankentryid = b.id
      LEFT JOIN {question} q ON q.id = v.questionid
          WHERE b.questioncategoryid = ?",
        [$categoryid]
    );
    $qualifiedtypes = ['truefalse', 'shortanswer', 'multichoice', 'match', 'ordering', 'essay'];
    foreach ($types as $type) {
        if (!in_array($type, $qualifiedtypes, true) || !question_bank::is_qtype_installed($type)) {
            throw new RuntimeException('The category contains a question type outside the qualified legacy repair lane.');
        }
    }

    return count($entries);
}

[$options, $unknown] = cli_get_params(
    ['courseid' => null, 'categoryid' => null, 'bankcmid' => null, 'operatorid' => null, 'apply' => false, 'help' => false],
    ['h' => 'help']
);
if ($unknown) {
    cli_error('Unknown options: ' . implode(', ', $unknown));
}
if ($options['help']) {
    cli_writeln('Usage: php public/local/aiquizgen/cli/repair_legacy_question_banks.php');
    cli_writeln('  --courseid=ID --categoryid=ID --bankcmid=ID --operatorid=ID [--apply]');
    cli_writeln('Plan or reparent a Rayesh legacy category containing only qualified Moodle question types.');
    cli_writeln('The destination must be an initialized Question Bank in the same course.');
    cli_writeln('Use --apply on a quiesced, backed-up copy. The default prints the plan.');
    exit;
}
foreach (['courseid', 'categoryid', 'bankcmid', 'operatorid'] as $option) {
    $options[$option] = filter_var($options[$option], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    if ($options[$option] === false) {
        cli_error('Provide a positive integer for --' . $option . '.');
    }
}

$courseid = $options['courseid'];
$categoryid = $options['categoryid'];
$operator = $DB->get_record('user', ['id' => $options['operatorid'], 'deleted' => 0, 'suspended' => 0]);
if (!$operator || !is_siteadmin($operator)) {
    cli_error('Select an active Moodle site administrator as the repair operator.');
}
\core\session\manager::set_user($operator);
if ($courseid === (int) SITEID || !$DB->record_exists('course', ['id' => $courseid])) {
    cli_error('Select an existing course other than the site course.');
}

$lock = \core\lock\lock_config::get_lock_factory('local_aiquizgen_bank_repair')->get_lock((string) $categoryid, 10);
if (!$lock) {
    cli_error('The selected category is locked by another repair process.');
}

try {
    $category = $DB->get_record('question_categories', ['id' => $categoryid]);
    if (!$category) {
        throw new RuntimeException('The category is missing. Recover its identity from authorized evidence before repair.');
    }
    $coursecontext = \core\context\course::instance($courseid);
    $bank = get_coursemodule_from_id('qbank', $options['bankcmid'], $courseid);
    if (!$bank || $bank->deletioninprogress) {
        throw new RuntimeException('Select an existing Question Bank activity in the same course.');
    }
    $destination = \core\context\module::instance($bank->id);
    $top = $DB->get_record('question_categories', ['contextid' => $destination->id, 'parent' => 0], '*', MUST_EXIST);
    $count = local_aiquizgen_legacy_category_entries($categoryid, $courseid);
    if ((int) $category->contextid === $destination->id && (int) $category->parent === (int) $top->id) {
        $status = 'already_repaired';
    } else {
        if ((int) $category->contextid !== $coursecontext->id || (int) $category->parent !== 0
                || $DB->record_exists('question_categories', ['parent' => $categoryid])) {
            throw new RuntimeException('Select a parentless Rayesh legacy category with no children in the source course.');
        }
        if ($DB->record_exists('question_set_references', ['questionscontextid' => $coursecontext->id])) {
            throw new RuntimeException('The source has random question set references that require separate recovery.');
        }
        $foreigntags = $DB->record_exists_sql(
            "SELECT t.id
               FROM {tag_instance} t
               JOIN {question_versions} v ON v.questionid = t.itemid
               JOIN {question_bank_entries} b ON b.id = v.questionbankentryid
              WHERE b.questioncategoryid = :categoryid AND t.contextid <> :sourcecontextid
                AND t.component = 'core_question' AND t.itemtype = 'question'",
            ['categoryid' => $categoryid, 'sourcecontextid' => $coursecontext->id]
        );
        if ($foreigntags) {
            throw new RuntimeException('The category has question tags outside the source context that require separate recovery.');
        }
        $manager = new \core_question\category_manager();
        $manager->require_manage_category($coursecontext);
        $manager->require_manage_category($destination);
        if ($DB->record_exists('question_categories', ['contextid' => $destination->id, 'stamp' => $category->stamp])
                || !$manager->idnumber_is_unique_in_context($category->idnumber, $destination->id)) {
            throw new RuntimeException('The destination has a conflicting category stamp or ID number.');
        }

        $status = 'planned';
        if ($options['apply']) {
            $transaction = $DB->start_delegated_transaction();
            try {
                $manager->update_category(
                    $categoryid,
                    $top->id . ',' . $destination->id,
                    $category->name,
                    $category->info,
                    (string) $category->infoformat,
                    $category->idnumber,
                    (int) $category->sortorder
                );
                $updated = $DB->get_record('question_categories', ['id' => $categoryid], '*', MUST_EXIST);
                $expected = (array) $category;
                $expected['parent'] = $top->id;
                $expected['contextid'] = $destination->id;
                if ($expected != (array) $updated) {
                    throw new RuntimeException('The native operation changed the category beyond its planned relocation.');
                }
                $transaction->allow_commit();
            } catch (Throwable $failure) {
                $transaction->rollback($failure);
            }
            $status = 'repaired';
        }
    }
    echo json_encode([
        'status' => $status,
        'courseid' => $courseid,
        'categoryid' => $categoryid,
        'bankcmid' => $options['bankcmid'],
        'bank_entries' => $count,
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
} finally {
    $lock->release();
}
