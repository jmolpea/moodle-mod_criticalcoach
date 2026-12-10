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
 * Library of functions Moodle calls on mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_criticalcoach\local\attempts;
use mod_criticalcoach\local\grading;
use mod_criticalcoach\rag\indexer;

/**
 * Tells Moodle which features the module supports.
 *
 * @param string $feature FEATURE_xx constant.
 * @return mixed True, false or a value; null when the feature is unknown.
 */
function criticalcoach_supports($feature) {
    switch ($feature) {
        case FEATURE_MOD_INTRO:
        case FEATURE_SHOW_DESCRIPTION:
        case FEATURE_BACKUP_MOODLE2:
        case FEATURE_COMPLETION_TRACKS_VIEWS:
        case FEATURE_COMPLETION_HAS_RULES:
        case FEATURE_GRADE_HAS_GRADE:
        case FEATURE_GROUPS:
        case FEATURE_GROUPINGS:
            return true;
        case FEATURE_MOD_PURPOSE:
            return MOD_PURPOSE_ASSESSMENT;
        default:
            return null;
    }
}

/**
 * Options of the knowledge base file manager.
 *
 * @return array
 */
function criticalcoach_knowledge_options(): array {
    return [
        'subdirs' => 0,
        'maxfiles' => 20,
        'maxbytes' => \mod_criticalcoach\rag\extractor::MAX_BYTES,
        'accepted_types' => ['.pdf', '.docx', '.txt', '.md'],
    ];
}

/**
 * Options of the avatar file managers.
 *
 * @return array
 */
function criticalcoach_avatar_options(): array {
    return [
        'subdirs' => 0,
        'maxfiles' => 1,
        'maxbytes' => 5242880,
        'accepted_types' => ['.png', '.jpg', '.jpeg', '.webp', '.gif'],
    ];
}

/**
 * Options of the file manager a participant uploads the work with.
 *
 * @return array
 */
function criticalcoach_work_options(): array {
    return [
        'subdirs' => 0,
        'maxfiles' => 1,
        'maxbytes' => \mod_criticalcoach\rag\extractor::MAX_BYTES,
        'accepted_types' => ['.pdf', '.docx', '.txt', '.md'],
    ];
}

/**
 * Fills the fields a form leaves out and tidies the ones it sends.
 *
 * @param stdClass $data Form data.
 * @return stdClass
 */
function criticalcoach_prepare_data(stdClass $data): stdClass {
    $data->timemodified = time();
    foreach (['allowmic', 'readaloud', 'autoplay', 'completionfinished'] as $checkbox) {
        $data->$checkbox = empty($data->$checkbox) ? 0 : 1;
    }
    $data->maxquestions = max(1, min(20, (int)($data->maxquestions ?? 5)));
    $data->maxattempts = empty($data->maxattempts) ? 0 : 1;
    $data->importcmid = (int)($data->importcmid ?? 0);
    $data->nextcmid = (int)($data->nextcmid ?? 0);
    $data->grade = (int)($data->grade ?? 0);
    // Only a model the site offers is kept; anything else means the default of the site.
    $model = trim((string)($data->model ?? ''));
    $data->model = in_array($model, \mod_criticalcoach\ai\factory::allowed_models(), true) ? $model : '';
    return $data;
}

/**
 * Saves the files and the blocks of an activity and queues the indexing when needed.
 *
 * @param stdClass $data Form data, with the instance id in ->id.
 */
function criticalcoach_save_parts(stdClass $data): void {
    global $DB;
    $context = context_module::instance($data->coursemodule);

    if (isset($data->knowledgefiles)) {
        file_save_draft_area_files(
            $data->knowledgefiles,
            $context->id,
            'mod_criticalcoach',
            'knowledge',
            0,
            criticalcoach_knowledge_options()
        );
    }
    foreach (['avataridle', 'avatartalking'] as $area) {
        if (isset($data->$area)) {
            file_save_draft_area_files($data->$area, $context->id, 'mod_criticalcoach', $area, 0, criticalcoach_avatar_options());
        }
    }

    if (isset($data->blockfocus) && is_array($data->blockfocus)) {
        $existing = $DB->get_records('criticalcoach_blocks', ['criticalcoachid' => $data->id]);
        $kept = [];
        foreach ($data->blockfocus as $index => $focus) {
            $focus = trim((string)$focus);
            if ($focus === '') {
                continue;
            }
            $block = (object)[
                'criticalcoachid' => $data->id,
                'focus' => core_text::substr($focus, 0, 255),
                'guidance' => trim((string)($data->blockguidance[$index] ?? '')),
                'sortorder' => (int)($data->blockorder[$index] ?? ($index + 1)),
            ];
            $blockid = (int)($data->blockid[$index] ?? 0);
            if ($blockid && isset($existing[$blockid])) {
                $block->id = $blockid;
                $DB->update_record('criticalcoach_blocks', $block);
                $kept[$blockid] = true;
            } else {
                $DB->insert_record('criticalcoach_blocks', $block);
            }
        }
        foreach ($existing as $blockid => $block) {
            if (!isset($kept[$blockid])) {
                // Decisions keep the focus text they were taken on, so they survive without the block.
                $DB->set_field('criticalcoach_decisions', 'blockid', null, ['blockid' => $blockid]);
                $DB->delete_records('criticalcoach_blocks', ['id' => $blockid]);
            }
        }
    }

    $instance = $DB->get_record('criticalcoach', ['id' => $data->id], '*', MUST_EXIST);
    indexer::queue_if_changed($instance, $context->id);
}

/**
 * Creates an activity.
 *
 * @param stdClass $data Form data.
 * @param mod_criticalcoach_mod_form|null $mform Form.
 * @return int Id of the new activity.
 */
function criticalcoach_add_instance(stdClass $data, $mform = null): int {
    global $DB;
    $data = criticalcoach_prepare_data($data);
    $data->timecreated = $data->timemodified;
    $data->indexstatus = indexer::STATUS_PENDING;
    $data->id = $DB->insert_record('criticalcoach', $data);
    criticalcoach_save_parts($data);
    criticalcoach_grade_item_update($data);
    return $data->id;
}

/**
 * Updates an activity.
 *
 * @param stdClass $data Form data.
 * @param mod_criticalcoach_mod_form|null $mform Form.
 * @return bool
 */
function criticalcoach_update_instance(stdClass $data, $mform = null): bool {
    global $DB;
    $data = criticalcoach_prepare_data($data);
    $data->id = $data->instance;
    $DB->update_record('criticalcoach', $data);
    criticalcoach_save_parts($data);
    criticalcoach_grade_item_update($data);
    criticalcoach_update_grades($DB->get_record('criticalcoach', ['id' => $data->id], '*', MUST_EXIST));
    return true;
}

/**
 * Deletes an activity with its blocks, attempts and knowledge base.
 *
 * @param int $id Activity id.
 * @return bool
 */
function criticalcoach_delete_instance($id): bool {
    global $DB;
    $instance = $DB->get_record('criticalcoach', ['id' => $id]);
    if (!$instance) {
        return false;
    }
    $attemptids = $DB->get_fieldset_select('criticalcoach_attempts', 'id', 'criticalcoachid = ?', [$id]);
    attempts::delete($attemptids);
    indexer::delete((int)$id);
    $DB->delete_records('criticalcoach_blocks', ['criticalcoachid' => $id]);
    criticalcoach_grade_item_delete($instance);
    $DB->delete_records('criticalcoach', ['id' => $id]);
    return true;
}

/**
 * Creates or updates the grade item of an activity.
 *
 * @param stdClass $instance Activity record or form data, with ->id or ->instance.
 * @param mixed $grades Grades to write, 'reset' to clear them, or null.
 * @return int GRADE_UPDATE_OK and the like.
 */
function criticalcoach_grade_item_update(stdClass $instance, $grades = null): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');

    $params = ['itemname' => $instance->name];
    if (isset($instance->cmidnumber)) {
        $params['idnumber'] = $instance->cmidnumber;
    }
    $grade = (int)$instance->grade;
    if ($grade > 0) {
        $params['gradetype'] = GRADE_TYPE_VALUE;
        $params['grademax'] = $grade;
        $params['grademin'] = 0;
    } else if ($grade < 0) {
        $params['gradetype'] = GRADE_TYPE_SCALE;
        $params['scaleid'] = -$grade;
    } else {
        $params['gradetype'] = GRADE_TYPE_NONE;
    }
    if ($grades === 'reset') {
        $params['reset'] = true;
        $grades = null;
    }
    $instanceid = $instance->id ?? $instance->instance;
    return grade_update('mod/criticalcoach', $instance->course, 'mod', 'criticalcoach', $instanceid, 0, $grades, $params);
}

/**
 * Writes the published grades of an activity to the gradebook.
 *
 * Only approved grades exist for the gradebook: a proposal that waits for a
 * tutor is never written, so a participant cannot see it there.
 *
 * @param stdClass $instance Activity record.
 * @param int $userid One user, or 0 for all.
 * @param bool $nullifnone Whether a user without a grade gets an empty grade.
 */
function criticalcoach_update_grades(stdClass $instance, $userid = 0, $nullifnone = true): void {
    if (!grading::is_graded($instance)) {
        criticalcoach_grade_item_update($instance);
        return;
    }
    $grades = grading::published((int)$instance->id, (int)$userid);
    if ($grades) {
        criticalcoach_grade_item_update($instance, $grades);
    } else if ($userid && $nullifnone) {
        criticalcoach_grade_item_update($instance, (object)['userid' => $userid, 'rawgrade' => null]);
    } else {
        criticalcoach_grade_item_update($instance);
    }
}

/**
 * Deletes the grade item of an activity.
 *
 * @param stdClass $instance Activity record.
 * @return int
 */
function criticalcoach_grade_item_delete(stdClass $instance): int {
    global $CFG;
    require_once($CFG->libdir . '/gradelib.php');
    return grade_update('mod/criticalcoach', $instance->course, 'mod', 'criticalcoach', $instance->id, 0, null, ['deleted' => 1]);
}

/**
 * Adds the custom completion rule to the course module information.
 *
 * @param stdClass $coursemodule Course module.
 * @return cached_cm_info|false
 */
function criticalcoach_get_coursemodule_info($coursemodule) {
    global $DB;
    $fields = 'id, name, intro, introformat, completionfinished';
    $instance = $DB->get_record('criticalcoach', ['id' => $coursemodule->instance], $fields);
    if (!$instance) {
        return false;
    }
    $info = new cached_cm_info();
    $info->name = $instance->name;
    if ($coursemodule->showdescription) {
        $info->content = format_module_intro('criticalcoach', $instance, $coursemodule->id, false);
    }
    if ($coursemodule->completion == COMPLETION_TRACKING_AUTOMATIC) {
        $info->customdata['customcompletionrules']['completionfinished'] = $instance->completionfinished;
    }
    return $info;
}

/**
 * Preferences a user can set from the chat.
 *
 * @return array
 */
function criticalcoach_user_preferences(): array {
    return [
        'mod_criticalcoach_autoread' => [
            'type' => PARAM_INT,
            'null' => NULL_NOT_ALLOWED,
            'default' => 1,
            'choices' => [0, 1],
            'permissioncallback' => [core_user::class, 'is_current_user'],
        ],
    ];
}

/**
 * Adds the report to the navigation of the activity.
 *
 * @param settings_navigation $settings Navigation.
 * @param navigation_node $node Node of the activity.
 */
function criticalcoach_extend_settings_navigation(settings_navigation $settings, navigation_node $node): void {
    $cm = $settings->get_page()->cm;
    if ($cm && has_capability('mod/criticalcoach:viewreports', $cm->context)) {
        $node->add(
            get_string('report', 'mod_criticalcoach'),
            new moodle_url('/mod/criticalcoach/report.php', ['id' => $cm->id]),
            navigation_node::TYPE_SETTING,
            null,
            'criticalcoachreport'
        );
    }
}

/**
 * Serves the files of the plugin.
 *
 * @param stdClass $course Course.
 * @param stdClass $cm Course module.
 * @param context $context Context.
 * @param string $filearea File area.
 * @param array $args Remaining path.
 * @param bool $forcedownload Whether to force the download.
 * @param array $options Extra options.
 * @return bool False when the file is not served.
 */
function criticalcoach_pluginfile($course, $cm, $context, $filearea, $args, $forcedownload, array $options = []) {
    global $DB, $USER;
    if ($context->contextlevel != CONTEXT_MODULE) {
        return false;
    }
    require_login($course, false, $cm);
    $itemid = (int)array_shift($args);
    $filename = array_pop($args);

    switch ($filearea) {
        case 'avataridle':
        case 'avatartalking':
            require_capability('mod/criticalcoach:view', $context);
            $itemid = 0;
            break;
        case 'knowledge':
            // The documents ground the coach; only those who manage the activity download them.
            require_capability('moodle/course:manageactivities', $context);
            $itemid = 0;
            $forcedownload = true;
            break;
        case 'work':
            $attempt = $DB->get_record('criticalcoach_attempts', ['id' => $itemid, 'criticalcoachid' => $cm->instance]);
            if (!$attempt) {
                return false;
            }
            if ((int)$attempt->userid !== (int)$USER->id) {
                require_capability('mod/criticalcoach:viewreports', $context);
                if (!\mod_criticalcoach\local\report::can_see_user($cm, $context, (int)$attempt->userid)) {
                    return false;
                }
                \mod_criticalcoach\event\work_downloaded::create([
                    'context' => $context,
                    'objectid' => $attempt->id,
                    'relateduserid' => $attempt->userid,
                ])->trigger();
            }
            $forcedownload = true;
            break;
        case 'speech':
            // The audio of the coach messages of an attempt is only for its participant.
            $own = $DB->record_exists('criticalcoach_attempts', [
                'id' => $itemid,
                'criticalcoachid' => $cm->instance,
                'userid' => $USER->id,
            ]);
            if (!$own) {
                return false;
            }
            break;
        default:
            return false;
    }

    $fs = get_file_storage();
    $file = $fs->get_file($context->id, 'mod_criticalcoach', $filearea, $itemid, '/', $filename);
    if (!$file || $file->is_directory()) {
        return false;
    }
    send_stored_file($file, 0, 0, $forcedownload, $options);
}

/**
 * Adds the options of the module to the course reset form.
 *
 * @param MoodleQuickForm $mform Form.
 */
function criticalcoach_reset_course_form_definition($mform): void {
    $mform->addElement('header', 'criticalcoachheader', get_string('modulenameplural', 'mod_criticalcoach'));
    $mform->addElement('advcheckbox', 'reset_criticalcoach_attempts', get_string('reset_attempts', 'mod_criticalcoach'));
}

/**
 * Defaults of the course reset form.
 *
 * @param stdClass $course Course.
 * @return array
 */
function criticalcoach_reset_course_form_defaults($course): array {
    return ['reset_criticalcoach_attempts' => 1];
}

/**
 * Deletes the attempts of a course when it is reset.
 *
 * @param stdClass $data Data of the reset form.
 * @return array Status rows.
 */
function criticalcoach_reset_userdata($data): array {
    global $DB;
    $status = [];
    if (!empty($data->reset_criticalcoach_attempts)) {
        foreach ($DB->get_records('criticalcoach', ['course' => $data->courseid]) as $instance) {
            $cm = get_coursemodule_from_instance('criticalcoach', $instance->id, $data->courseid);
            $attemptids = $DB->get_fieldset_select('criticalcoach_attempts', 'id', 'criticalcoachid = ?', [$instance->id]);
            attempts::delete($attemptids, $cm ? context_module::instance($cm->id) : null);
            criticalcoach_grade_item_update($instance, 'reset');
        }
        $status[] = [
            'component' => get_string('modulenameplural', 'mod_criticalcoach'),
            'item' => get_string('reset_attempts', 'mod_criticalcoach'),
            'error' => false,
        ];
    }
    return $status;
}
