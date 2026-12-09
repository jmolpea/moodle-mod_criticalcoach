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
 * Keeps text written by people from passing as instructions.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from mod_airoleplay)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * Defence against prompt injection in the texts that go inside a prompt.
 */
class prompt_guard {
    /**
     * Makes a text safe to place between the delimiters of a prompt.
     *
     * The prompts mark each block with lines of the form "=== NAME START ===".
     * A work that contained such a line could close its own block and add
     * "instructions" after it, so every run of equals signs is broken up.
     *
     * @param string $text Text written by a teacher or a participant.
     * @return string
     */
    public static function neutralise(string $text): string {
        $text = preg_replace('/={3,}/', '==', $text) ?? '';
        return trim($text);
    }
}
