<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

/** Lets a releaser choose the authorized native Quiz destination. */
final class authorize_release extends \moodleform {
    /** Define the form and let Moodle handle its session key. */
    public function definition(): void {
        $form = $this->_form;
        $options = $this->_customdata['options'];
        $form->addElement('hidden', 'id', $this->_customdata['courseid']);
        $form->setType('id', PARAM_INT);
        $form->addElement('hidden', 'revision', $this->_customdata['revisionid']);
        $form->setType('revision', PARAM_INT);
        $form->addElement('text', 'title', get_string('name'), ['maxlength' => 255]);
        $form->setType('title', PARAM_TEXT);
        $form->addRule('title', null, 'required');
        $form->setDefault('title', $this->_customdata['title']);
        $form->addElement('select', 'sectionid', get_string('section'), $options['sections']);
        $form->addElement('select', 'bankcmid', get_string('modulename', 'qbank'), $options['banks']);
        $form->addElement('select', 'groupid', get_string('releaseaudience', 'local_rayeshcore'), $options['audiences']);
        $form->addElement('select', 'purpose', get_string('releasepurpose', 'local_rayeshcore'), [
            'practice' => get_string('releasepractice', 'local_rayeshcore'),
            'graded' => get_string('releasegraded', 'local_rayeshcore'),
        ]);
        $form->addElement('text', 'grade', get_string('grade'), ['size' => 8]);
        $form->setType('grade', PARAM_FLOAT);
        $form->setDefault('grade', 10);
        $form->disabledIf('grade', 'purpose', 'eq', 'practice');
        $form->addElement('select', 'feedback', get_string('feedback', 'quiz'), [
            '' => get_string('releasefeedbackdefault', 'local_rayeshcore'),
            'after_attempt' => get_string('releasefeedbackattempt', 'local_rayeshcore'),
            'after_close' => get_string('releasefeedbackclose', 'local_rayeshcore'),
            'never' => get_string('releasefeedbacknever', 'local_rayeshcore'),
        ]);
        $form->addElement('select', 'attempts', get_string('attemptsallowed', 'quiz'), [get_string('unlimited')] + range(0, 10));
        $form->setDefault('attempts', 1);
        $form->addElement('date_time_selector', 'timeopen', get_string('quizopen', 'quiz'), ['optional' => true]);
        $form->addElement('date_time_selector', 'timeclose', get_string('quizclose', 'quiz'), ['optional' => true]);
        $form->addElement('duration', 'timelimit', get_string('timelimit', 'quiz'), ['optional' => true]);
        $this->add_action_buttons(false, get_string('releaseauthorize', 'local_rayeshcore'));
    }
}
