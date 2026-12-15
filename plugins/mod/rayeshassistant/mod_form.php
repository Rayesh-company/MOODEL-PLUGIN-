<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

defined('MOODLE_INTERNAL') || die();

use local_rayeshcore\course_knowledge;
use mod_rayeshassistant\activity;
use mod_rayeshassistant\restore_scope;

require_once($CFG->dirroot . '/course/moodleform_mod.php');

/** Native Moodle form for an Assistant instance. */
final class mod_rayeshassistant_mod_form extends moodleform_mod {
    #[\Override]
    public function definition() {
        global $DB;

        $courseid = (int) $this->get_course()->id;
        activity::require_configuration($courseid, $this->context instanceof context_module ? $this->context : null);
        $form = $this->_form;
        $form->addElement('header', 'general', get_string('general', 'form'));
        $form->addElement('text', 'name', get_string('name'), ['maxlength' => 255]);
        $form->setType('name', PARAM_TEXT);
        $form->addRule('name', null, 'required', null, 'client');
        $this->standard_intro_elements();

        $form->addElement('header', 'materials', get_string('sources', 'mod_rayeshassistant'));
        $form->setExpanded('materials');
        $scope = course_knowledge::configuration_options($courseid);
        if ($scope) {
            $form->addElement('autocomplete', 'sourceids', get_string('sources', 'mod_rayeshassistant'), $scope,
                ['multiple' => true, 'placeholder' => get_string('searchsources', 'mod_rayeshassistant')]);
            $form->setType('sourceids', PARAM_INT);
            $form->addHelpButton('sourceids', 'sources', 'mod_rayeshassistant');
        } else {
            $coursecontext = context_course::instance($courseid);
            $help = s(get_string('nosources', 'mod_rayeshassistant'));
            if (has_capability('local/rayeshcore:release', $coursecontext)) {
                $help .= ' ' . html_writer::link(new moodle_url('/local/rayeshcore/knowledge.php', ['id' => $courseid]),
                    get_string('studioknowledgeaction', 'local_rayeshcore'));
            } else if (has_capability('local/rayeshcore:usestudio', $coursecontext)) {
                $help .= ' ' . html_writer::link(new moodle_url('/local/rayeshcore/studio.php', ['id' => $courseid]),
                    get_string('pluginname', 'local_rayeshcore'));
            }
            $form->addElement('static', 'nosources', get_string('sources', 'mod_rayeshassistant'),
                $help);
        }
        $form->addElement('header', 'settings', get_string('teachingsettings', 'mod_rayeshassistant'));
        $modes = [];
        foreach (activity::modes() as $mode) {
            $modes[$mode] = get_string('mode_' . $mode, 'mod_rayeshassistant');
        }
        $form->addElement('select', 'mode', get_string('mode', 'mod_rayeshassistant'), $modes);
        $form->addHelpButton('mode', 'mode', 'mod_rayeshassistant');
        $form->setDefault('mode', 'explain');
        if ($this->context instanceof context_module) {
            $cm = get_coursemodule_from_id('rayeshassistant', $this->context->instanceid, $courseid);
            if ($cm && $DB->record_exists(restore_scope::TABLE, ['assistantid' => $cm->instance])) {
                $form->addElement('static', 'restoreinfo', get_string('restoredsources', 'mod_rayeshassistant'),
                    get_string('restoredsources_help', 'mod_rayeshassistant'));
            }
        }
        $retention = [];
        foreach (activity::retention_options() as $days) {
            $retention[$days] = get_string('retention_' . $days, 'mod_rayeshassistant');
        }
        $form->addElement('select', 'retentiondays', get_string('retention', 'mod_rayeshassistant'), $retention);
        $form->setDefault('retentiondays', 0);
        $form->addElement('static', 'protection', get_string('assessmentpolicy', 'mod_rayeshassistant'),
            get_string('protectactivequiz', 'mod_rayeshassistant'));

        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    #[\Override]
    public function data_preprocessing(&$defaultvalues): void {
        if (!empty($defaultvalues['instance'])) {
            $defaultvalues['sourceids'] = activity::publication_ids((int) $defaultvalues['instance']);
        }
    }

    #[\Override]
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $submitted = data_submitted();
        if ($submitted && property_exists($submitted, 'sourceids')) {
            // QuickForm can discard a forged option value before module validation runs.
            $data['sourceids'] = $submitted->sourceids;
        }
        try {
            activity::normalize((int) $this->get_course()->id, $data);
        } catch (moodle_exception $exception) {
            $field = match ($exception->errorcode) {
                'invalidtitle' => 'name', 'invalidmode' => 'mode', 'invalidretention' => 'retentiondays', default => 'sourceids',
            };
            $errors[$field] = get_string($exception->errorcode, 'mod_rayeshassistant');
        }
        return $errors;
    }
}
