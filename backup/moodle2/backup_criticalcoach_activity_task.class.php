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
 * Backup task of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

require_once($CFG->dirroot . '/mod/criticalcoach/backup/moodle2/backup_criticalcoach_stepslib.php');

/**
 * Backup task of the activity.
 */
class backup_criticalcoach_activity_task extends backup_activity_task {
    /**
     * No settings of its own.
     */
    protected function define_my_settings() {
    }

    /**
     * Defines the steps.
     */
    protected function define_my_steps() {
        $this->add_step(new backup_criticalcoach_activity_structure_step('criticalcoach_structure', 'criticalcoach.xml'));
    }

    /**
     * Encodes the links to the activity so they can be rewritten on restore.
     *
     * @param string $content Content with links.
     * @return string
     */
    public static function encode_content_links($content) {
        global $CFG;
        $base = preg_quote($CFG->wwwroot, '/');
        $index = '/(' . $base . '\/mod\/criticalcoach\/index.php\?id\=)([0-9]+)/';
        $content = preg_replace($index, '$@CRITICALCOACHINDEX*$2@$', $content);
        $view = '/(' . $base . '\/mod\/criticalcoach\/view.php\?id\=)([0-9]+)/';
        return preg_replace($view, '$@CRITICALCOACHVIEWBYID*$2@$', $content);
    }
}
