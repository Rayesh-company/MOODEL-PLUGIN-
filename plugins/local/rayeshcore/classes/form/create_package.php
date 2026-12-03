<?php
// This file is part of Moodle - http://moodle.org/
// Licensed under the GNU General Public License, version 3 or later.

namespace local_rayeshcore\form;

use core_text;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->libdir . '/formslib.php');

/** Creates a Learning Package for the current Studio course. */
final class create_package extends \moodleform {
    /** @var int Maximum length for the package name in the Artifact Registry. */
    private const NAME_LIMIT = 255;

    /** @var int Maximum length for optional teaching instructions. */
    private const OBJECTIVE_LIMIT = 2000;

    /** Defines the Moodle form fields. */
    public function definition(): void {
        $form = $this->_form;
        $form->addElement('hidden', 'id', $this->_customdata['courseid']);
        $form->setType('id', PARAM_INT);

        $form->addElement(
            'text',
            'name',
            get_string('packageworkspace_name', 'local_rayeshcore'),
            ['maxlength' => self::NAME_LIMIT],
        );
        $form->setType('name', PARAM_TEXT);
        $form->addRule('name', get_string('required'), 'required', null, 'client');

        $form->addElement(
            'textarea',
            'objective',
            get_string('packageworkspace_objective', 'local_rayeshcore'),
            ['rows' => 3, 'cols' => 40, 'maxlength' => self::OBJECTIVE_LIMIT],
        );
        $form->setType('objective', PARAM_RAW_TRIMMED);

        $this->add_action_buttons(false, get_string('packageworkspace_create', 'local_rayeshcore'));
    }

    /**
     * Validate the length of fields before creating a package.
     *
     * @param array $data submitted field values
     * @param array $files submitted files
     * @return array field-specific validation errors
     */
    public function validation($data, $files): array {
        $errors = parent::validation($data, $files);
        $name = trim($data['name']);
        if ($name === '') {
            $errors['name'] = get_string('required');
        } else if (core_text::strlen($name) > self::NAME_LIMIT) {
            $errors['name'] = get_string('packageworkspace_length', 'local_rayeshcore', self::NAME_LIMIT);
        }
        if (core_text::strlen($data['objective'] ?? '') > self::OBJECTIVE_LIMIT) {
            $errors['objective'] = get_string('packageworkspace_length', 'local_rayeshcore', self::OBJECTIVE_LIMIT);
        }
        return $errors;
    }
}
