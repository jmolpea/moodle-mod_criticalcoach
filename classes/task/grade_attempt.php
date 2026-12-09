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
 * Adhoc task that asks the AI to grade a finished attempt.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\task;

/**
 * First AI grading try of an attempt. Later tries belong to retry_grading.
 */
class grade_attempt extends \core\task\adhoc_task {
    #[\Override]
    public function get_name() {
        return get_string('task_grade', 'mod_criticalcoach');
    }

    #[\Override]
    public function execute() {
        $data = $this->get_custom_data();
        if (!empty($data->gradeid)) {
            // A failure is counted by run_ai(); the scheduled task tries again.
            \mod_criticalcoach\local\grading::run_ai((int)$data->gradeid);
        }
    }
}
