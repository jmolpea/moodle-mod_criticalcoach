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
 * An attempt as a tutor reviews it: work, conversation, decisions and grade.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');

use mod_criticalcoach\form\grade_form;
use mod_criticalcoach\local\attempts;
use mod_criticalcoach\local\conversation;
use mod_criticalcoach\local\grading;
use mod_criticalcoach\local\report;
use mod_criticalcoach\local\view;

$id = required_param('id', PARAM_INT);

$attempt = $DB->get_record('criticalcoach_attempts', ['id' => $id], '*', MUST_EXIST);
$instance = $DB->get_record('criticalcoach', ['id' => $attempt->criticalcoachid], '*', MUST_EXIST);
[$course, $cm] = get_course_and_cm_from_instance($instance->id, 'criticalcoach');
require_login($course, false, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/criticalcoach:viewreports', $context);
if (!report::can_see_user($cm, $context, (int)$attempt->userid)) {
    throw new moodle_exception('error_groupaccess', 'mod_criticalcoach');
}

$url = new moodle_url('/mod/criticalcoach/attempt.php', ['id' => $attempt->id]);
$reporturl = new moodle_url('/mod/criticalcoach/report.php', ['id' => $cm->id]);
$PAGE->set_url($url);
$PAGE->set_title(format_string($instance->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

\mod_criticalcoach\event\attempt_viewed::create([
    'context' => $context,
    'objectid' => $attempt->id,
    'relateduserid' => $attempt->userid,
])->trigger();

$user = core_user::get_user($attempt->userid, '*', MUST_EXIST);
$graded = grading::is_graded($instance);
$finished = $attempt->status === attempts::STATUS_FINISHED;
$grade = $DB->get_record('criticalcoach_grades', ['attemptid' => $attempt->id]);

$form = null;
if ($graded && $finished && $grade && has_capability('mod/criticalcoach:grade', $context)) {
    $form = new grade_form($url, ['attemptid' => $attempt->id, 'instance' => $instance]);
    if ($data = $form->get_data()) {
        grading::approve((int)$grade->id, (int)$USER->id, (float)$data->finalgrade, trim((string)$data->finalfeedback));
        $done = get_string('grade_published', 'mod_criticalcoach');
        redirect($url, $done, null, \core\output\notification::NOTIFY_SUCCESS);
    }
    $form->set_data([
        'finalgrade' => $grade->finalgrade ?? $grade->aigrade,
        'finalfeedback' => $grade->finalfeedback ?? $grade->aifeedback,
    ]);
}

$conversation = new conversation($attempt, $instance, $cm->get_course_module_record());
$avatar = view::avatar($instance, $context);
$fs = get_file_storage();
$workfiles = [];
foreach ($fs->get_area_files($context->id, 'mod_criticalcoach', 'work', $attempt->id, 'filename', false) as $file) {
    $fileurl = moodle_url::make_pluginfile_url(
        $context->id,
        'mod_criticalcoach',
        'work',
        $attempt->id,
        '/',
        $file->get_filename(),
        true
    );
    $workfiles[] = ['name' => $file->get_filename(), 'url' => $fileurl->out(false)];
}

$decisions = [];
foreach ($DB->get_records('criticalcoach_decisions', ['attemptid' => $attempt->id], 'questionnumber') as $decision) {
    $decisions[] = [
        'number' => $decision->questionnumber,
        'focus' => $decision->focus,
        'decision' => get_string('decision_' . $decision->decision, 'mod_criticalcoach'),
        'reason' => (string)$decision->reason,
        'note' => (string)$decision->note,
        'bycoach' => $decision->noteauthor === 'coach',
    ];
}

$gradedata = null;
if ($graded && $grade) {
    $criteria = [];
    foreach ((array)json_decode((string)$grade->aicriteria, true) as $row) {
        $criteria[] = [
            'criterion' => (string)($row['criterion'] ?? ''),
            'score' => isset($row['score']) ? format_float((float)$row['score'], 0) . ' %' : '',
            'justification' => (string)($row['justification'] ?? ''),
        ];
    }
    $log = [];
    $names = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
    $entries = $DB->get_records_sql(
        "SELECT l.*, $names
           FROM {criticalcoach_grade_log} l
           JOIN {user} u ON u.id = l.userid
          WHERE l.gradeid = ?
       ORDER BY l.id",
        [$grade->id]
    );
    foreach ($entries as $entry) {
        $log[] = [
            'who' => fullname($entry),
            'when' => userdate($entry->timecreated),
            'action' => get_string('logaction_' . $entry->action, 'mod_criticalcoach'),
            'aigrade' => grading::display($instance, $entry->aigrade),
            'oldgrade' => grading::display($instance, $entry->oldgrade),
            'newgrade' => grading::display($instance, $entry->newgrade),
        ];
    }
    $gradedata = [
        'status' => get_string('gradestatus_' . $grade->status, 'mod_criticalcoach'),
        'hasai' => $grade->aigrade !== null,
        'aigrade' => grading::display($instance, $grade->aigrade),
        'aifeedback' => (string)$grade->aifeedback,
        'criteria' => $criteria,
        'hascriteria' => !empty($criteria),
        'published' => $grade->status === grading::STATUS_APPROVED,
        'finalgrade' => grading::display($instance, $grade->finalgrade),
        'finalfeedback' => (string)$grade->finalfeedback,
        'log' => $log,
        'haslog' => !empty($log),
    ];
}

echo $OUTPUT->header();
echo $OUTPUT->render_from_template('mod_criticalcoach/review', [
    'fullname' => fullname($user, has_capability('moodle/site:viewfullnames', $context)),
    'reporturl' => $reporturl->out(false),
    'status' => get_string('status_' . $attempt->status, 'mod_criticalcoach'),
    'attemptnumber' => $attempt->attempt,
    'started' => userdate($attempt->timestarted),
    'finished' => $attempt->timefinished ? userdate($attempt->timefinished) : '',
    'worktext' => (string)$attempt->worktext,
    'workfiles' => $workfiles,
    'messages' => view::messages($conversation->state(), $avatar, false),
    'decisions' => $decisions,
    'hasdecisions' => !empty($decisions),
    'grade' => $gradedata,
]);
if ($form) {
    echo $OUTPUT->heading(get_string('grade_review', 'mod_criticalcoach'), 4);
    $form->display();
}
echo $OUTPUT->footer();
