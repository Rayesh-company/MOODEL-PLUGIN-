<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/**
 * Locate fixture files by semantic position so the same check works on restored question IDs.
 *
 * @param int $questionid native question version ID
 * @param string $qtype native question type
 * @return array file areas and item IDs keyed by fixture filename
 */
function qualification_legacy_question_assets(int $questionid, string $qtype): array {
    global $DB;

    $files = ['fixture.txt' => ['component' => 'question', 'filearea' => 'questiontext', 'itemid' => $questionid]];
    if (in_array($qtype, ['multichoice', 'ordering'], true)) {
        $answers = $DB->get_fieldset_sql('SELECT id FROM {question_answers} WHERE question = ? ORDER BY id', [$questionid]);
        $answerid = (int) reset($answers);
        if (!$answerid) {
            cli_error('Expected a first native answer for the legacy file fixture.');
        }
        foreach (['answer', 'answerfeedback'] as $filearea) {
            $files[$filearea . '.txt'] = ['component' => 'question', 'filearea' => $filearea, 'itemid' => $answerid];
        }
    } else if ($qtype === 'match') {
        $subquestions = $DB->get_fieldset_sql(
            'SELECT id FROM {qtype_match_subquestions} WHERE questionid = ? ORDER BY id', [$questionid],
        );
        $subquestionid = (int) reset($subquestions);
        if (!$subquestionid) {
            cli_error('Expected a first native subquestion for the legacy file fixture.');
        }
        $files['subquestion.txt'] = ['component' => 'qtype_match', 'filearea' => 'subquestion', 'itemid' => $subquestionid];
    } else if ($qtype === 'essay') {
        $files['graderinfo.txt'] = ['component' => 'qtype_essay', 'filearea' => 'graderinfo', 'itemid' => $questionid];
    }
    return $files;
}
