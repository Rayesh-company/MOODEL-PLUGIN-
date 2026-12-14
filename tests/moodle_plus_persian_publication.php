<?php
// CLI regression for the disposable Moodle fixture. Pipe the FA94 Q07 capture into stdin.
use local_aiquizgen\moodle_plus_quiz_publication;
use local_aiquizgen\moodle_plus_quizzes;
use local_aiquizgen\question_name;

if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(1);
}
define('CLI_SCRIPT', true);
require $argv[1];
require_once($CFG->dirroot . '/course/lib.php');
require_once($CFG->libdir . '/questionlib.php');
require_once($CFG->dirroot . '/course/modlib.php');
if (parse_url($CFG->wwwroot, PHP_URL_HOST) !== '127.0.0.1' || empty($CFG->noemailever)) {
    throw new RuntimeException('Use the disposable local Moodle fixture.');
}
function check_publication(bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
}
$questions = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR)['output']['draft']['questions'];
check_publication(count($questions) === 6, 'Expected six approved questions');
$prefix = str_repeat('a', 79);
foreach ([[$prefix . "e\u{0301}", $prefix], [$prefix . "\u{200c}ب", $prefix],
        ['2 < 3 & 4 > 1', '2 < 3 & 4 > 1'], [" \t", get_string('questionno', 'question', 4)]] as [$input, $expected]) {
    check_publication(question_name::from_text($input, 4) === $expected, 'Unicode name boundary failed');
}
\core\session\manager::set_user(get_admin());
$tag = bin2hex(random_bytes(6));
$course = create_course((object)['fullname' => "Persian publication fixture $tag", 'shortname' => "pub-$tag",
    'category' => core_course_category::get_default()->id, 'visible' => 0]);
try {
    $bank = add_moduleinfo((object)['modulename' => 'qbank',
        'module' => $DB->get_field('modules', 'id', ['name' => 'qbank'], MUST_EXIST),
        'course' => $course->id, 'section' => 0, 'visible' => 1, 'visibleoncoursepage' => 1,
        'name' => 'Fixture Question Bank', 'intro' => '', 'introformat' => FORMAT_HTML], $course);
    $category = question_get_default_category(context_module::instance($bank->coursemodule)->id, true);
    $notebook = "notebook:$tag";
    $service = new moodle_plus_quizzes($course);
    $row = $service->create($notebook, ['key' => $tag, 'snapshot' => ['title' => 'Persian fixture'],
        'proof' => ['moodle' => [], 'notebook' => [['id' => "source:$tag", 'revision' => $tag]]],
        'selection' => [], 'options' => [], 'questions' => $questions]);
    $approval = $service->review($notebook, $row->id, 1, null);
    check_publication($approval['status'] === 200, 'Approval failed');
    $publisher = new moodle_plus_quiz_publication($course);
    $options = $publisher->options($row);
    $settings = ['title' => 'Persian fixture', 'section' => $options['sections'][0]['id'],
        'category' => (int)$category->id, 'mode' => 'graded', 'group' => 0, 'minutes' => 0,
        'attempts' => 2, 'feedback' => 'after', 'open' => 0, 'close' => 0, 'visible' => true];
    $stage = $publisher->publish($notebook, $row->id, 1, $settings, false);
    check_publication($stage['status'] === 200 && !$stage['activity']['visible'], 'Quiz was not staged');
    $cm = get_coursemodule_from_id('quiz', $stage['activity']['id'], $course->id, false, MUST_EXIST);
    $gradefilter = ['courseid' => $course->id, 'itemtype' => 'mod', 'itemmodule' => 'quiz',
        'iteminstance' => $cm->instance, 'itemnumber' => 0];
    $gradeitem = grade_item::fetch($gradefilter);
    check_publication($gradeitem->is_hidden(), 'Staged grade was visible');
    $gradeitem->set_locked(1);
    $blocked = $publisher->publish($notebook, $row->id, 1, $settings, true);
    check_publication($blocked === ['status' => 409, 'errorcode' => 'quizgradevisibility'], 'Locked grade allowed publication');
    $cm = get_coursemodule_from_id('quiz', $cm->id, $course->id, false, MUST_EXIST);
    check_publication(!$cm->visible && !$DB->record_exists('quiz_slots', ['quizid' => $cm->instance]),
        'Failed release left a visible or partly populated quiz');
    grade_item::fetch($gradefilter)->set_locked(0);
    $result = $publisher->publish($notebook, $row->id, 1, $settings, true);
    $again = $publisher->publish($notebook, $row->id, 1, $settings, true);
    check_publication($stage['status'] === 200 && $result['status'] === 200 && $result['activity']['released']
        && $result === $again && $stage['activity']['id'] === $result['activity']['id'], 'Publication or retry failed');
    $cm = get_coursemodule_from_id('quiz', $result['activity']['id'], $course->id, false, MUST_EXIST);
    $gradeitem = grade_item::fetch($gradefilter);
    check_publication($result['activity']['visible'] && !$gradeitem->is_hidden(), 'Released grade is hidden');
    $quiz = $DB->get_record('quiz', ['id' => $cm->instance], '*', MUST_EXIST);
    foreach ([\mod_quiz\question\display_options::IMMEDIATELY_AFTER, \mod_quiz\question\display_options::LATER_WHILE_OPEN,
            \mod_quiz\question\display_options::AFTER_CLOSE] as $period) {
        $options = \mod_quiz\question\display_options::make_from_quiz($quiz, $period);
        $closed = $period === \mod_quiz\question\display_options::AFTER_CLOSE;
        check_publication($options->marks === question_display_options::MARK_AND_MAX && $options->attempt === $closed
            && (bool)$options->rightanswer === $closed && (bool)$options->generalfeedback === $closed,
            'Marks and solutions were not separated');
    }
    $gradeitem->set_hidden(1);
    $published = $service->get($notebook, $row->id);
    check_publication($publisher->options($published)['gradeissue'] && grade_item::fetch($gradefilter)->is_hidden(),
        'Existing mismatch was not reported, or the grade was silently changed');
    $slots = array_values($DB->get_records_sql("SELECT qs.id, q.name, q.questiontext, q.qtype
          FROM {quiz_slots} qs
          JOIN {question_references} qr ON qr.itemid = qs.id AND qr.component = 'mod_quiz' AND qr.questionarea = 'slot'
          JOIN {question_versions} qv ON qv.questionbankentryid = qr.questionbankentryid AND qv.version = qr.version
          JOIN {question} q ON q.id = qv.questionid
         WHERE qs.quizid = ? ORDER BY qs.slot", [$cm->instance]));
    check_publication(count($slots) === 6, 'Expected six native slots');
    foreach ($questions as $i => $question) {
        $slot = $slots[$i];
        $expectedname = rtrim(mb_substr($question['questiontext'], 0, 80, 'UTF-8'));
        check_publication($slot->name === $expectedname && mb_check_encoding($slot->name, 'UTF-8')
            && $slot->qtype === $question['qtype'] && $slot->questiontext === nl2br(s($question['questiontext'])),
            'Stored question differs at slot ' . ($i + 1));
    }
    // Older staged quizzes used the Hidden setting for marks and solutions.
    $legacy = $service->create($notebook, ['key' => "$tag-legacy", 'snapshot' => ['title' => 'Legacy fixture'],
        'proof' => ['moodle' => [], 'notebook' => [['id' => "source:$tag", 'revision' => $tag]]],
        'selection' => [], 'options' => [], 'questions' => $questions]);
    $service->review($notebook, $legacy->id, 1, null);
    $settings['visible'] = false;
    $settings['feedback'] = 'hidden';
    $stage = $publisher->publish($notebook, $legacy->id, 1, $settings, false);
    $legacycm = get_coursemodule_from_id('quiz', $stage['activity']['id'], $course->id, false, MUST_EXIST);
    $DB->update_record('quiz', (object)['id' => $legacycm->instance, 'reviewmarks' => 0, 'reviewmaxmarks' => 0]);
    $legacyrelease = $publisher->publish($notebook, $legacy->id, 1, $settings, true);
    $legacyquiz = $DB->get_record('quiz', ['id' => $legacycm->instance], '*', MUST_EXIST);
    check_publication($legacyrelease['activity']['id'] === (int)$legacycm->id && $legacyrelease['activity']['released']
        && !$legacyrelease['activity']['visible'] && (int)$legacyquiz->reviewmarks !== 0
        && !(int)$legacyquiz->reviewrightanswer && !(int)$legacyquiz->reviewgeneralfeedback,
        'Legacy stage did not recover with its chosen restrictions');
    echo "Verified six native questions, safe grade visibility retry, independent marks, legacy stage and existing grade warning.\n";
} finally {
    delete_course($course, false);
}
