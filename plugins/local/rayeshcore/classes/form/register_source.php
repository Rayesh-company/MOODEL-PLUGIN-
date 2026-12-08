<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\form;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/**
 * Selects a course File to register.
 */
final class register_source extends \moodleform {
    /**
     * Defines the registration form.
     */
    public function definition(): void {
        $form = $this->_form;
        $form->addElement('select', 'source', get_string('selectsource', 'local_rayeshcore'),
            ['' => get_string('studiochooseplaceholder', 'local_rayeshcore')] + $this->_customdata['options']);
        $form->setType('source', PARAM_RAW);
        $form->addRule('source', null, 'required', null, 'client');
        $form->addElement('hidden', 'id', $this->_customdata['courseid']);
        $form->setType('id', PARAM_INT);
        $this->add_action_buttons(false, get_string('studiocontinue', 'local_rayeshcore'));
    }
}
