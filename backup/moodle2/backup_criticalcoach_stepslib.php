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
 * Backup structure of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Defines what a backup of the activity contains.
 *
 * The indexed fragments of the knowledge base are not backed up: they are
 * rebuilt from the documents, which are, when the activity is restored.
 */
class backup_criticalcoach_activity_structure_step extends backup_activity_structure_step {
    /**
     * Defines the structure.
     *
     * @return backup_nested_element
     */
    protected function define_structure() {
        $userinfo = $this->get_setting_value('userinfo');

        $criticalcoach = new backup_nested_element('criticalcoach', ['id'], [
            'name', 'intro', 'introformat', 'coachinstructions', 'questionorder', 'maxquestions', 'rubrictext', 'model',
            'langmode', 'fixedlang', 'disclaimer', 'worksource', 'importcmid', 'closingmessage', 'nextcmid',
            'allowmic', 'readaloud', 'autoplay', 'avataralt', 'maxattempts', 'grade', 'grademode', 'gradingcriteria',
            'completionfinished', 'timecreated', 'timemodified',
        ]);
        $blocks = new backup_nested_element('blocks');
        $block = new backup_nested_element('block', ['id'], ['focus', 'guidance', 'sortorder']);
        $attempts = new backup_nested_element('attempts');
        $attempt = new backup_nested_element('attempt', ['id'], [
            'userid', 'attempt', 'status', 'phase', 'currentquestion', 'totalquestions', 'plan', 'worktext',
            'worksource', 'lang', 'tokensin', 'tokensout', 'timestarted', 'timefinished', 'timemodified',
        ]);
        $messages = new backup_nested_element('messages');
        $message = new backup_nested_element('message', ['id'], ['role', 'kind', 'questionnumber', 'content', 'timecreated']);
        $decisions = new backup_nested_element('decisions');
        $decision = new backup_nested_element('decision', ['id'], [
            'questionnumber', 'blockid', 'focus', 'decision', 'reason', 'note', 'noteauthor', 'timecreated',
        ]);
        $grades = new backup_nested_element('grades');
        $grade = new backup_nested_element('attemptgrade', ['id'], [
            'userid', 'status', 'aigrade', 'aifeedback', 'aicriteria', 'aiattempts', 'finalgrade', 'finalfeedback',
            'reviewerid', 'timeai', 'timereviewed', 'timecreated', 'timemodified',
        ]);
        $logs = new backup_nested_element('gradelogs');
        $log = new backup_nested_element('gradelog', ['id'], [
            'userid', 'action', 'aigrade', 'oldgrade', 'newgrade', 'timecreated',
        ]);

        $criticalcoach->add_child($blocks);
        $blocks->add_child($block);
        $criticalcoach->add_child($attempts);
        $attempts->add_child($attempt);
        $attempt->add_child($messages);
        $messages->add_child($message);
        $attempt->add_child($decisions);
        $decisions->add_child($decision);
        $attempt->add_child($grades);
        $grades->add_child($grade);
        $grade->add_child($logs);
        $logs->add_child($log);

        $criticalcoach->set_source_table('criticalcoach', ['id' => backup::VAR_ACTIVITYID]);
        $block->set_source_table('criticalcoach_blocks', ['criticalcoachid' => backup::VAR_PARENTID], 'sortorder, id');
        if ($userinfo) {
            $attempt->set_source_table('criticalcoach_attempts', ['criticalcoachid' => backup::VAR_PARENTID], 'id');
            $message->set_source_table('criticalcoach_messages', ['attemptid' => backup::VAR_PARENTID], 'id');
            $decision->set_source_table('criticalcoach_decisions', ['attemptid' => backup::VAR_PARENTID], 'id');
            $grade->set_source_table('criticalcoach_grades', ['attemptid' => backup::VAR_PARENTID], 'id');
            $log->set_source_table('criticalcoach_grade_log', ['gradeid' => backup::VAR_PARENTID], 'id');
        }

        $criticalcoach->annotate_ids('scale', 'grade');
        $attempt->annotate_ids('user', 'userid');
        $grade->annotate_ids('user', 'userid');
        $grade->annotate_ids('user', 'reviewerid');
        $log->annotate_ids('user', 'userid');

        $criticalcoach->annotate_files('mod_criticalcoach', 'intro', null);
        $criticalcoach->annotate_files('mod_criticalcoach', 'knowledge', null);
        $criticalcoach->annotate_files('mod_criticalcoach', 'avataridle', null);
        $criticalcoach->annotate_files('mod_criticalcoach', 'avatartalking', null);
        $attempt->annotate_files('mod_criticalcoach', 'work', 'id');

        return $this->prepare_activity_structure($criticalcoach);
    }
}
