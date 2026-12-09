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
 * Imports the work of a participant from an assignment.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from local_rsmaxtutor)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local\worksource;

use mod_criticalcoach\local\work_source;
use mod_criticalcoach\rag\extractor;

/**
 * Reads the latest submission of a user in an assignment: its online text and
 * the files the plugin can read.
 */
class assign_source implements work_source {
    #[\Override]
    public static function modname(): string {
        return 'assign';
    }

    #[\Override]
    public function get_work(\cm_info $cm, int $userid): ?string {
        global $CFG, $DB;
        require_once($CFG->dirroot . '/mod/assign/locallib.php');

        $context = \context_module::instance($cm->id);
        $assign = new \assign($context, $cm, $cm->get_course());
        $submission = $assign->get_user_submission($userid, false);
        if (!$submission && $assign->get_instance()->teamsubmission) {
            $submission = $assign->get_group_submission($userid, 0, false);
        }
        if (!$submission || $submission->status === ASSIGN_SUBMISSION_STATUS_NEW) {
            return null;
        }

        $parts = [];
        $online = $DB->get_record('assignsubmission_onlinetext', ['submission' => $submission->id]);
        if ($online && trim((string)$online->onlinetext) !== '') {
            $parts[] = trim(html_to_text($online->onlinetext, 0, false));
        }
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'assignsubmission_file', 'submission_files', $submission->id, 'filename', false);
        foreach ($files as $file) {
            $text = extractor::from_file($file);
            if (!extractor::is_unreadable($text)) {
                $parts[] = $text;
            }
        }
        $work = trim(implode("\n\n", $parts));
        return $work === '' ? null : $work;
    }
}
