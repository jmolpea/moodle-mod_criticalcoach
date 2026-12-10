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
 * Main page of an AI Critical Coach activity.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

require(__DIR__ . '/../../config.php');
require_once(__DIR__ . '/lib.php');
require_once($CFG->libdir . '/completionlib.php');

use mod_criticalcoach\ai\factory;
use mod_criticalcoach\form\work_form;
use mod_criticalcoach\local\attempts;
use mod_criticalcoach\local\conversation;
use mod_criticalcoach\local\grading;
use mod_criticalcoach\local\view;
use mod_criticalcoach\local\work_sources;
use mod_criticalcoach\rag\extractor;

$id = required_param('id', PARAM_INT);
$new = optional_param('new', 0, PARAM_BOOL);

[$course, $cm] = get_course_and_cm_from_cmid($id, 'criticalcoach');
require_login($course, true, $cm);
$context = context_module::instance($cm->id);
require_capability('mod/criticalcoach:view', $context);
$instance = $DB->get_record('criticalcoach', ['id' => $cm->instance], '*', MUST_EXIST);

$PAGE->set_url('/mod/criticalcoach/view.php', ['id' => $cm->id]);
$PAGE->set_title(format_string($instance->name));
$PAGE->set_heading(format_string($course->fullname));
$PAGE->set_context($context);

$event = \mod_criticalcoach\event\course_module_viewed::create(['objectid' => $instance->id, 'context' => $context]);
$event->add_record_snapshot('course', $course);
$event->add_record_snapshot('criticalcoach', $instance);
$event->trigger();
$completion = new completion_info($course);
$completion->set_module_viewed($cm);

$cansubmit = has_capability('mod/criticalcoach:submit', $context, null, false);
$canreport = has_capability('mod/criticalcoach:viewreports', $context);
$ready = factory::is_configured() && $DB->record_exists('criticalcoach_chunks', ['criticalcoachid' => $instance->id]);
$attempt = $cansubmit ? attempts::latest((int)$instance->id, (int)$USER->id) : null;
$canstart = $cansubmit && $ready && attempts::can_start($instance, (int)$USER->id);
$showform = $canstart && (!$attempt || $new);

// The work form is processed before any output, because it redirects.
$form = null;
$formerror = '';
if ($showform) {
    $importable = work_sources::importable($instance, (int)$USER->id);
    $form = new work_form($PAGE->url, [
        'cmid' => $cm->id,
        'worksource' => $instance->worksource,
        'importable' => $importable,
    ]);
    if ($data = $form->get_data()) {
        $parts = [];
        $source = 'text';
        $draftfile = null;
        if (!empty($data->importbutton) && $importable !== null) {
            $parts[] = $importable['text'];
            $source = $importable['source'];
        } else {
            if (trim((string)($data->worktext ?? '')) !== '') {
                $parts[] = trim($data->worktext);
            }
            if (!empty($data->workfile)) {
                $fs = get_file_storage();
                $usercontext = context_user::instance($USER->id);
                $drafts = $fs->get_area_files($usercontext->id, 'user', 'draft', $data->workfile, 'id', false);
                $draftfile = reset($drafts) ?: null;
                if ($draftfile) {
                    $filetext = extractor::from_file($draftfile);
                    if (extractor::is_unreadable($filetext)) {
                        $formerror = get_string('error_workunreadable', 'mod_criticalcoach');
                    } else {
                        $source = empty($parts) ? 'file' : 'both';
                        $parts[] = $filetext;
                    }
                }
            }
        }
        $worktext = trim(implode("\n\n", $parts));
        if ($formerror === '' && extractor::is_unreadable($worktext)) {
            $formerror = get_string('error_workempty', 'mod_criticalcoach');
        }
        if ($formerror === '') {
            $attempt = attempts::start($instance, $cm->get_course_module_record(), (int)$USER->id, $worktext, $source);
            if ($draftfile) {
                file_save_draft_area_files(
                    $data->workfile,
                    $context->id,
                    'mod_criticalcoach',
                    'work',
                    $attempt->id,
                    criticalcoach_work_options()
                );
            }
            redirect($PAGE->url);
        }
    }
}

echo $OUTPUT->header();

if ($canreport) {
    $reporturl = new moodle_url('/mod/criticalcoach/report.php', ['id' => $cm->id]);
    $link = html_writer::link($reporturl, get_string('report', 'mod_criticalcoach'), ['class' => 'btn btn-secondary']);
    echo html_writer::div($link, 'mb-3');
    if (!factory::is_configured()) {
        echo $OUTPUT->notification(get_string('error_notconfigured', 'mod_criticalcoach'), 'warning');
    } else if ($instance->indexstatus !== 'ready') {
        $a = get_string('indexstatus_' . $instance->indexstatus, 'mod_criticalcoach');
        $text = get_string('notready_teacher', 'mod_criticalcoach', $a) . ' ' . s((string)$instance->indexerror);
        echo $OUTPUT->notification($text, 'warning');
    }
}

if (!$cansubmit) {
    echo $OUTPUT->box(get_string('teacherview', 'mod_criticalcoach'), 'generalbox');
} else if ($showform) {
    $notice = s(trim((string)$instance->disclaimer)) . ' ' . get_string('disclaimer_teacher', 'mod_criticalcoach');
    echo $OUTPUT->box($notice, 'generalbox alert alert-info');
    echo $OUTPUT->heading(get_string('work_heading', 'mod_criticalcoach'), 3);
    if ($formerror !== '') {
        echo $OUTPUT->notification($formerror, 'error');
    }
    $form->display();
} else if ($attempt) {
    $conversation = new conversation($attempt, $instance, $cm->get_course_module_record());
    $state = $conversation->state();
    $avatar = view::avatar($instance, $context);
    $finished = $state['finished'];
    $speechlang = view::speech_lang($instance->langmode === 'fixed' ? $instance->fixedlang : current_language());
    $readaloud = !empty($instance->readaloud);

    // The closing block stays hidden until the conversation ends, so it is prepared for both cases.
    $grade = null;
    if (grading::is_graded($instance)) {
        // Nothing of a proposal that waits for a tutor is shown, not even that the AI has graded.
        $grade = ['published' => false];
        $record = $finished ? $DB->get_record('criticalcoach_grades', ['attemptid' => $attempt->id]) : null;
        if ($record && $record->status === grading::STATUS_APPROVED) {
            $grade = [
                'published' => true,
                'value' => grading::display($instance, $record->finalgrade),
                'feedback' => (string)$record->finalfeedback,
            ];
        }
    }

    $newattempturl = '';
    if (($finished && $canstart) || (!$finished && $ready && (int)$instance->maxattempts === 0)) {
        $newattempturl = (new moodle_url('/mod/criticalcoach/view.php', ['id' => $cm->id, 'new' => 1]))->out(false);
    }
    $data = $avatar + [
        'attemptid' => (int)$attempt->id,
        'disclaimer' => trim((string)$instance->disclaimer),
        'progress' => $state['progress'],
        'finished' => $finished,
        'messages' => view::messages($state, $avatar, $readaloud),
        'allowmic' => !empty($instance->allowmic) && !$finished,
        'readaloud' => $readaloud,
        'nexturl' => $state['nexturl'],
        'nextname' => $state['nextname'],
        'grade' => $grade,
        'newattempturl' => $newattempturl,
        'worktext' => (string)$attempt->worktext,
    ];
    echo $OUTPUT->render_from_template('mod_criticalcoach/chat', $data);

    $autoread = $readaloud && !empty($instance->autoplay)
        && (int)get_user_preferences('mod_criticalcoach_autoread', 1) === 1;
    $PAGE->requires->js_call_amd('mod_criticalcoach/chat', 'init', [[
        'attemptid' => (int)$attempt->id,
        'allowmic' => !empty($instance->allowmic),
        'readaloud' => $readaloud,
        'servervoice' => $readaloud && \mod_criticalcoach\ai\provider\openai_speech::enabled(),
        'autoread' => $autoread,
        'lang' => $speechlang,
        'hasavatar' => $avatar['hasavatar'],
        'idleurl' => $avatar['idleurl'],
        'talkingurl' => $avatar['talkingurl'],
        'avataralt' => $avatar['avataralt'],
    ]]);
} else if (!$ready) {
    echo $OUTPUT->notification(get_string('notready', 'mod_criticalcoach'), 'info');
} else {
    echo $OUTPUT->notification(get_string('error_noattemptsleft', 'mod_criticalcoach'), 'info');
}

echo $OUTPUT->footer();
