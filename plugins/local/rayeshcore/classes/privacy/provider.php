<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\privacy;

use context;
use context_course;
use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;

/** Course-scoped privacy operations for Rayesh Studio. */
final class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\core_userlist_provider {
    /** @var string Relationship of a revision to the native course. */
    private const REVISION_COURSE = 'JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
                                    JOIN {local_rayeshcore_packages} p ON p.id = a.packageid';

    /** @var string Relationship of an approval to the native course. */
    private const APPROVAL_COURSE = 'JOIN {local_rayeshcore_artifact_revs} r ON r.id = approval.revisionid '
        . self::REVISION_COURSE;

    /** @var array Tables holding attribution and the fields safe to export to the attributed actor. */
    private const RECORDS = [
        'sources' => [
            'from' => '{local_rayeshcore_source_revs} s', 'course' => 's.courseid', 'actor' => 's.registeredby',
            'fields' => 's.id, s.cmid, s.filename, s.mimetype, s.filesize, s.purpose, s.classification, s.coverage, s.timecreated',
        ],
        'withdrawals' => [
            'from' => '{local_rayeshcore_source_revs} s', 'course' => 's.courseid', 'actor' => 's.withdrawnby',
            'fields' => 's.id, s.cmid, s.withdrawnreason, s.timewithdrawn',
        ],
        'packages' => [
            'from' => '{local_rayeshcore_packages} p', 'course' => 'p.courseid', 'actor' => 'p.createdby',
            'fields' => 'p.id, p.name, p.objective, p.timecreated',
        ],
        'artifacts' => [
            'from' => '{local_rayeshcore_artifacts} a JOIN {local_rayeshcore_packages} p ON p.id = a.packageid',
            'course' => 'p.courseid', 'actor' => 'a.createdby', 'fields' => 'a.id, a.packageid, a.kind, a.title, a.timecreated',
        ],
        'revisions' => [
            'from' => '{local_rayeshcore_artifact_revs} r ' . self::REVISION_COURSE,
            'course' => 'p.courseid', 'actor' => 'r.createdby',
            'fields' => 'r.id, r.artifactid, r.revisionno, r.payloadjson, r.sourcejson, r.provenance, r.timecreated',
        ],
        'approvals' => [
            'from' => '{local_rayeshcore_approvals} approval ' . self::APPROVAL_COURSE,
            'course' => 'p.courseid', 'actor' => 'approval.approvedby',
            'fields' => 'approval.id, approval.revisionid, approval.timecreated',
        ],
        'releases' => [
            'from' => '{local_rayeshcore_release_auths} auth
                       JOIN {local_rayeshcore_approvals} approval ON approval.id = auth.approvalid ' . self::APPROVAL_COURSE,
            'course' => 'p.courseid', 'actor' => 'auth.authorizedby',
            'fields' => 'auth.id, auth.approvalid, auth.settingsjson, auth.timecreated',
        ],
        'jobs' => [
            'from' => '{local_rayeshcore_jobs} j', 'course' => 'j.courseid', 'actor' => 'j.userid',
            'fields' => 'j.id, j.sourceid, j.packageid, j.configuration, j.revisionid, j.state, j.timecreated, j.timemodified',
        ],
        'publications' => [
            'from' => '{local_rayeshcore_publications} pub
                       JOIN {local_rayeshcore_artifact_revs} r ON r.id = pub.revisionid ' . self::REVISION_COURSE,
            'course' => 'p.courseid', 'actor' => 'r.createdby',
            'fields' => 'pub.id, pub.revisionid, pub.component, pub.nativecmid, pub.nativeinstanceid, pub.status, pub.timecreated',
        ],
    ];

    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $tables = [
            'local_rayeshcore_source_revs' => ['sources', ['registeredby' => 'actor', 'withdrawnby' => 'actor',
                'filename' => 'source', 'filepath' => 'source', 'nativehash' => 'source', 'fingerprint' => 'source',
                'coverage' => 'source', 'timecreated' => 'time', 'timewithdrawn' => 'time', 'withdrawnreason' => 'state']],
            'local_rayeshcore_packages' => ['packages', ['createdby' => 'actor', 'name' => 'content', 'objective' => 'content',
                'timecreated' => 'time']],
            'local_rayeshcore_artifacts' => ['artifacts', ['createdby' => 'actor', 'title' => 'content', 'timecreated' => 'time',
                'legacysessionid' => 'related']],
            'local_rayeshcore_artifact_revs' => ['revisions', ['createdby' => 'actor', 'payloadjson' => 'content',
                'sourcejson' => 'source', 'contenthash' => 'content', 'timecreated' => 'time']],
            'local_rayeshcore_source_links' => ['links', ['sourceid' => 'related', 'revisionid' => 'related']],
            'local_rayeshcore_approvals' => ['approvals', ['approvedby' => 'actor', 'revisionid' => 'related',
                'contenthash' => 'content', 'timecreated' => 'time']],
            'local_rayeshcore_release_auths' => ['releases', ['authorizedby' => 'actor', 'approvalid' => 'related',
                'settingsjson' => 'settings', 'timecreated' => 'time']],
            'local_rayeshcore_jobs' => ['jobs', ['userid' => 'actor', 'sourceid' => 'source', 'configuration' => 'settings',
                'state' => 'state', 'requestkey' => 'handle', 'backendid' => 'handle', 'timecreated' => 'time']],
            'local_rayeshcore_publications' => ['publications', ['revisionid' => 'related', 'approvalid' => 'related',
                'nativecmid' => 'related', 'nativeinstanceid' => 'related', 'status' => 'state', 'timecreated' => 'time']],
            'local_rayeshcore_erasure' => ['erasure', ['requestkey' => 'handle', 'attempts' => 'state', 'timecompleted' => 'time']],
        ];
        foreach ($tables as $table => [$label, $fields]) {
            $collection->add_database_table($table, array_map(static fn(string $key): string => 'privacy:metadata:' . $key, $fields),
                'privacy:metadata:table:' . $label);
        }
        $collection->add_external_location_link('rayesh_processing', [
            'course' => 'privacy:metadata:related',
            'request' => 'privacy:metadata:handle',
            'intent' => 'privacy:metadata:externalintent',
            'result' => 'privacy:metadata:externalresult',
        ], 'privacy:metadata:external');
        return $collection;
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contexts = new contextlist();
        foreach (self::RECORDS as $entry) {
            $contexts->add_from_sql(
                "SELECT ctx.id FROM {$entry['from']} JOIN {context} ctx ON ctx.instanceid = {$entry['course']}
                  WHERE ctx.contextlevel = :level AND {$entry['actor']} = :actor",
                ['level' => CONTEXT_COURSE, 'actor' => $userid],
            );
        }
        return $contexts;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist): void {
        $context = $userlist->get_context();
        if (!$context instanceof context_course) {
            return;
        }
        foreach (self::RECORDS as $entry) {
            $userlist->add_from_sql('actorid',
                "SELECT {$entry['actor']} AS actorid FROM {$entry['from']}
                  WHERE {$entry['course']} = :courseid AND {$entry['actor']} > 0", ['courseid' => $context->instanceid]);
        }
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist): void {
        global $DB;

        foreach ($contextlist as $context) {
            if (!$context instanceof context_course) {
                continue;
            }
            foreach (self::RECORDS as $group => $entry) {
                $rows = $DB->get_recordset_sql("SELECT {$entry['fields']} FROM {$entry['from']}
                    WHERE {$entry['course']} = :courseid AND {$entry['actor']} = :actor", [
                    'courseid' => $context->instanceid, 'actor' => $contextlist->get_user()->id,
                ]);
                try {
                    foreach ($rows as $record) {
                        foreach (['timecreated', 'timemodified', 'timewithdrawn'] as $timestamp) {
                            if (isset($record->$timestamp)) {
                                $record->$timestamp = transform::datetime($record->$timestamp);
                            }
                        }
                        $path = [get_string('pluginname', 'local_rayeshcore'), $group, (string) $record->id];
                        writer::with_context($context)->export_data($path, $record);
                    }
                } finally {
                    $rows->close();
                }
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(context $context): void {
        if ($context instanceof context_course) {
            user_erasure::erase((int) $context->instanceid, null);
        }
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist): void {
        foreach ($contextlist as $context) {
            if ($context instanceof context_course) {
                user_erasure::erase((int) $context->instanceid, [(int) $contextlist->get_user()->id]);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist): void {
        $context = $userlist->get_context();
        if ($context instanceof context_course && $userlist->get_userids()) {
            user_erasure::erase((int) $context->instanceid, $userlist->get_userids());
        }
    }
}
