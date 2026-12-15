<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.

defined('MOODLE_INTERNAL') || die();

use mod_mpassistant\activity;
use mod_mpassistant\assistant;
require_once($CFG->dirroot . '/course/moodleform_mod.php');

final class mod_mpassistant_mod_form extends moodleform_mod {
    public function definition() {
        global $DB;
        $course = (int)$this->get_course()->id;
        $module = $this->context instanceof context_module ? $this->context : null;
        activity::require_configuration($course, $module);
        $config = [];
        if ($module) {
            $cm = get_coursemodule_from_id('mpassistant', $module->instanceid, $course, false, MUST_EXIST);
            $config = json_decode($DB->get_field('mpassistant', 'settingsjson', ['id' => $cm->instance], MUST_EXIST),
                true, flags: JSON_THROW_ON_ERROR);
        }
        $book = $config['notebook'] ?? optional_param('mpbook', '', PARAM_RAW);
        $f = $this->_form;
        $t = static fn($key) => get_string($key, 'mod_mpassistant');
        $f->addElement('header', 'general', get_string('general', 'form'));
        $f->addElement('text', 'name', get_string('name'), ['maxlength' => 255]);
        $f->setType('name', PARAM_TEXT);
        $f->addRule('name', null, 'required', null, 'client');
        $this->standard_intro_elements();
        $f->addElement('header', 'materials', $t('materials'));
        $f->setExpanded('materials');
        $f->addElement('hidden', 'mpbook', $book);
        $f->setType('mpbook', PARAM_RAW);
        $sources = assistant::catalog($course, $book);
        $f->addElement('static', 'selection', '', $t('selection'));
        if (!$sources) {
            $f->addElement('static', 'emptybook', '', html_writer::link(
                new moodle_url('/local/aiquizgen/moodleplus.php', ['id' => $course]), $t('openbook')));
        }
        $selected = array_column($config['sources'] ?? [], null, 'key');
        $valid = 0;
        foreach ($sources as $key => $source) {
            $token = hash('sha256', $key . ':' . $source['revision']);
            $saved = $selected[$key] ?? null;
            $same = $saved && $saved['revision'] === $source['revision'];
            $valid += (int)$same;
            $f->addElement('advcheckbox', "selected[$token]", s($source['title']), $t('include'));
            $f->setDefault("selected[$token]", (int)$same);
            $f->addElement('advcheckbox', "excerpt[$token]", '', $t('excerpt'));
            $f->setDefault("excerpt[$token]", $same ? (int)$saved['excerpt'] : 1);
            if ($source['kind'] === 'pdf') {
                $field = "reviewed[$token]";
                $f->addElement('textarea', $field, $t('reviewedpdf'), ['rows' => 3, 'cols' => 55,
                    'placeholder' => $t('reviewedpdfhint'), 'aria-label' => $t('reviewedpdf') . ' · ' . $source['title']]);
                $f->setType($field, PARAM_RAW_TRIMMED);
                $f->hideIf($field, "selected[$token]", 'notchecked');
                $f->setDefault($field, $same ? implode("\n", array_map(
                    static fn($ref) => $ref['page'] . ' | ' . $ref['text'], $saved['reviewed'] ?? [])) : '');
            }
            if ($source['kind'] !== 'source') {
                $f->addElement('advcheckbox', "reading[$token]", '', $t('reading'));
                $f->setDefault("reading[$token]", $same ? (int)$saved['reading'] : 0);
            }
        }
        if ($valid < count($selected)) {
            $f->addElement('static', 'withdrawn', '', $t('withdrawn'));
        }
        if ($module && get_config('mod_mpassistant', 'suspended_' . $cm->instance)) {
            $f->addElement('checkbox', 'reactivate', $t('reactivate'));
            $f->addRule('reactivate', null, 'required');
        }
        $f->addElement('header', 'experience', $t('experience'));
        $f->setExpanded('experience');
        $policy = \mod_mpassistant\retention::for_activity($this->get_course(), (object)['retentiondays' => 30]);
        if ($policy['source'] === 'legacy') {
            $f->addElement('static', 'historyretentioninfo', $t('historyretention'), $t('termdatepending'));
        }
        $f->addElement('select', 'uilanguage', $t('uilanguage'), ['fa' => 'فارسی', 'en' => 'English', 'ar' => 'العربية']);
        $f->setDefault('uilanguage', $config['language'] ?? 'fa');
        $f->addElement('select', 'answerpolicy', $t('answerpolicy'), [
            'adaptive' => $t('answerpolicyadaptive'),
            'source_only' => $t('answerpolicysources'),
        ]);
        $f->setDefault('answerpolicy', $config['answerpolicy'] ?? ($module ? 'source_only' : 'adaptive'));
        foreach (['welcome', 'suggestions', 'instructions'] as $name) {
            $f->addElement('textarea', $name, $t($name), ['rows' => 2, 'cols' => 55, 'maxlength' => 1500]);
            $f->setType($name, PARAM_TEXT);
            $f->setDefault($name, $config[$name] ?? '');
        }
        $f->addElement('advcheckbox', 'restrictactivequiz', $t('quizguard'));
        $f->setDefault('restrictactivequiz', 1);
        $f->addElement('text', 'messagelimit', $t('messagelimit'), ['size' => 5, 'maxlength' => 5]);
        $f->setType('messagelimit', PARAM_INT);
        $f->setDefault('messagelimit', $config['limit'] ?? 0);
        $this->standard_coursemodule_elements();
        $this->add_action_buttons();
    }

    public function data_preprocessing(&$defaultvalues): void {
        if (empty($defaultvalues['instance'])) {
            $defaultvalues['visible'] = 0;
        }
    }

    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $count = count(array_filter($data['selected'] ?? []));
        if (!$count || $count > 8) {
            $errors['selection'] = get_string('selection', 'mod_mpassistant');
        }
        foreach ($data['reviewed'] ?? [] as $token => $input) {
            if (!empty($data['selected'][$token]) && $input !== '') {
                try {
                    assistant::reviewed_passages($input);
                } catch (\invalid_parameter_exception $error) {
                    $errors["reviewed[$token]"] = get_string('reviewedpdfinvalid', 'mod_mpassistant');
                }
            }
        }
        return $errors;
    }
}
