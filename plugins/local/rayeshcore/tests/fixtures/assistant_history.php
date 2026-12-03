<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use local_aiquizgen\quiz_builder;
use local_rayeshcore\processing_client;
use mod_quiz\quiz_settings;
use mod_rayeshassistant\activity;
use mod_rayeshassistant\answer;
use mod_rayeshassistant\conversation_history;
use mod_rayeshassistant\privacy\provider;

defined('MOODLE_INTERNAL') || die();

/** Verify learner ownership, native replay, live redaction, expiry and Moodle privacy requests. */
function fixture_assistant_history(
    stdClass $course,
    stdClass $teacher,
    stdClass $member,
    stdClass $outsider,
    int $groupid,
    stdClass $practice,
    stdClass $explain,
    stdClass $empty,
    string $grouptext,
    array $hint,
    array $response,
    CurlHandle $httpmember,
    CurlHandle $httpoutsider,
    callable $request,
    callable $check,
): void {
    global $CFG, $DB;

    $admin = get_admin();
    $ownedmarker = 'member private turn 137';
    $peer = 'outsider private turn 281';
    $otheractivity = 'member other activity 904';
    $expired = 'member expired turn 476';
    $practiceid = (int) $practice->coursemodule;
    $explainid = (int) $explain->coursemodule;
    $emptyid = (int) $empty->coursemodule;
    $table = conversation_history::TABLE;
    \core\session\manager::set_user($admin);
    $before = processing_client::operations((int) $course->id);
    $DB->set_field('rayeshassistant', 'retentiondays', 7, ['id' => $practice->instance]);
    $DB->set_field('rayeshassistant', 'retentiondays', 7, ['id' => $explain->instance]);
    \core\session\manager::set_user($member);
    conversation_history::remember($practiceid, $ownedmarker, $hint);
    conversation_history::remember($practiceid, $expired, answer::outcome('abstain', 'practice'));
    conversation_history::remember($practiceid, 'unavailable content', answer::outcome('unavailable', 'practice'));
    conversation_history::remember($explainid, $otheractivity, $response);
    conversation_history::remember($emptyid, 'retention disabled', answer::outcome('abstain', 'explain'));
    \core\session\manager::set_user($outsider);
    $peeranswer = answer::ask($practiceid, 'كيـفِيت');
    $check($peeranswer['status'] === 'unavailable', 'The history fixture outsider unexpectedly acquired group-only material.');
    conversation_history::remember($practiceid, $peer, answer::outcome('abstain', 'practice'));
    $check(array_column(conversation_history::read($practiceid), 'question') === [$peer],
        'The peer could read a learner’s private conversation.');

    \core\session\manager::set_user($teacher);
    $check(!conversation_history::read($practiceid) && !conversation_history::read($explainid),
        'A course editor could read another actor’s conversation.');
    \core\session\manager::set_user($admin);
    $own = $DB->get_record($table, ['assistantid' => $practice->instance, 'userid' => $member->id, 'question' => $ownedmarker],
        '*', MUST_EXIST);
    $anchors = json_decode($own->citationsjson, true, flags: JSON_THROW_ON_ERROR);
    $check(count($anchors) === 1 && !array_key_exists('text', $anchors[0]) && !array_key_exists('cmid', $anchors[0])
        && !str_contains($own->citationsjson, $grouptext),
        'History retained a second copy of native source text or its destination.');
    $DB->set_field($table, 'timecreated', time() - 8 * DAYSECS, ['assistantid' => $practice->instance, 'question' => $expired]);
    \core\session\manager::set_user($member);
    $turns = conversation_history::read($practiceid);
    $check(array_column($turns, 'question') === [$ownedmarker] && $turns[0]['response']['citations'][0]['text'] === $grouptext
        && array_column(conversation_history::read($explainid), 'question') === [$otheractivity]
        && !conversation_history::read($emptyid),
        'Learner history crossed activity boundaries, retained a disabled turn, or lost its current exact citation.');
    $url = new moodle_url('/mod/rayeshassistant/view.php', ['id' => $practiceid]);
    if (getenv('RAYESH_FIXTURE_ASSISTANT_HTTP') === '1') {
        $ownpage = $request($httpmember, $url);
        $peerpage = $request($httpoutsider, $url);
        $check(str_contains($ownpage, $ownedmarker) && str_contains($ownpage, s($grouptext)) && !str_contains($ownpage, $peer)
            && str_contains($peerpage, $peer) && !str_contains($peerpage, $ownedmarker) && !str_contains($peerpage, s($grouptext)),
            'The native Assistant conversation page exposed a peer’s data or did not resume the owner’s own citation.');
    }

    \core\session\manager::set_user($admin);
    $module = ['id' => $practiceid];
    $availability = $DB->get_field('course_modules', 'availability', $module, MUST_EXIST);
    $DB->set_field('course_modules', 'availability', json_encode(\core_availability\tree::get_root_json([
        \availability_group\condition::get_json($groupid),
    ]), JSON_THROW_ON_ERROR), $module);
    rebuild_course_cache($course->id, true);
    try {
        \core\session\manager::set_user($member);
        activity::require_view($practiceid);
        // Model the database state seen by a request that already cached the actor's native group membership.
        $DB->delete_records('groups_members', ['groupid' => $groupid, 'userid' => $member->id]);
        activity::require_view($practiceid);
        $check(conversation_history::read($practiceid) === [], 'Cached Assistant access exposed history after losing its native group.');
    } finally {
        \core\session\manager::set_user($admin);
        groups_add_member($groupid, $member->id);
        $DB->set_field('course_modules', 'availability', $availability, $module);
        rebuild_course_cache($course->id, true);
    }

    require_once($CFG->libdir . '/questionlib.php');
    \core\session\manager::set_user($admin);
    $bank = \core_question\local\bank\question_bank_helper::create_default_open_instance($course, 'History fixture question bank');
    $category = question_get_default_category(context_module::instance($bank->id)->id, true);
    $questionid = quiz_builder::create_question($course->id, $category, [
        'name' => 'Synthetic live quiz check', 'qtype' => 'truefalse', 'questiontext' => 'Is 2 + 2 = 4?',
        'mark' => 1.0, 'defaultmark' => 1.0, 'correctanswer' => true,
        'feedbacktrue' => '', 'feedbackfalse' => '', 'generalfeedback' => '',
    ], plaintext: true);
    $quiz = \core\test\testing_util::get_data_generator()->get_plugin_generator('mod_quiz')->create_instance([
        'course' => $course->id, 'name' => 'History fixture active assessment', 'grade' => 10,
        'timeopen' => time() - MINSECS, 'timeclose' => time() + HOURSECS,
    ]);
    quiz_add_quiz_question($questionid, $quiz);
    quiz_settings::create($quiz->id)->get_grade_calculator()->recompute_quiz_sumgrades();
    try {
        \core\session\manager::set_user($member);
        $check(!conversation_history::read($practiceid), 'Protected assessments allowed a learner to replay stored citations.');
        if (getenv('RAYESH_FIXTURE_ASSISTANT_HTTP') === '1') {
            $protected = $request($httpmember, $url);
            $check(!str_contains($protected, $ownedmarker) && !str_contains($protected, s($grouptext)),
                'The native Assistant page displayed earlier private turns during an active protected assessment.');
        }
    } finally {
        \core\session\manager::set_user($admin);
        set_coursemodule_visible($quiz->cmid, 0);
    }

    \core\session\manager::set_user($admin);
    groups_remove_member($groupid, $member->id);
    try {
        \core\session\manager::set_user($member);
        $redacted = conversation_history::read($practiceid);
        $check($redacted[0]['question'] === $ownedmarker && $redacted[0]['response'] === answer::outcome('historyrestricted', 'practice'),
            'A permission change left historical evidence visible.');
        if (getenv('RAYESH_FIXTURE_ASSISTANT_HTTP') === '1') {
            $redactedpage = $request($httpmember, $url);
            $check(str_contains($redactedpage, $ownedmarker) && !str_contains($redactedpage, s($grouptext)),
                'The ordinary native page did not redact withdrawn group citations.');
        }
        if (getenv('RAYESH_FIXTURE_TEST_ASSISTANT_PRIVACY') === '1') {
            fixture_assistant_history_privacy($member, $outsider, $practice, $explain, $ownedmarker, $peer, $otheractivity, $grouptext,
                $check);
        }
    } finally {
        \core\session\manager::set_user($admin);
        groups_add_member($groupid, $member->id);
    }
    conversation_history::purge_expired();
    $after = processing_client::operations((int) $course->id);
    $check(!$DB->record_exists($table, ['assistantid' => $practice->instance, 'question' => $expired])
        && $before === $after && !str_contains(json_encode($after, JSON_THROW_ON_ERROR), $ownedmarker),
        'Expiry left retained content or asking created a backend job or personal operational diagnostic.');
    echo "Assistant history remained private to the learner and activity, redacted revoked citations, and purged expired turns.\n";
}

/** Exercise real Moodle privacy discovery, scoped export and deletion with the original audience revoked. */
function fixture_assistant_history_privacy(
    stdClass $member,
    stdClass $outsider,
    stdClass $practice,
    stdClass $explain,
    string $ownedmarker,
    string $peer,
    string $otheractivity,
    string $grouptext,
    callable $check,
): void {
    global $DB;

    \core\session\manager::set_user(get_admin());
    $component = 'mod_rayeshassistant';
    $context = context_module::instance($practice->coursemodule);
    $othercontext = context_module::instance($explain->coursemodule);
    $contexts = array_map('intval', provider::get_contexts_for_userid($member->id)->get_contextids());
    $users = new userlist($context, $component);
    provider::get_users_in_context($users);
    $check(!array_diff([$context->id, $othercontext->id], $contexts)
        && !array_diff([$member->id, $outsider->id], $users->get_userids()), 'Moodle Privacy did not discover both owned activity contexts.');
    $approved = new approved_contextlist($member, $component, [$context->id]);
    provider::export_user_data($approved);
    $archive = new ZipArchive();
    $check($archive->open(writer::with_context($context)->finalise_content()) === true, 'Moodle did not create an assistant history export.');
    $data = '';
    for ($index = 0; $index < $archive->numFiles; $index++) {
        if (str_ends_with($archive->getNameIndex($index), 'data.json')) {
            $data .= $archive->getFromIndex($index);
        }
    }
    $archive->close();
    $check(str_contains($data, $ownedmarker) && !str_contains($data, $peer) && !str_contains($data, $otheractivity)
        && !str_contains($data, $grouptext), 'Moodle Privacy exported a peer question, another activity, or revoked native evidence.');
    provider::delete_data_for_user($approved);
    $table = conversation_history::TABLE;
    $check(!$DB->record_exists($table, ['assistantid' => $practice->instance, 'userid' => $member->id])
        && $DB->record_exists($table, ['assistantid' => $practice->instance, 'userid' => $outsider->id])
        && $DB->record_exists($table, ['assistantid' => $explain->instance, 'userid' => $member->id]),
        'Moodle Privacy deletion did not preserve the approved learner/activity boundary.');
    echo "Moodle Privacy exported and erased only the approved learner’s Assistant history.\n";
}
