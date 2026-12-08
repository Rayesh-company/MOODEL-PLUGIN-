<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

/** Upgrade the Assistant's private history and inactive course restore candidates. */
function xmldb_rayeshassistant_upgrade(int $oldversion): bool {
    global $DB;

    if ($oldversion < 2026120201) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('rayeshassistant_turn');
        if (!$manager->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('assistantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('userid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('question', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('status', XMLDB_TYPE_CHAR, '16', null, XMLDB_NOTNULL);
            $table->add_field('mode', XMLDB_TYPE_CHAR, '12', null, XMLDB_NOTNULL);
            $table->add_field('citationsjson', XMLDB_TYPE_TEXT, null, null, XMLDB_NOTNULL);
            $table->add_field('timecreated', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('assistant', XMLDB_KEY_FOREIGN, ['assistantid'], 'rayeshassistant', ['id']);
            $table->add_key('user', XMLDB_KEY_FOREIGN, ['userid'], 'user', ['id']);
            $table->add_index('history', XMLDB_INDEX_NOTUNIQUE, ['assistantid', 'userid', 'timecreated']);
            $table->add_index('age', XMLDB_INDEX_NOTUNIQUE, ['timecreated']);
            $manager->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026120201, 'rayeshassistant');
    }

    if ($oldversion < 2026120203) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('rayeshassistant_candidate');
        if (!$manager->table_exists($table)) {
            $table->add_field('id', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, XMLDB_SEQUENCE);
            $table->add_field('assistantid', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL);
            $table->add_field('ordinal', XMLDB_TYPE_INTEGER, '2', null, XMLDB_NOTNULL);
            $table->add_field('sourcecmid', XMLDB_TYPE_INTEGER, '10');
            $table->add_key('primary', XMLDB_KEY_PRIMARY, ['id']);
            $table->add_key('assistant', XMLDB_KEY_FOREIGN, ['assistantid'], 'rayeshassistant', ['id']);
            $table->add_index('candidate', XMLDB_INDEX_UNIQUE, ['assistantid', 'ordinal']);
            $manager->create_table($table);
        }
        upgrade_mod_savepoint(true, 2026120203, 'rayeshassistant');
    }

    if ($oldversion < 2026120701) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('rayeshassistant_turn');
        $field = new xmldb_field('answerjson', XMLDB_TYPE_TEXT, null, null, null, null, null, 'citationsjson');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026120701, 'rayeshassistant');
    }

    return true;
}
