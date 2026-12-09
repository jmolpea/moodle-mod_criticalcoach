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
 * Helpers shared by the PHPUnit tests.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/fake_chat_provider.php');

use mod_criticalcoach\ai\factory;
use mod_criticalcoach\local\conversation;

/**
 * Sets the scripted AI up and plays conversations.
 */
class mod_criticalcoach_test_helper {
    /**
     * Makes every AI call go to the scripted provider.
     */
    public static function use_fake_ai(): void {
        mod_criticalcoach_fake_chat_provider::reset();
        factory::set_test_provider(new mod_criticalcoach_fake_chat_provider());
        \mod_criticalcoach\rag\embeddings::set_test_embedder(null);
    }

    /**
     * Removes the scripted provider.
     */
    public static function reset(): void {
        mod_criticalcoach_fake_chat_provider::reset();
        factory::set_test_provider(null);
        \mod_criticalcoach\rag\embeddings::set_test_embedder(null);
    }

    /**
     * Writes the pending coach turns of an attempt.
     *
     * @param int $attemptid Attempt id.
     * @return conversation The conversation after the turn.
     */
    public static function coach_turn(int $attemptid): conversation {
        $conversation = conversation::load($attemptid);
        $conversation->run_pending();
        return conversation::load($attemptid);
    }

    /**
     * Plays one question: coach asks, participant answers and decides.
     *
     * @param int $attemptid Attempt id.
     * @param string $decision Decision.
     * @param string $reason Reason of a rejection.
     * @param string $note Planned change.
     * @param string $answer Answer of the participant.
     */
    public static function play_question(
        int $attemptid,
        string $decision = 'accept',
        string $reason = '',
        string $note = '',
        string $answer = 'The figure comes from the annex of my work.'
    ): void {
        $conversation = conversation::load($attemptid);
        if ($conversation->is_pending()) {
            $conversation = self::coach_turn($attemptid);
        }
        $conversation->submit_answer($answer);
        $conversation = self::coach_turn($attemptid);
        $conversation->submit_decision($decision, $reason, $note);
    }

    /**
     * Plays a whole conversation, accepting every observation.
     *
     * @param int $attemptid Attempt id.
     * @return conversation The closed conversation.
     */
    public static function play_all(int $attemptid): conversation {
        $total = (int)conversation::load($attemptid)->attempt()->totalquestions;
        for ($i = 1; $i <= $total; $i++) {
            self::play_question($attemptid);
            self::coach_turn($attemptid);
        }
        return conversation::load($attemptid);
    }
}
