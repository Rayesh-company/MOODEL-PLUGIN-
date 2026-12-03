<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_aiquizgen {
    /** Test-only provider that resolves after Moodle has erased the pending session. */
    final class ai_service {
        public static function build_system_prompt(mixed ...$args): string {
            return 'Synthetic prompt.';
        }

        public static function execute_generation(array $payload, string $systemprompt): array {
            ($GLOBALS['erase_pending_fixture_session'])();
            return [['qtype' => 'essay', 'questiontext' => 'Synthetic late result.']];
        }
    }
}

namespace {
    use core_privacy\local\request\approved_contextlist;
    use local_aiquizgen\external\generate_questions;
    use local_aiquizgen\privacy\provider;

    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    define('CLI_SCRIPT', true);
    require getcwd() . '/config.php';
    require_once($CFG->dirroot . '/course/lib.php');

    if ($CFG->wwwroot !== 'http://127.0.0.1:8093' || $SITE->shortname !== 'rayesh-p0-001'
            || !getenv('RAYESH_FIXTURE_ADMIN_PASSWORD') || get_config('local_rayeshcore', 'version')) {
        throw new RuntimeException('Run this fixture only in a standalone Rayesh qualification instance.');
    }

    $generator = \core\test\testing_util::get_data_generator();
    $admin = get_admin();
    \core\session\manager::set_user($admin);
    $suffix = bin2hex(random_bytes(5));
    $course = $generator->create_course(['shortname' => 'rayesh-privacy-late-' . $suffix]);
    $teacher = $generator->create_user(['username' => 'rayesh-privacy-late-' . $suffix]);
    $id = null;

    try {
        $generator->enrol_user($teacher->id, $course->id, 'editingteacher');
        $module = $generator->create_module('resource', ['course' => $course->id, 'defaultfilename' => 'fixture.txt']);
        $file = get_file_storage()->get_file(
            context_module::instance($module->cmid)->id, 'mod_resource', 'content', 0, '/', 'fixture.txt',
        );
        $scope = ['courseid' => $course->id, 'userid' => $teacher->id];
        $erase_pending_fixture_session = static function () use ($DB, $course, $teacher, $scope, &$id): void {
            $id = $DB->get_field('local_aiquizgen_sessions', 'id', $scope, MUST_EXIST);
            provider::delete_data_for_user(new approved_contextlist($teacher, 'local_aiquizgen', [context_course::instance($course->id)->id]));
        };
        \core\session\manager::set_user($teacher);
        $rejected = false;
        try {
            generate_questions::execute($course->id, 'Use the synthetic notes.', [$file->get_id()], 1, 'analytical', ['essay'], 'en');
        } catch (moodle_exception $exception) {
            if ($exception->errorcode !== 'privacy:sessionerased') {
                throw $exception;
            }
            $rejected = true;
        }
        if (!$rejected || !$id || $DB->record_exists('local_aiquizgen_sessions', $scope)
                || $DB->record_exists('local_aiquizgen_questions', ['sessionid' => $id])) {
            throw new RuntimeException('A late standalone provider response recreated data erased by Moodle Privacy.');
        }
        echo "Standalone generation privacy race fixture passed.\n";
    } finally {
        \core\session\manager::set_user($admin);
        if ($id) {
            $DB->delete_records('local_aiquizgen_questions', ['sessionid' => $id]);
        }
        $DB->delete_records('local_aiquizgen_sessions', ['courseid' => $course->id]);
        delete_course($course, false);
        delete_user($teacher);
    }
}
