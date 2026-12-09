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
 * Restore task of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/criticalcoach/backup/moodle2/restore_criticalcoach_stepslib.php');

/**
 * Restore task of the activity.
 */
class restore_criticalcoach_activity_task extends restore_activity_task {
    /**
     * No settings of its own.
     */
    protected function define_my_settings() {
    }

    /**
     * Defines the steps.
     */
    protected function define_my_steps() {
        $this->add_step(new restore_criticalcoach_activity_structure_step('criticalcoach_structure', 'criticalcoach.xml'));
    }

    /**
     * Contents whose links are decoded.
     *
     * @return restore_decode_content[]
     */
    public static function define_decode_contents() {
        return [new restore_decode_content('criticalcoach', ['intro'], 'criticalcoach')];
    }

    /**
     * Rules to decode the links.
     *
     * @return restore_decode_rule[]
     */
    public static function define_decode_rules() {
        return [
            new restore_decode_rule('CRITICALCOACHVIEWBYID', '/mod/criticalcoach/view.php?id=$1', 'course_module'),
            new restore_decode_rule('CRITICALCOACHINDEX', '/mod/criticalcoach/index.php?id=$1', 'course'),
        ];
    }

    /**
     * Rules to restore the logs of the activity.
     *
     * @return restore_log_rule[]
     */
    public static function define_restore_log_rules() {
        return [];
    }

    /**
     * Rules to restore the logs of the course.
     *
     * @return restore_log_rule[]
     */
    public static function define_restore_log_rules_for_course() {
        return [];
    }
}
