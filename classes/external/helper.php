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
 * Shared code of the web services of the chat.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\external;

use core_external\external_api;
use core_external\external_multiple_structure;
use core_external\external_single_structure;
use core_external\external_value;
use mod_criticalcoach\local\conversation;
use mod_criticalcoach\local\log;

/**
 * Access checks and the answer every chat service returns.
 */
class helper {
    /**
     * Checks that the current user may use an attempt.
     *
     * The attempt must be their own: tutors read conversations in the report,
     * never through these services.
     *
     * @param int $attemptid Attempt id.
     * @param string $capability Capability required.
     * @return \context_module
     */
    public static function check(int $attemptid, string $capability): \context_module {
        global $DB, $USER;
        $attempt = $DB->get_record('criticalcoach_attempts', ['id' => $attemptid], 'id, criticalcoachid, userid', MUST_EXIST);
        $cm = get_coursemodule_from_instance('criticalcoach', $attempt->criticalcoachid, 0, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        external_api::validate_context($context);
        require_capability($capability, $context);
        if ((int)$attempt->userid !== (int)$USER->id) {
            throw new \moodle_exception('error_notyourattempt', 'mod_criticalcoach');
        }
        return $context;
    }

    /**
     * Writes the pending coach turn and returns the conversation.
     *
     * When the AI fails the attempt is left as it was: the answer says so with
     * a fixed message and the chat offers to try again.
     *
     * @param conversation $conversation Conversation.
     * @return array
     */
    public static function advance(conversation $conversation): array {
        $error = '';
        if ($conversation->is_pending()) {
            try {
                $conversation->run_pending();
            } catch (\moodle_exception $e) {
                log::error('coach turn of attempt ' . $conversation->attempt()->id, $e);
                $known = ['error_ratelimit', 'error_notconfigured'];
                $error = get_string(in_array($e->errorcode, $known, true) ? $e->errorcode : 'error_ai', 'mod_criticalcoach');
            }
        }
        $state = $conversation->state();
        $state['error'] = $error;
        return $state;
    }

    /**
     * Structure of the conversation returned by every service.
     *
     * @return external_single_structure
     */
    public static function state_structure(): external_single_structure {
        return new external_single_structure([
            'attemptid' => new external_value(PARAM_INT, 'Attempt id'),
            'finished' => new external_value(PARAM_BOOL, 'Whether the conversation is closed'),
            'awaiting' => new external_value(PARAM_ALPHA, 'Who acts next: coach, answer, decision or none'),
            'question' => new external_value(PARAM_INT, 'Number of the current question'),
            'total' => new external_value(PARAM_INT, 'Number of questions'),
            'progress' => new external_value(PARAM_TEXT, 'Progress text, such as "Question 2 of 5"'),
            'messages' => new external_multiple_structure(new external_single_structure([
                'id' => new external_value(PARAM_INT, 'Message id'),
                'role' => new external_value(PARAM_ALPHA, 'coach or participant'),
                'kind' => new external_value(PARAM_ALPHA, 'Kind of message'),
                'questionnumber' => new external_value(PARAM_INT, 'Question the message belongs to'),
                'label' => new external_value(PARAM_TEXT, 'Heading of a question, empty for other messages'),
                'content' => new external_value(PARAM_RAW, 'Plain text of the message'),
            ])),
            'nexturl' => new external_value(PARAM_URL, 'URL of the next activity, empty when there is none'),
            'nextname' => new external_value(PARAM_TEXT, 'Name of the next activity'),
            'error' => new external_value(PARAM_TEXT, 'Message to show when the coach could not answer, or empty'),
        ]);
    }
}
