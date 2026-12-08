<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

namespace local_aiquizgen\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_multiple_structure;
use core_external\external_value;
use context_course;
use local_aiquizgen\ai_service;
use local_aiquizgen\course_source_files;
use local_aiquizgen\legacy_workflow;
use local_aiquizgen\text_extractor;
use moodle_exception;
use stdClass;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/externallib.php');

/**
 * External API to generate questions via the configured provider route.
 */
class generate_questions extends external_api {

    private const SOURCE_EXCERPT_CHARS = 6000;

    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'courseid' => new external_value(PARAM_INT, 'Course ID', VALUE_REQUIRED),
            'prompt' => new external_value(PARAM_RAW, 'Teacher custom prompt or instructions', VALUE_DEFAULT, ''),
            'fileids' => new external_multiple_structure(
                new external_value(PARAM_INT, 'Stored file ID'),
                'List of file IDs to use as context',
                VALUE_DEFAULT,
                []
            ),
            'qcount' => new external_value(PARAM_INT, 'Number of questions', VALUE_DEFAULT, 10),
            'difficulty' => new external_value(PARAM_ALPHAEXT, 'Difficulty level', VALUE_DEFAULT, 'analytical'),
            'qtypes' => new external_multiple_structure(
                new external_value(PARAM_ALPHAEXT, 'Question type'),
                'Allowed question types',
                VALUE_DEFAULT,
                ['multichoice', 'truefalse', 'shortanswer', 'essay', 'match']
            ),
            'lang' => new external_value(PARAM_ALPHA, 'Language', VALUE_DEFAULT, 'fa'),
        ]);
    }

    public static function execute(int $courseid, string $prompt, array $fileids, int $qcount, string $difficulty, array $qtypes, string $lang): array {
        global $USER, $DB;

        $params = self::validate_parameters(self::execute_parameters(), [
            'courseid' => $courseid,
            'prompt' => $prompt,
            'fileids' => $fileids,
            'qcount' => $qcount,
            'difficulty' => $difficulty,
            'qtypes' => $qtypes,
            'lang' => $lang,
        ]);

        $context = context_course::instance($params['courseid']);
        self::validate_context($context);
        require_capability('local/aiquizgen:generate', $context);
        legacy_workflow::require_available();
        if ($params['fileids'] === []) {
            throw new moodle_exception('source_required', 'local_aiquizgen');
        }

        // Fetch course metadata to strictly anchor AI generation to the academic discipline.
        $course = $DB->get_record('course', ['id' => $params['courseid']], '*', MUST_EXIST);
        $coursename = format_string($course->fullname, true, ['context' => $context]);
        $coursesummary = clean_text($course->summary, FORMAT_HTML);

        $files = course_source_files::resolve($params['courseid'], $params['fileids']);
        $hasstudio = (bool) get_config('local_rayeshcore', 'version');
        $excerpts = [];
        foreach ($files as $file) {
            $filename = $file->get_filename();
            $ispdf = strtolower(pathinfo($filename, PATHINFO_EXTENSION)) === 'pdf';
            try {
                if ($hasstudio &&
                        (\local_rayeshcore\source_preparation::is_media($file->get_mimetype(), $file->get_filename())
                        || \local_rayeshcore\source_preparation::uses_ocr($file->get_filename()))) {
                    $extracted = \local_rayeshcore\source_preparation::quiz_text($courseid, $file);
                    if ($ispdf) {
                        $extracted = text_extractor::clean_text($extracted, self::SOURCE_EXCERPT_CHARS);
                        if ($extracted === '') {
                            $extracted = text_extractor::extract_text($file, self::SOURCE_EXCERPT_CHARS);
                        }
                    }
                } else {
                    $extracted = text_extractor::extract_text($file, self::SOURCE_EXCERPT_CHARS);
                }
            } catch (\file_exception) {
                throw new moodle_exception('source_extraction_failed', 'local_aiquizgen', '', $filename);
            }
            if (trim($extracted) === '') {
                if ($hasstudio && $ispdf && $file->get_component() === 'mod_resource' && has_all_capabilities(
                        ['local/rayeshcore:usestudio', 'local/rayeshcore:manageartifacts'], $context)) {
                    throw new moodle_exception('source_pdf_preparation_required', 'local_aiquizgen', '', $filename);
                }
                throw new moodle_exception('source_extraction_failed', 'local_aiquizgen', '', $filename);
            }
            $excerpts[] = "--- File: " . $filename . " ---\n" . $extracted;
        }
        $resourcetext = implode("\n\n", $excerpts);

        // Build prompt for the configured provider route.
        $systemprompt = ai_service::build_system_prompt(
            $resourcetext,
            $params['prompt'],
            $params['qcount'],
            $params['difficulty'],
            $params['qtypes'],
            $params['lang'],
            $coursename,
            $coursesummary
        );

        // Track generation session in database.
        $session = new stdClass();
        $session->courseid = $params['courseid'];
        $session->userid = $USER->id;
        $session->prompt = $params['prompt'];
        $session->difficulty = $params['difficulty'];
        $session->qtypes = implode(',', $params['qtypes']);
        $session->targetqcount = $params['qcount'];
        $session->status = 'generating';
        $session->timecreated = time();
        $session->timemodified = time();
        $sessionid = legacy_workflow::write_sessions($session->courseid,
            static fn() => $DB->insert_record('local_aiquizgen_sessions', $session));

        $mastrapayload = [
            'courseId' => $params['courseid'],
            'courseName' => $coursename,
            'courseSummary' => $coursesummary,
            'teacherId' => $USER->id,
            'teacherPrompt' => $params['prompt'],
            'difficulty' => $params['difficulty'],
            'questionCount' => $params['qcount'],
            'questionTypes' => $params['qtypes'],
            'resourceTexts' => $excerpts,
            'language' => $params['lang'],
        ];

        try {
            $questions = ai_service::execute_generation($mastrapayload, $systemprompt);
        } catch (moodle_exception $exception) {
            legacy_workflow::write_sessions($session->courseid, static function () use ($DB, $session, $sessionid): void {
                $DB->set_field('local_aiquizgen_sessions', 'status', 'failed', [
                    'id' => $sessionid, 'courseid' => $session->courseid, 'userid' => $session->userid, 'status' => 'generating',
                ]);
            });
            throw $exception;
        }

        legacy_workflow::write_sessions($session->courseid, static function () use ($DB, $session, $sessionid, $questions): void {
            $scope = ['id' => $sessionid, 'courseid' => $session->courseid, 'userid' => $session->userid, 'status' => 'generating'];
            if (!$DB->record_exists('local_aiquizgen_sessions', $scope)) {
                throw new moodle_exception('privacy:sessionerased', 'local_aiquizgen');
            }
            foreach ($questions as $question) {
                $DB->insert_record('local_aiquizgen_questions', (object) [
                    'sessionid' => $sessionid,
                    'qtype' => $question['qtype'] ?? 'multichoice',
                    'questiontext' => $question['questiontext'] ?? '',
                    'questiondata' => json_encode($question),
                    'editedbyuser' => 0,
                    'repromptcount' => 0,
                    'timecreated' => time(),
                    'timemodified' => time(),
                ]);
            }
            $DB->set_field('local_aiquizgen_sessions', 'status', 'ready', $scope);
        });

        return [
            'status' => true,
            'sessionid' => $sessionid,
            'questionsjson' => json_encode($questions),
            'count' => count($questions),
        ];
    }

    public static function execute_returns(): external_function_parameters {
        return new external_function_parameters([
            'status' => new external_value(PARAM_BOOL, 'Status'),
            'sessionid' => new external_value(PARAM_INT, 'Session ID'),
            'questionsjson' => new external_value(PARAM_RAW, 'JSON encoded list of questions'),
            'count' => new external_value(PARAM_INT, 'Number of questions generated'),
        ]);
    }
}
