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
 * Event: Somebody other than its author downloaded the work file of an attempt.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\event;

/**
 * Somebody other than its author downloaded the work file of an attempt.
 */
class work_downloaded extends \core\event\base {
    #[\Override]
    protected function init() {
        $this->data['crud'] = 'r';
        $this->data['edulevel'] = self::LEVEL_TEACHING;
        $this->data['objecttable'] = 'criticalcoach_attempts';
    }

    #[\Override]
    public static function get_name() {
        return get_string('event_work_downloaded', 'mod_criticalcoach');
    }

    #[\Override]
    public function get_description() {
        return "The user with id '$this->userid' downloaded the work file of the attempt with id '$this->objectid' of the user "
            . "with id '$this->relateduserid' in the AI Critical Coach activity with course module id "
            . "'$this->contextinstanceid'.";
    }

    #[\Override]
    public function get_url() {
        return new \moodle_url('/mod/criticalcoach/attempt.php', ['id' => $this->objectid]);
    }

    #[\Override]
    public static function get_objectid_mapping() {
        return ['db' => 'criticalcoach_attempts', 'restore' => 'criticalcoach_attempt'];
    }
}
