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
 * Web service that returns the audio of a coach message.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\external;

use core_external\external_api;
use core_external\external_function_parameters;
use core_external\external_single_structure;
use core_external\external_value;
use mod_criticalcoach\local\conversation;
use mod_criticalcoach\local\speech;

/**
 * Returns the audio of a coach message read by the speech service of the site.
 */
class get_speech extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Attempt id'),
            'messageid' => new external_value(PARAM_INT, 'Id of a coach message of the attempt'),
        ]);
    }

    /**
     * Returns the audio of a coach message.
     *
     * @param int $attemptid Attempt id.
     * @param int $messageid Message id.
     * @return array The address of the audio, empty when the browser must read the message itself.
     */
    public static function execute(int $attemptid, int $messageid): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'attemptid' => $attemptid,
            'messageid' => $messageid,
        ]);
        helper::check($params['attemptid'], 'mod/criticalcoach:view');
        return ['url' => speech::url(conversation::load($params['attemptid']), $params['messageid'])];
    }

    /**
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return new external_single_structure([
            'url' => new external_value(PARAM_RAW, 'Address of the audio, or empty when there is none'),
        ]);
    }
}
