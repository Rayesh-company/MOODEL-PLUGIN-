<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore;

use context_course;
use moodle_exception;
use moodle_url;
use stdClass;

/** Links authorized users to Moodle's academic reports without copying learner data. */
final class assessment_reports {
    /**
     * Determines whether the course navigation should expose the academic reports page.
     *
     * @param stdClass $course native course
     * @return bool a report is available at course scope
     */
    public static function has_course_link(stdClass $course): bool {
        $context = context_course::instance($course->id);
        return (int) $course->id !== (int) SITEID && (is_enrolled($context, null, '', true) || is_viewing($context))
            && (self::marks_link($course) !== null || has_capability('mod/quiz:viewreports', $context));
    }

    /**
     * Returns only links the current user can follow. Moodle applies native separate-group and user filters.
     *
     * @param stdClass $course native course
     * @return array{marks:?moodle_url,responses:array} native report destinations
     */
    public static function links(stdClass $course): array {
        global $DB;

        $context = context_course::instance($course->id);
        if ((int) $course->id === (int) SITEID || (!is_enrolled($context, null, '', true) && !is_viewing($context))) {
            throw new moodle_exception('studiounavailable', 'local_rayeshcore');
        }
        $responses = [];
        $reportplugins = \core_component::get_plugin_list('quiz');
        $reportcap = isset($reportplugins['responses'])
            ? $DB->get_field('quiz_reports', 'capability', ['name' => 'responses']) ?: 'mod/quiz:viewreports'
            : null;
        $modules = get_fast_modinfo($course)->get_cms();
        $publications = $DB->get_records_sql(
            "SELECT pub.id, pub.nativecmid, pub.nativeinstanceid
               FROM {local_rayeshcore_publications} pub
               JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
              WHERE p.courseid = :courseid AND pub.component = :component AND pub.status IN (:active, :legacy)
           ORDER BY pub.timecreated DESC, pub.id DESC",
            ['courseid' => $course->id, 'component' => 'mod_quiz', 'active' => 'published',
                'legacy' => artifact_registry::LEGACY_PROVENANCE],
        );
        $groupedquiz = false;
        foreach ($publications as $publication) {
            $cm = $modules[(int) $publication->nativecmid] ?? null;
            if (!$cm || $cm->modname !== 'quiz' || (int) $cm->instance !== (int) $publication->nativeinstanceid
                    || $cm->deletioninprogress) {
                continue;
            }
            $groupedquiz = $groupedquiz || (int) $cm->groupmode === SEPARATEGROUPS;
            if ($reportcap && $cm->uservisible && has_capability($reportcap, $cm->context)) {
                $responses[(int) $cm->id] = [
                    'name' => $cm->name,
                    'url' => new moodle_url('/mod/quiz/report.php', ['id' => $cm->id, 'mode' => 'responses']),
                ];
            }
        }
        return ['marks' => self::marks_link($course, $groupedquiz), 'responses' => $responses];
    }

    /**
     * Chooses the native grader report for authorized staff or the user's own report for learners.
     *
     * @param stdClass $course Moodle course
     * @param bool $groupedquiz a published Rayesh Quiz uses separate groups
     * @return moodle_url|null eligible report destination
     */
    private static function marks_link(stdClass $course, bool $groupedquiz = false): ?moodle_url {
        $context = context_course::instance($course->id);
        if (has_capability('moodle/grade:viewall', $context)) {
            if (!has_capability('gradereport/grader:view', $context)
                    || ($groupedquiz && (int) groups_get_course_groupmode($course) !== SEPARATEGROUPS
                        && !has_capability('moodle/site:accessallgroups', $context))) {
                return null;
            }
            return new moodle_url('/grade/report/grader/index.php', ['id' => $course->id]);
        }
        if ($course->showgrades && has_all_capabilities(['gradereport/user:view', 'moodle/grade:view'], $context)) {
            return new moodle_url('/grade/report/user/index.php', ['id' => $course->id]);
        }
        return null;
    }
}
