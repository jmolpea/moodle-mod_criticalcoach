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
 * Restore structure of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Restores an activity from its backup.
 */
class restore_criticalcoach_activity_structure_step extends restore_activity_structure_step {
    /**
     * Defines the paths of the backup file that are processed.
     *
     * @return restore_path_element[]
     */
    protected function define_structure() {
        $paths = [
            new restore_path_element('criticalcoach', '/activity/criticalcoach'),
            new restore_path_element('criticalcoach_block', '/activity/criticalcoach/blocks/block'),
        ];
        if ($this->get_setting_value('userinfo')) {
            $attempt = '/activity/criticalcoach/attempts/attempt';
            $paths[] = new restore_path_element('criticalcoach_attempt', $attempt);
            $paths[] = new restore_path_element('criticalcoach_message', $attempt . '/messages/message');
            $paths[] = new restore_path_element('criticalcoach_decision', $attempt . '/decisions/decision');
            $paths[] = new restore_path_element('criticalcoach_grade', $attempt . '/grades/attemptgrade');
            $paths[] = new restore_path_element('criticalcoach_gradelog', $attempt . '/grades/attemptgrade/gradelogs/gradelog');
        }
        return $this->prepare_activity_structure($paths);
    }

    /**
     * Restores the activity record.
     *
     * @param array $data Data of the element.
     */
    protected function process_criticalcoach($data) {
        global $DB;
        $data = (object)$data;
        $data->course = $this->get_courseid();
        if ($data->grade < 0) {
            $data->grade = -($this->get_mappingid('scale', abs($data->grade)));
        }
        $data->model = (string)($data->model ?? '');
        // The fragments are rebuilt from the restored documents.
        $data->indexstatus = 'pending';
        $data->indexerror = null;
        $data->indexhash = null;
        $data->timeindexed = 0;
        $newid = $DB->insert_record('criticalcoach', $data);
        $this->apply_activity_instance($newid);
    }

    /**
     * Restores a block of critical questions.
     *
     * @param array $data Data of the element.
     */
    protected function process_criticalcoach_block($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->criticalcoachid = $this->get_new_parentid('criticalcoach');
        $newid = $DB->insert_record('criticalcoach_blocks', $data);
        $this->set_mapping('criticalcoach_block', $oldid, $newid);
    }

    /**
     * Restores an attempt.
     *
     * @param array $data Data of the element.
     */
    protected function process_criticalcoach_attempt($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->criticalcoachid = $this->get_new_parentid('criticalcoach');
        $data->userid = $this->get_mappingid('user', $data->userid);
        // The plan lists the blocks of each question by id.
        $plan = json_decode((string)$data->plan, true);
        if (is_array($plan)) {
            $data->plan = json_encode(array_map(fn($blockid) => (int)$this->get_mappingid('criticalcoach_block', $blockid), $plan));
        }
        $newid = $DB->insert_record('criticalcoach_attempts', $data);
        $this->set_mapping('criticalcoach_attempt', $oldid, $newid, true);
    }

    /**
     * Restores a message.
     *
     * @param array $data Data of the element.
     */
    protected function process_criticalcoach_message($data) {
        global $DB;
        $data = (object)$data;
        $data->attemptid = $this->get_new_parentid('criticalcoach_attempt');
        $DB->insert_record('criticalcoach_messages', $data);
    }

    /**
     * Restores a decision.
     *
     * @param array $data Data of the element.
     */
    protected function process_criticalcoach_decision($data) {
        global $DB;
        $data = (object)$data;
        $data->attemptid = $this->get_new_parentid('criticalcoach_attempt');
        $data->blockid = $data->blockid ? ($this->get_mappingid('criticalcoach_block', $data->blockid) ?: null) : null;
        $DB->insert_record('criticalcoach_decisions', $data);
    }

    /**
     * Restores the grade of an attempt.
     *
     * @param array $data Data of the element.
     */
    protected function process_criticalcoach_grade($data) {
        global $DB;
        $data = (object)$data;
        $oldid = $data->id;
        $data->attemptid = $this->get_new_parentid('criticalcoach_attempt');
        $data->criticalcoachid = $this->get_new_parentid('criticalcoach');
        $data->userid = $this->get_mappingid('user', $data->userid);
        $data->reviewerid = $data->reviewerid ? ($this->get_mappingid('user', $data->reviewerid) ?: null) : null;
        $newid = $DB->insert_record('criticalcoach_grades', $data);
        $this->set_mapping('criticalcoach_grade', $oldid, $newid);
    }

    /**
     * Restores an entry of the grade history.
     *
     * @param array $data Data of the element.
     */
    protected function process_criticalcoach_gradelog($data) {
        global $DB;
        $data = (object)$data;
        $data->gradeid = $this->get_new_parentid('criticalcoach_grade');
        $data->userid = $this->get_mappingid('user', $data->userid);
        if ($data->userid) {
            $DB->insert_record('criticalcoach_grade_log', $data);
        }
    }

    /**
     * Restores the files and queues the indexing of the documents.
     */
    protected function after_execute() {
        $this->add_related_files('mod_criticalcoach', 'intro', null);
        $this->add_related_files('mod_criticalcoach', 'knowledge', null);
        $this->add_related_files('mod_criticalcoach', 'avataridle', null);
        $this->add_related_files('mod_criticalcoach', 'avatartalking', null);
        $this->add_related_files('mod_criticalcoach', 'work', 'criticalcoach_attempt');
    }

    /**
     * Once every activity of the course exists: points the activity to the
     * restored copies of the activities it refers to, and indexes its documents.
     */
    protected function after_restore() {
        global $DB;
        $instanceid = $this->task->get_activityid();
        $instance = $DB->get_record('criticalcoach', ['id' => $instanceid], 'id, importcmid, nextcmid');
        if (!$instance) {
            return;
        }
        foreach (['importcmid', 'nextcmid'] as $field) {
            if ($instance->$field) {
                // An activity that is not part of the restore cannot be linked.
                $instance->$field = (int)$this->get_mappingid('course_module', $instance->$field);
            }
        }
        $DB->update_record('criticalcoach', $instance);
        \mod_criticalcoach\rag\indexer::queue((int)$instanceid);
    }
}
