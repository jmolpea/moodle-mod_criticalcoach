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
 * Web service: Stores the decision of the participant and returns the conversation.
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
 * Stores the decision of the participant and returns the conversation.
 */
class submit_decision extends external_api {
    /**
     * Parameters.
     *
     * @return external_function_parameters
     */
    public static function execute_parameters(): external_function_parameters {
        return new external_function_parameters([
            'attemptid' => new external_value(PARAM_INT, 'Attempt id'),
            'decision' => new external_value(PARAM_ALPHA, 'accept, adapt, reject or unresolved'),
            'reason' => new external_value(PARAM_RAW, 'Why the observation is rejected', VALUE_DEFAULT, ''),
            'note' => new external_value(PARAM_RAW, 'What the participant intends to change', VALUE_DEFAULT, ''),
        ]);
    }

    /**
     * Stores the decision of the participant and returns the conversation.
     *
     * @param int $attemptid Attempt id.
     * @param string $decision accept, adapt, reject or unresolved.
     * @param string $reason Why the observation is rejected.
     * @param string $note What the participant intends to change.
     * @return array The conversation.
     */
    public static function execute(int $attemptid, string $decision, string $reason = '', string $note = ''): array {
        $params = self::validate_parameters(self::execute_parameters(), [
            'attemptid' => $attemptid,
            'decision' => $decision,
            'reason' => $reason,
            'note' => $note,
        ]);
        helper::check($params['attemptid'], 'mod/criticalcoach:submit');
        return conversation::locked($params['attemptid'], static function (conversation $conversation) use ($params): array {
            $conversation->submit_decision(
                $params['decision'],
                clean_param($params['reason'], PARAM_TEXT),
                clean_param($params['note'], PARAM_TEXT)
            );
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
