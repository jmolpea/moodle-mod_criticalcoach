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
 * Tests of backup and restore.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach;

use mod_criticalcoach\local\grading;
use mod_criticalcoach_test_helper as helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');
require_once($CFG->dirroot . '/backup/util/includes/backup_includes.php');
require_once($CFG->dirroot . '/backup/util/includes/restore_includes.php');

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Tests of backup and restore.
 *
 * @coversNothing
 */
final class backup_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    protected \stdClass $course;

    /** @var \stdClass Activity. */
    protected \stdClass $instance;

    /** @var \stdClass Participant. */
    protected \stdClass $student;

    /** @var \stdClass Tutor. */
    protected \stdClass $teacher;

    /** @var \stdClass Attempt. */
    protected \stdClass $attempt;

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        $this->setAdminUser();
        helper::use_fake_ai();
        $sink = $this->redirectMessages();

        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $page = $this->getDataGenerator()->create_module('page', ['course' => $this->course->id, 'name' => 'Next step']);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $this->instance = $generator->create_instance([
            'course' => $this->course->id,
            'name' => 'Critical review',
            'coachinstructions' => 'Participants submit a policy letter.',
            'maxquestions' => 2,
            'blocks' => ['Ownership', 'Evidence', 'Scope'],
            'rubrictext' => 'The letter names the responsible authority.',
            'closingmessage' => 'Now revise your letter.',
            'nextcmid' => $page->cmid,
            'avataralt' => 'The reviewer',
            'grade' => 100,
            'grademode' => 'aireview',
            'gradingcriteria' => 'Depth of the answers',
        ]);
        $context = \context_module::instance($this->instance->cmid);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_criticalcoach', 'filearea' => 'avataridle',
            'itemid' => 0, 'filepath' => '/', 'filename' => 'idle.png',
        ], 'not really a picture');

        $this->attempt = $generator->create_attempt(['criticalcoachid' => $this->instance->id, 'userid' => $this->student->id]);
        get_file_storage()->create_file_from_string([
            'contextid' => $context->id, 'component' => 'mod_criticalcoach', 'filearea' => 'work',
            'itemid' => $this->attempt->id, 'filepath' => '/', 'filename' => 'letter.txt',
        ], 'The letter.');
        helper::play_question($this->attempt->id, 'reject', 'The annex covers it.');
        helper::coach_turn($this->attempt->id);
        helper::play_question($this->attempt->id, 'adapt', '', 'Add the baseline.');
        helper::coach_turn($this->attempt->id);
        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);
        $gradeid = (int)$DB->get_field('criticalcoach_grades', 'id', ['attemptid' => $this->attempt->id]);
        grading::approve($gradeid, (int)$this->teacher->id, 65.0, 'Reviewed.');
        $sink->close();
    }

    protected function tearDown(): void {
        helper::reset();
        parent::tearDown();
    }

    /**
     * Backs the course up and restores it as a new course.
     *
     * @param bool $userdata Whether user data travels.
     * @return int Id of the new course.
     */
    protected function backup_and_restore(bool $userdata): int {
        global $USER, $CFG;
        $CFG->backup_file_logger_level = \backup::LOG_NONE;

        $bc = new \backup_controller(
            \backup::TYPE_1COURSE,
            $this->course->id,
            \backup::FORMAT_MOODLE,
            \backup::INTERACTIVE_NO,
            \backup::MODE_IMPORT,
            $USER->id
        );
        $bc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $bc->get_plan()->get_setting('users')->set_value($userdata);
        $backupid = $bc->get_backupid();
        $bc->execute_plan();
        $bc->destroy();

        $newcourseid = \restore_dbops::create_new_course('Restored', 'restored' . (int)$userdata, $this->course->category);
        $rc = new \restore_controller(
            $backupid,
            $newcourseid,
            \backup::INTERACTIVE_NO,
            \backup::MODE_GENERAL,
            $USER->id,
            \backup::TARGET_NEW_COURSE
        );
        $rc->get_plan()->get_setting('users')->set_status(\backup_setting::NOT_LOCKED);
        $rc->get_plan()->get_setting('users')->set_value($userdata);
        $this->assertTrue($rc->execute_precheck());
        $rc->execute_plan();
        $rc->destroy();
        return $newcourseid;
    }

    public function test_restore_with_user_data(): void {
        global $DB;
        $newcourseid = $this->backup_and_restore(true);
        $restored = $DB->get_record('criticalcoach', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertNotEquals($this->instance->id, $restored->id);

        // Configuration.
        foreach (
            ['name', 'coachinstructions', 'questionorder', 'maxquestions', 'rubrictext', 'langmode', 'fixedlang', 'disclaimer',
                'worksource', 'closingmessage', 'allowmic', 'readaloud', 'autoplay', 'avataralt', 'maxattempts', 'grade',
                'grademode', 'gradingcriteria', 'completionfinished'] as $field
        ) {
            $this->assertEquals($this->instance->$field, $restored->$field, $field);
        }
        // The next activity is the restored copy, not the original.
        $cm = get_coursemodule_from_instance('criticalcoach', $restored->id, $newcourseid, false, MUST_EXIST);
        $nextcm = $DB->get_record('course_modules', ['id' => $restored->nextcmid], '*', MUST_EXIST);
        $this->assertEquals($newcourseid, $nextcm->course);
        $this->assertNotEquals($this->instance->nextcmid, $restored->nextcmid);

        // Blocks, in order.
        $blocks = $DB->get_records('criticalcoach_blocks', ['criticalcoachid' => $restored->id], 'sortorder, id');
        $this->assertSame(['Ownership', 'Evidence', 'Scope'], array_values(array_column($blocks, 'focus')));

        // Files.
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();
        $this->assertCount(1, $fs->get_area_files($context->id, 'mod_criticalcoach', 'knowledge', 0, 'id', false));
        $this->assertCount(1, $fs->get_area_files($context->id, 'mod_criticalcoach', 'avataridle', 0, 'id', false));

        // The knowledge base is rebuilt from the restored documents.
        $this->assertSame('pending', $restored->indexstatus);
        $this->assertFalse($DB->record_exists('criticalcoach_chunks', ['criticalcoachid' => $restored->id]));
        $this->runAdhocTasks(\mod_criticalcoach\task\index_knowledge::class);
        $this->assertSame('ready', $DB->get_field('criticalcoach', 'indexstatus', ['id' => $restored->id]));
        $this->assertTrue($DB->record_exists('criticalcoach_chunks', ['criticalcoachid' => $restored->id]));

        // Conversation.
        $attempt = $DB->get_record('criticalcoach_attempts', ['criticalcoachid' => $restored->id], '*', MUST_EXIST);
        $this->assertEquals($this->student->id, $attempt->userid);
        $this->assertSame('finished', $attempt->status);
        $this->assertSame($this->attempt->worktext, $attempt->worktext);
        $this->assertEquals(array_slice(array_keys($blocks), 0, 2), json_decode($attempt->plan));
        $original = $DB->get_records('criticalcoach_messages', ['attemptid' => $this->attempt->id], 'id');
        $copied = $DB->get_records('criticalcoach_messages', ['attemptid' => $attempt->id], 'id');
        $this->assertSame(array_column($original, 'content'), array_column($copied, 'content'));
        $this->assertSame(array_column($original, 'kind'), array_column($copied, 'kind'));
        $this->assertCount(1, $fs->get_area_files($context->id, 'mod_criticalcoach', 'work', $attempt->id, 'id', false));

        // Decisions, pointing to the restored blocks.
        $decisions = array_values($DB->get_records('criticalcoach_decisions', ['attemptid' => $attempt->id], 'questionnumber'));
        $this->assertSame('reject', $decisions[0]->decision);
        $this->assertSame('The annex covers it.', $decisions[0]->reason);
        $this->assertSame('Add the baseline.', $decisions[1]->note);
        $this->assertArrayHasKey($decisions[0]->blockid, $blocks);

        // Grade and its history.
        $grade = $DB->get_record('criticalcoach_grades', ['attemptid' => $attempt->id], '*', MUST_EXIST);
        $this->assertEquals($restored->id, $grade->criticalcoachid);
        $this->assertSame('approved', $grade->status);
        $this->assertEquals(80, $grade->aigrade);
        $this->assertEquals(65, $grade->finalgrade);
        $this->assertEquals($this->teacher->id, $grade->reviewerid);
        $log = $DB->get_record('criticalcoach_grade_log', ['gradeid' => $grade->id], '*', MUST_EXIST);
        $this->assertSame('modify', $log->action);
        $this->assertEquals(65, $log->newgrade);
    }

    public function test_restore_without_user_data(): void {
        global $DB;
        $newcourseid = $this->backup_and_restore(false);
        $restored = $DB->get_record('criticalcoach', ['course' => $newcourseid], '*', MUST_EXIST);
        $this->assertSame('Critical review', $restored->name);
        $this->assertSame(3, $DB->count_records('criticalcoach_blocks', ['criticalcoachid' => $restored->id]));
        $this->assertSame(0, $DB->count_records('criticalcoach_attempts', ['criticalcoachid' => $restored->id]));
        $this->assertSame(0, $DB->count_records('criticalcoach_grades', ['criticalcoachid' => $restored->id]));

        $cm = get_coursemodule_from_instance('criticalcoach', $restored->id, $newcourseid, false, MUST_EXIST);
        $context = \context_module::instance($cm->id);
        $fs = get_file_storage();
        $this->assertCount(1, $fs->get_area_files($context->id, 'mod_criticalcoach', 'knowledge', 0, 'id', false));
        $this->assertCount(0, $fs->get_area_files($context->id, 'mod_criticalcoach', 'work', false, 'id', false));
    }
}
