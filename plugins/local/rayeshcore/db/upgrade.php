<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/**
 * Add Artifact records to existing Rayesh installations.
 *
 * @param int $oldversion applied plugin version
 * @return bool upgrade completed
 */
function xmldb_local_rayeshcore_upgrade($oldversion): bool {
    global $DB;

    if ($oldversion < 2026120101) {
        $manager = $DB->get_manager();
        $tables = [
            'local_rayeshcore_packages',
            'local_rayeshcore_artifacts',
            'local_rayeshcore_artifact_revs',
            'local_rayeshcore_approvals',
            'local_rayeshcore_publications',
        ];
        foreach ($tables as $tablename) {
            if (!$manager->table_exists($tablename)) {
                $manager->install_one_table_from_xmldb_file(__DIR__ . '/schema/2026120101.xml', $tablename, true);
            }
        }
        upgrade_plugin_savepoint(true, 2026120101, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120102) {
        $manager = $DB->get_manager();
        $tablename = 'local_rayeshcore_jobs';
        if (!$manager->table_exists($tablename)) {
            $manager->install_one_table_from_xmldb_file(__DIR__ . '/schema/2026120102.xml', $tablename);
        }
        upgrade_plugin_savepoint(true, 2026120102, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120103) {
        upgrade_plugin_savepoint(true, 2026120103, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120104) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_rayeshcore_jobs');
        $fields = [
            new xmldb_field('packageid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'sourceid'),
            new xmldb_field('configuration', XMLDB_TYPE_TEXT, null, null, null, null, null, 'packageid'),
            new xmldb_field('revisionid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'configuration'),
        ];
        foreach ($fields as $field) {
            if (!$manager->field_exists($table, $field)) {
                $manager->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120104, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120105) {
        $manager = $DB->get_manager();
        $tablename = 'local_rayeshcore_release_auths';
        if (!$manager->table_exists($tablename)) {
            $manager->install_one_table_from_xmldb_file(__DIR__ . '/schema/2026120105.xml', $tablename);
        }
        upgrade_plugin_savepoint(true, 2026120105, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120106) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_rayeshcore_publications');
        $field = new xmldb_field('nativehash', XMLDB_TYPE_CHAR, '64', null, null, null, null, 'status');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026120106, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120107) {
        $manager = $DB->get_manager();
        $sources = new xmldb_table('local_rayeshcore_source_revs');
        $fields = [
            new xmldb_field('timechecked', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'timecreated'),
            new xmldb_field('timewithdrawn', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'timechecked'),
            new xmldb_field('withdrawnreason', XMLDB_TYPE_CHAR, '24', null, null, null, null, 'timewithdrawn'),
            new xmldb_field('withdrawnby', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'withdrawnreason'),
        ];
        foreach ($fields as $field) {
            if (!$manager->field_exists($sources, $field)) {
                $manager->add_field($sources, $field);
            }
        }
        $index = new xmldb_index('reconcile', XMLDB_INDEX_NOTUNIQUE, ['timewithdrawn', 'timechecked']);
        if (!$manager->index_exists($sources, $index)) {
            $manager->add_index($sources, $index);
        }
        $links = 'local_rayeshcore_source_links';
        if (!$manager->table_exists($links)) {
            $manager->install_one_table_from_xmldb_file(__DIR__ . '/schema/2026120107.xml', $links);
        }
        $revisions = $DB->get_recordset_sql(
            "SELECT r.id, r.sourcejson, p.courseid
               FROM {local_rayeshcore_artifact_revs} r
               JOIN {local_rayeshcore_artifacts} a ON a.id = r.artifactid
               JOIN {local_rayeshcore_packages} p ON p.id = a.packageid
              WHERE r.provenance = :provenance",
            ['provenance' => 'source_linked'],
        );
        try {
            foreach ($revisions as $revision) {
                $sourceids = json_decode($revision->sourcejson, true);
                foreach (is_array($sourceids) ? $sourceids : [] as $sourceid) {
                    $link = ['sourceid' => $sourceid, 'revisionid' => $revision->id];
                    if (is_int($sourceid) && $DB->record_exists('local_rayeshcore_source_revs', [
                        'id' => $sourceid, 'courseid' => $revision->courseid,
                    ]) && !$DB->record_exists($links, $link)) {
                        $DB->insert_record($links, $link);
                    }
                }
            }
        } finally {
            $revisions->close();
        }
        upgrade_plugin_savepoint(true, 2026120107, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120108) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_rayeshcore_erasure');
        if (!$manager->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('requestkey', XMLDB_TYPE_CHAR, '48');
            $table->add_field('attempts', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL, null, '0');
            $table->add_field('nextattempt', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('timecompleted', XMLDB_TYPE_INTEGER, '10');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('due', XMLDB_INDEX_NOTUNIQUE, ['timecompleted', 'nextattempt']);
            $manager->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026120108, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120109) {
        $manager = $DB->get_manager();
        foreach (['local_rayeshcore_jobs', 'local_rayeshcore_erasure'] as $name) {
            $table = new xmldb_table($name);
            $field = new xmldb_field('processingorigin', XMLDB_TYPE_CHAR, '36', null, null, null, null, 'requestkey');
            if (!$manager->field_exists($table, $field)) {
                $manager->add_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120109, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120110) {
        $tablename = 'local_rayeshcore_restore_links';
        $manager = $DB->get_manager();
        if (!$manager->table_exists($tablename)) {
            $manager->install_one_table_from_xmldb_file(__DIR__ . '/schema/2026120110.xml', $tablename);
        }
        upgrade_plugin_savepoint(true, 2026120110, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120111) {
        $table = new xmldb_table('local_rayeshcore_restore_links');
        $manager = $DB->get_manager();
        foreach (['filepath', 'filename'] as $name) {
            $field = new xmldb_field($name);
            if ($manager->field_exists($table, $field)) {
                $manager->drop_field($table, $field);
            }
        }
        upgrade_plugin_savepoint(true, 2026120111, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120112) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_rayeshcore_jobs');
        $field = new xmldb_field('workload', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'quiz', 'backendid');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026120112, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120113) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_rayeshcore_jobs');
        $index = new xmldb_index('workloaddispatch', XMLDB_INDEX_NOTUNIQUE, ['workload', 'state', 'nextdispatch']);
        if (!$manager->index_exists($table, $index)) {
            $manager->add_index($table, $index);
        }
        upgrade_plugin_savepoint(true, 2026120113, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120114) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('local_rayeshcore_knowledge');
        if (!$manager->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            foreach (['courseid', 'publicationid', 'revisionid', 'sourceid'] as $name) {
                $table->add_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            }
            foreach (['fingerprint' => '64', 'processingorigin' => '36', 'state' => '16'] as $name => $length) {
                $table->add_field($name, XMLDB_TYPE_CHAR, $length, null, XMLDB_NOTNULL);
            }
            $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_index('publication', XMLDB_INDEX_UNIQUE, ['publicationid']);
            $table->add_index('course_state', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'state']);
            $manager->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026120114, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120115) {
        upgrade_plugin_savepoint(true, 2026120115, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026120116) {
        upgrade_plugin_savepoint(true, 2026120116, 'local', 'rayeshcore');
    }

    if ($oldversion < 2026121000) {
        // Remove vectors written under the old model-dependent cache keys.
        \cache::make('local_rayeshcore', 'avalaivectors')->purge();
        upgrade_plugin_savepoint(true, 2026121000, 'local', 'rayeshcore');
    }

    return true;
}
