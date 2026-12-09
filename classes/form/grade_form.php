<?php
// This file is part of Moodle - http://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <http://www.gnu.org/licenses/>.

/**
 * Form a tutor sets or approves a grade with.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');

use mod_criticalcoach\local\grading;

/**
 * Grade and comment of an attempt, as the tutor publishes them.
 */
class grade_form extends \moodleform {
    #[\Override]
    protected function definition() {
        global $DB;
        $mform = $this->_form;
        $instance = $this->_customdata['instance'];

        $mform->addElement('hidden', 'id', $this->_customdata['attemptid']);
        $mform->setType('id', PARAM_INT);

        if ((int)$instance->grade < 0) {
            $scale = $DB->get_record('scale', ['id' => -(int)$instance->grade]);
            $items = $scale ? array_map('trim', explode(',', $scale->scale)) : [];
            $options = [];
            foreach ($items as $index => $item) {
                $options[$index + 1] = format_string($item);
            }
            $mform->addElement('select', 'finalgrade', get_string('finalgrade', 'mod_criticalcoach'), $options);
            $mform->setType('finalgrade', PARAM_INT);
        } else {
            $max = format_float(grading::max_grade($instance), 2, true, true);
            $label = get_string('finalgrade_points', 'mod_criticalcoach', $max);
            $mform->addElement('float', 'finalgrade', $label);
            $mform->addRule('finalgrade', null, 'required', null, 'client');
        }
        $label = get_string('finalfeedback', 'mod_criticalcoach');
        $mform->addElement('textarea', 'finalfeedback', $label, ['rows' => 6, 'cols' => 80]);
        $mform->setType('finalfeedback', PARAM_TEXT);
        $mform->addElement('submit', 'submitbutton', get_string('grade_publish', 'mod_criticalcoach'));
    }

    #[\Override]
    public function validation($data, $files) {
        $errors = parent::validation($data, $files);
        $instance = $this->_customdata['instance'];
        if ((int)$instance->grade > 0) {
            $value = $data['finalgrade'] ?? null;
            if ($value === null || $value === '' || (float)$value < 0 || (float)$value > grading::max_grade($instance)) {
                $errors['finalgrade'] = get_string('error_graderange', 'mod_criticalcoach', grading::max_grade($instance));
            }
        }
        return $errors;
    }
}
