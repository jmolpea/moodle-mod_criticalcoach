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
 * Server log of the failures participants must not see.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * Writes technical detail to the server log.
 *
 * Participants get a fixed message; what the provider said goes here, where
 * only administrators read it. Nothing is printed, so the JSON answers of the
 * chat stay valid whatever the debugging settings are.
 */
class log {
    /**
     * Logs a failure.
     *
     * @param string $where What was being done.
     * @param \Throwable $e Failure.
     */
    public static function error(string $where, \Throwable $e): void {
        if (defined('PHPUNIT_TEST') && PHPUNIT_TEST) {
            return;
        }
        $detail = $e->getMessage();
        if ($e instanceof \moodle_exception && !empty($e->debuginfo)) {
            $detail .= ' | ' . $e->debuginfo;
        }
        // phpcs:ignore moodle.PHP.ForbiddenFunctions.FoundWithAlternative
        error_log('mod_criticalcoach ' . $where . ': ' . $detail);
    }
}
