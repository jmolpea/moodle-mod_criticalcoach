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
 * Event: The grade of an attempt was published to the gradebook.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\event;

/**
 * The grade of an attempt was published to the gradebook.
 */
class grade_published extends \core\event\base {
    #[\Override]
    protected function init() {
        $this->data['crud'] = 'u';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'criticalcoach_grades';
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_grade_published', 'mod_criticalcoach');
    }

    #[\Override]
    public function get_description() {
        return "The grade with id '$this->objectid' of the user with id '$this->relateduserid' was published in the AI Critical "
            . "Coach activity with course module id '$this->contextinstanceid' (action: '{$this->other['action']}', user "
            . "who published it: '$this->userid').";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/mod/criticalcoach/attempt.php', ['id' => $this->other['attemptid']]);
    }

    #[\Override]
    public static function get_objectid_mapping() {
        return ['db' => 'criticalcoach_grades', 'restore' => 'criticalcoach_grade'];
    }

    #[\Override]
    public static function get_other_mapping() {
        return ['attemptid' => ['db' => 'criticalcoach_attempts', 'restore' => 'criticalcoach_attempt']];
    }

    #[\Override]
    protected function validate_data() {
        parent::validate_data();
        if (!isset($this->other['attemptid']) || !isset($this->other['action'])) {
            throw new \coding_exception('The attempt id and the action must be set in other.');
        }
    }
}
