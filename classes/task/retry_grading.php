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
 * Scheduled task that retries the AI gradings that failed.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\task;

use mod_criticalcoach\local\grading;

/**
 * Tries again the grades the AI could not give. After the third failure
 * grading::run_ai() hands the attempt to a tutor.
 */
class retry_grading extends \core\task\scheduled_task {
    /** @var int Seconds to wait after a try before the next one. */
    public const WAIT = 300;

    /** @var int Most grades tried in one run. */
    public const BATCH = 20;

    #[\Override]
    public function get_name() {
        return get_string('task_retry', 'mod_criticalcoach');
    }

    #[\Override]
    public function execute() {
        global $DB;
        $select = 'status = :status AND aiattempts < :max AND timemodified < :before';
        $params = [
            'status' => grading::STATUS_PENDINGAI,
            'max' => grading::MAX_AI_ATTEMPTS,
            'before' => time() - self::WAIT,
        ];
        $ids = $DB->get_fieldset_select('criticalcoach_grades', 'id', $select, $params);
        foreach (array_slice($ids, 0, self::BATCH) as $id) {
            grading::run_ai((int)$id);
        }
    }
}
