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
 * Failure of a call to an AI provider.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from mod_airoleplay)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai;

/**
 * Raised when an AI provider cannot be reached or rejects a request.
 *
 * The message carries the provider detail and goes to the server log only:
 * participants always see a fixed message.
 */
class api_exception extends \moodle_exception {
    /** @var int HTTP status of the failed call, 0 for network errors. */
    public int $httpstatus;

    /**
     * Constructor.
     *
     * @param int $httpstatus HTTP status of the failed call, 0 for network errors.
     * @param string $detail Provider detail, for the log.
     */
    public function __construct(int $httpstatus, string $detail) {
        $this->httpstatus = $httpstatus;
        parent::__construct('error_ai', 'mod_criticalcoach', '', null, $detail);
    }
}
