<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

function xmldb_mpassistant_upgrade(int $oldversion): bool {
    global $CFG, $DB;

    if ($oldversion < 2026121008) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('mpassistant_turn');
        $fields = [
            new xmldb_field('feedbackrating', XMLDB_TYPE_INTEGER, '2', null, null, null, null, 'timecreated'),
            new xmldb_field('feedbackcomment', XMLDB_TYPE_TEXT, null, null, null, null, null, 'feedbackrating'),
            new xmldb_field('feedbacktime', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'feedbackcomment'),
        ];
        foreach ($fields as $field) {
            if (!$manager->field_exists($table, $field)) {
                $manager->add_field($table, $field);
            }
        }
        upgrade_mod_savepoint(true, 2026121008, 'mpassistant');
    }
    if ($oldversion < 2026121009) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('mpassistant_turn');
        $field = new xmldb_field('usageid', XMLDB_TYPE_INTEGER, '10', null, null, null, null, 'feedbacktime');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        if (!$manager->table_exists(new xmldb_table('mpassistant_usage'))) {
            $manager->install_one_table_from_xmldb_file($CFG->dirroot . '/mod/mpassistant/db/install.xml', 'mpassistant_usage');
        }
        upgrade_mod_savepoint(true, 2026121009, 'mpassistant');
    }
    if ($oldversion < 2026121010) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('mpassistant_turn');
        $field = new xmldb_field('reviewnotice', XMLDB_TYPE_INTEGER, '1', null, XMLDB_NOTNULL, null, '0', 'usageid');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026121010, 'mpassistant');
    }
    if ($oldversion < 2026121011) {
        $manager = $DB->get_manager();
        $table = new xmldb_table('mpassistant_turn');
        $field = new xmldb_field('expiresat', XMLDB_TYPE_INTEGER, '10', null, XMLDB_NOTNULL, null, '0', 'reviewnotice');
        if (!$manager->field_exists($table, $field)) {
            $manager->add_field($table, $field);
        }
        // Keep the retention period stated when these messages were submitted.
        $activities = $DB->get_recordset('mpassistant', null, 'id', 'id, retentiondays');
        try {
            foreach ($activities as $activity) {
                $DB->execute('UPDATE {mpassistant_turn} SET expiresat = timecreated + ?
                    WHERE assistantid = ? AND expiresat = 0', [(int)$activity->retentiondays * DAYSECS, $activity->id]);
            }
        } finally {
            $activities->close();
        }
        $index = new xmldb_index('expiry', XMLDB_INDEX_NOTUNIQUE, ['expiresat']);
        if (!$manager->index_exists($table, $index)) {
            $manager->add_index($table, $index);
        }
        upgrade_mod_savepoint(true, 2026121011, 'mpassistant');
    }
    return true;
}
