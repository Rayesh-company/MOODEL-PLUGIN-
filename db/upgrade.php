<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

/** Upgrade local_aiquizgen in place. */
function xmldb_local_aiquizgen_upgrade(int $oldversion): bool {
    global $DB;

    if ($oldversion < 2026121201) {
        $conditions = ['plugin' => 'local_aiquizgen', 'name' => 'avalai_api_key'];
        $key = $DB->get_field('config_plugins', 'value', $conditions);
        if (is_string($key) && hash('sha256', $key) === \local_aiquizgen\ai_service::RETIRED_AVALAI_KEY_HASH) {
            unset_config('avalai_api_key', 'local_aiquizgen');
        }
        upgrade_plugin_savepoint(true, 2026121201, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121203) {
        $table = new xmldb_table('local_aiquizgen_mpsource');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('notebookid', XMLDB_TYPE_CHAR, '128', null, XMLDB_NOTNULL);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('storedfileid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid_fk', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('notebook_revision', XMLDB_INDEX_UNIQUE, ['courseid', 'notebookid', 'storedfileid', 'contenthash']);
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121203, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121204) {
        $dbman = $DB->get_manager();
        $output = new xmldb_table('local_aiquizgen_mpoutput');
        $output->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $output->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $output->add_field('notebookid', XMLDB_TYPE_CHAR, '128', null, XMLDB_NOTNULL);
        $output->add_field('transformationid', XMLDB_TYPE_CHAR, '128', null, XMLDB_NOTNULL);
        $output->add_field('definitionrev', XMLDB_TYPE_CHAR, '128', null, XMLDB_NOTNULL);
        $output->add_field('modelid', XMLDB_TYPE_CHAR, '128');
        $output->add_field('title', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $output->add_field('body', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        $output->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $output->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $output->add_key('courseid_fk', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $output->add_index('course_notebook', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'notebookid']);
        if (!$dbman->table_exists($output)) {
            $dbman->create_table($output);
        }
        $dependency = new xmldb_table('local_aiquizgen_mpdep');
        $dependency->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $dependency->add_field('outputid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $dependency->add_field('referenceid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $dependency->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL);
        $dependency->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $dependency->add_key('outputid_fk', XMLDB_KEY_FOREIGN, ['outputid'], 'local_aiquizgen_mpoutput', ['id']);
        $dependency->add_index('output_reference', XMLDB_INDEX_UNIQUE, ['outputid', 'referenceid']);
        if (!$dbman->table_exists($dependency)) {
            $dbman->create_table($dependency);
        }
        upgrade_plugin_savepoint(true, 2026121204, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121300) {
        $table = new xmldb_table('local_aiquizgen_mpexport');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('outputid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('sectionid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('resourcerev', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('bodyhash', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('timereleased', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid_fk', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('output_lookup', XMLDB_INDEX_UNIQUE, ['outputid']);
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121300, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121301) {
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_aiquizgen_mpdep');
        $field = new xmldb_field('pdfselection', XMLDB_TYPE_TEXT, null, null, null, null, null, 'contenthash');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_plugin_savepoint(true, 2026121301, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121302) {
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_aiquizgen_mpdep');
        $field = new xmldb_field('pdfselection', XMLDB_TYPE_TEXT, null, null, null, null, null, 'contenthash');
        if ($dbman->field_exists($table, $field)) {
            $dbman->rename_field($table, $field, 'sourceselection');
        }
        upgrade_plugin_savepoint(true, 2026121302, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121303) {
        $table = new xmldb_table('local_aiquizgen_mpquiz');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('notebookid', XMLDB_TYPE_CHAR, '128', null, XMLDB_NOTNULL);
        $table->add_field('requestkey', XMLDB_TYPE_CHAR, '36', null, XMLDB_NOTNULL);
        $table->add_field('title', XMLDB_TYPE_CHAR, '255', null, XMLDB_NOTNULL);
        $table->add_field('revision', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        $table->add_field('approved', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        foreach (['proof', 'selection', 'options', 'snapshot', 'questions'] as $name) {
            $table->add_field($name, XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
        }
        $table->add_field('publication', XMLDB_TYPE_TEXT);
        foreach (['cmid', 'released', 'timecreated'] as $name) {
            $table->add_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        }
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('courseid_fk', XMLDB_KEY_FOREIGN, ['courseid'], 'course', ['id']);
        $table->add_index('request_lookup', XMLDB_INDEX_UNIQUE, ['courseid', 'notebookid', 'requestkey']);
        $dbman = $DB->get_manager();
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121303, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121304) {
        $table = new xmldb_table('local_aiquizgen_mpsolution');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
        foreach (['cmid', 'userid', 'attemptid', 'timecreated'] as $name) {
            $table->add_field($name, XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
        }
        $table->add_field('approval', XMLDB_TYPE_CHAR, '64', null, XMLDB_NOTNULL, null, '');
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_key('cmid_fk', XMLDB_KEY_FOREIGN, ['cmid'], 'course_modules', ['id']);
        $table->add_key('userid_fk', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
        $table->add_index('learnerquiz', XMLDB_INDEX_UNIQUE, ['cmid', 'userid']);
        if (!$DB->get_manager()->table_exists($table)) {
            $DB->get_manager()->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121304, 'local', 'aiquizgen');
    }
    if ($oldversion < 2026121500) {
        $dbman = $DB->get_manager();
        $table = new xmldb_table('local_aiquizgen_lecture');
        $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE, null);
        $table->add_field('courseid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('cmid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('fileid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('contenthash', XMLDB_TYPE_CHAR, '40', null, XMLDB_NOTNULL, null, null);
        $table->add_field('kind', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, null);
        $table->add_field('status', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL, null, 'queued');
        $table->add_field('language', XMLDB_TYPE_CHAR, '5', null, XMLDB_NOTNULL, null, 'auto');
        $table->add_field('body', XMLDB_TYPE_TEXT, null, null, null, null, null);
        $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_field('timemodified', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, null);
        $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
        $table->add_index('source_uix', XMLDB_INDEX_UNIQUE, ['fileid', 'contenthash', 'kind']);
        $table->add_index('course_status_ix', XMLDB_INDEX_NOTUNIQUE, ['courseid', 'status']);
        $table->add_index('cm_ix', XMLDB_INDEX_NOTUNIQUE, ['cmid']);
        if (!$dbman->table_exists($table)) {
            $dbman->create_table($table);
        }
        upgrade_plugin_savepoint(true, 2026121500, 'local', 'aiquizgen');
    }
    return true;
}
