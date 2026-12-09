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
 * Contract of the places a participant's work can be imported from.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * A source of work in another activity of the course.
 *
 * Version 1 ships one implementation, for assignments. A new source (for
 * example an activity that drafts documents) implements this interface and is
 * added to work_sources::SOURCES.
 */
interface work_source {
    /**
     * Name of the module this source reads, such as "assign".
     *
     * @return string
     */
    public static function modname(): string;

    /**
     * The work a user has in an activity.
     *
     * @param \cm_info $cm Course module of the source activity.
     * @param int $userid User id.
     * @return string|null Text of the work, or null when the user has none there.
     */
    public function get_work(\cm_info $cm, int $userid): ?string;
}
