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
 * Registry of the work sources.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * Finds the work of a participant in the activity the teacher chose.
 */
class work_sources {
    /** @var string[] Source classes. */
    public const SOURCES = [
        worksource\assign_source::class,
    ];

    /**
     * Names of the modules work can be imported from.
     *
     * @return string[]
     */
    public static function modnames(): array {
        $names = [];
        foreach (self::SOURCES as $class) {
            $names[] = $class::modname();
        }
        return $names;
    }

    /**
     * The source for a course module.
     *
     * @param \cm_info $cm Course module.
     * @return work_source|null
     */
    public static function for_cm(\cm_info $cm): ?work_source {
        foreach (self::SOURCES as $class) {
            if ($class::modname() === $cm->modname) {
                return new $class();
            }
        }
        return null;
    }

    /**
     * The work a user can import into an activity.
     *
     * @param \stdClass $instance Activity record.
     * @param int $userid User id.
     * @return array|null ['text' => string, 'source' => module name, 'name' => name of the source activity], or null.
     */
    public static function importable(\stdClass $instance, int $userid): ?array {
        if (empty($instance->importcmid)) {
            return null;
        }
        $cms = get_fast_modinfo($instance->course, $userid)->get_cms();
        $cm = $cms[$instance->importcmid] ?? null;
        if ($cm === null || !$cm->uservisible) {
            return null;
        }
        $source = self::for_cm($cm);
        $text = $source ? $source->get_work($cm, $userid) : null;
        if ($text === null || trim($text) === '') {
            return null;
        }
        return ['text' => $text, 'source' => $cm->modname, 'name' => $cm->get_formatted_name()];
    }
}
