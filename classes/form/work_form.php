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
 * Form a participant submits the work with.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\form;

defined('MOODLE_INTERNAL') || die();

require_once($CFG->libdir . '/formslib.php');
require_once($CFG->dirroot . '/mod/criticalcoach/lib.php');

/**
 * The work of the participant: pasted, uploaded or imported from another activity.
 */
class work_form extends \moodleform {
    #[\Override]
    protected function definition() {
        $mform = $this->_form;
        $source = $this->_customdata['worksource'];
        $importable = $this->_customdata['importable'];

        $mform->addElement('hidden', 'id', $this->_customdata['cmid']);
        $mform->setType('id', PARAM_INT);
        $mform->addElement('hidden', 'new', 1);
        $mform->setType('new', PARAM_INT);

        if ($importable !== null) {
            $mform->addElement('static', 'importinfo', '', get_string('work_importinfo', 'mod_criticalcoach', $importable['name']));
            $mform->addElement('submit', 'importbutton', get_string('work_import', 'mod_criticalcoach', $importable['name']));
            $mform->addElement('static', 'orinfo', '', get_string('work_or', 'mod_criticalcoach'));
        }
        if ($source !== 'file') {
            $mform->addElement('textarea', 'worktext', get_string('work_text', 'mod_criticalcoach'), ['rows' => 14, 'cols' => 80]);
            $mform->setType('worktext', PARAM_TEXT);
        }
        if ($source !== 'text') {
            $mform->addElement(
                'filemanager',
                'workfile',
                get_string('work_file', 'mod_criticalcoach'),
                null,
                criticalcoach_work_options()
            );
        }
        $mform->addElement('submit', 'submitbutton', get_string('work_start', 'mod_criticalcoach'));
    }
}
