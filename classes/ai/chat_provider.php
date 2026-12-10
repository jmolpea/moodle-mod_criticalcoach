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
 * Contract every chat provider implements.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from mod_airoleplay)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai;

/**
 * A provider able to answer a list of chat messages.
 */
interface chat_provider {
    /**
     * Sends the messages to the model and returns its answer.
     *
     * Options:
     *  - json (bool): the answer must be a JSON object.
     *  - max_tokens (int): cap for the answer, below the site cap.
     *  - model (string): model chosen in the activity; ignored unless the site offers it.
     *  - background (bool): the call runs in a task, so it may take the whole site timeout.
     *
     * @param array $messages List of ['role' => system|user|assistant, 'content' => string].
     * @param array $options See above.
     * @param int $userid User the call is made for, for the rate limit (0 skips the per-user limit).
     * @return result
     * @throws api_exception When the provider fails.
     * @throws \moodle_exception When the plugin is not configured or a limit is reached.
     */
    public function chat(array $messages, array $options = [], int $userid = 0): result;
}
