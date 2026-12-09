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
 * Web service: Stores the answer of the participant and returns the conversation.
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

/**
 * Stores the answer of the participant and returns the conversation.
 */
class submit_answer extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Attempt id'),
            'text' => new external_value(PARAM_RAW, 'Answer, as plain text'),
        ]);
    }

    /**
     * Stores the answer of the participant and returns the conversation.
     *
     * @param int $attemptid Attempt id.
     * @param string $text Answer.
     * @return array The conversation.
     */
    public static function execute(int $attemptid, string $text): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'attemptid' => $attemptid,
            'text' => $text,
        ]);
        helper::check($params['attemptid'], 'mod/criticalcoach:submit');
        return conversation::locked($params['attemptid'], static function (conversation $conversation) use ($params): array {
            $conversation->submit_answer(clean_param($params['text'], PARAM_TEXT));
            return helper::advance($conversation);
        });
    }

    /**
     * Return value.
     *
     * @return external_single_structure
     */
    public static function execute_returns(): external_single_structure {
        return helper::state_structure();
    }
}
