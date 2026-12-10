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
 * Teacher report of an AI Critical Coach activity.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_criticalcoach\local\grading;
use mod_criticalcoach\local\report;

$id = required_param('id', PARAM_INT);
$pending = optional_param('pending', 0, PARAM_BOOL);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'criticalcoach');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/criticalcoach:viewreports', $context);
$instance = $DB->get_record('criticalcoach', ['id' => $cm->instance], '*', MUST_EXIST);

$url = new moodle_url('/mod/criticalcoach/report.php', ['id' => $cm->id, 'pending' => $pending]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($instance->name) . ': ' . get_string('report', 'mod_criticalcoach'));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

// Approval of several proposals at once.
$approve = optional_param_array('approve', [], PARAM_INT);
if ($approve && data_submitted() && confirm_sesskey()) {
    require_capability('mod/criticalcoach:grade', $context);
    $count = 0;
    foreach ($approve as $gradeid) {
        $grade = $DB->get_record('criticalcoach_grades', ['id' => $gradeid, 'criticalcoachid' => $instance->id]);
        $proposed = $grade && $grade->status === grading::STATUS_PROPOSED;
        if ($proposed && report::can_see_user($cm, $context, (int)$grade->userid)) {
            grading::approve((int)$grade->id, (int)$USER->id);
            $count++;
        }
    }
    $done = get_string('grades_approved', 'mod_criticalcoach', $count);
    redirect($url, $done, null, \core\output\notification::NOTIFY_SUCCESS);
}

$groupid = (int)groups_get_activity_group($cm, true);
$rows = report::rows($instance, $cm, $context, $groupid, (bool)$pending);
$canapprove = false;
foreach ($rows as $row) {
    $canapprove = $canapprove || $row['canapprove'];
}

\mod_criticalcoach\event\report_viewed::create(['context' => $context])->trigger();

echo $OUTPUT->header();
echo $OUTPUT->heading(get_string('report', 'mod_criticalcoach'), 3);
groups_print_activity_menu($cm, $url);
echo $OUTPUT->render_from_template('mod_criticalcoach/report', [
    'rows' => $rows,
    'hasrows' => !empty($rows),
    'graded' => grading::is_graded($instance),
    'bulk' => $canapprove,
    'pending' => (bool)$pending,
    'allurl' => (new moodle_url('/mod/criticalcoach/report.php', ['id' => $cm->id]))->out(false),
    'pendingurl' => (new moodle_url('/mod/criticalcoach/report.php', ['id' => $cm->id, 'pending' => 1]))->out(false),
    'actionurl' => $url->out(false),
    'sesskey' => sesskey(),
]);
echo $OUTPUT->footer();
