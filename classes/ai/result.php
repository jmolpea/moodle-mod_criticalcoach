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
 * Answer of a chat provider, with its token usage.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai;

/**
 * Text returned by the model and the tokens the call used.
 */
class result {
    /** @var string Text of the answer. */
    public string $text;

    /** @var int Tokens of the request, 0 when the provider does not report them. */
    public int $tokensin;

    /** @var int Tokens of the answer, 0 when the provider does not report them. */
    public int $tokensout;

    /**
     * Constructor.
     *
     * @param string $text Text of the answer.
     * @param int $tokensin Tokens of the request.
     * @param int $tokensout Tokens of the answer.
     */
    public function __construct(string $text, int $tokensin = 0, int $tokensout = 0) {
        $this->text = $text;
        $this->tokensin = $tokensin;
        $this->tokensout = $tokensout;
    }

    /**
     * Decodes the answer as a JSON object.
     *
     * Models sometimes wrap the object in a code fence or add a sentence around
     * it, so the text between the first and the last brace is what gets decoded.
     *
     * @return array|null The decoded object, or null when the answer holds none.
     */
    public function json(): ?array {
        $text = trim($this->text);
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start === false || $end === false || $end < $start) {
            return null;
        }
        $decoded = json_decode(substr($text, $start, $end - $start + 1), true);
        return is_array($decoded) ? $decoded : null;
    }
}
