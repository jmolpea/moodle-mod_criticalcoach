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
 * Web services of mod_criticalcoach, used by the chat through core/ajax.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

$functions = [
    'mod_criticalcoach_get_state' => [
        'classname' => 'mod_criticalcoach\external\get_state',
        'description' => 'Returns the conversation of an attempt and what is expected next.',
        'type' => 'read',
        'ajax' => true,
        'capabilities' => 'mod/criticalcoach:view',
    ],
    'mod_criticalcoach_next_turn' => [
        'classname' => 'mod_criticalcoach\external\next_turn',
        'description' => 'Generates the coach turn that is pending, if any, and returns the conversation.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/criticalcoach:submit',
    ],
    'mod_criticalcoach_submit_answer' => [
        'classname' => 'mod_criticalcoach\external\submit_answer',
        'description' => 'Stores the answer of the participant to the current question.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/criticalcoach:submit',
    ],
    'mod_criticalcoach_submit_decision' => [
        'classname' => 'mod_criticalcoach\external\submit_decision',
        'description' => 'Stores the decision of the participant on the current question.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/criticalcoach:submit',
    ],
    'mod_criticalcoach_get_speech' => [
        'classname' => 'mod_criticalcoach\external\get_speech',
        'description' => 'Returns the audio of a coach message read by the speech service of the site.',
        'type' => 'write',
        'ajax' => true,
        'capabilities' => 'mod/criticalcoach:view',
    ],
];
