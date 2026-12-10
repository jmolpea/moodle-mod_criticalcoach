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
 * Tests of the grading modes and of the review by a tutor.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach;

use mod_criticalcoach\ai\api_exception;
use mod_criticalcoach\event;
use mod_criticalcoach\local\grading;
use mod_criticalcoach\local\report;
use mod_criticalcoach_fake_chat_provider as fake;
use mod_criticalcoach_test_helper as helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');
require_once($CFG->libdir . '/gradelib.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\local\grading::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\local\report::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\task\grade_attempt::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\task\retry_grading::class)]
/**
 * Tests of the grading modes and of the review by a tutor.
 *
 * @covers \mod_criticalcoach\local\grading
 * @covers \mod_criticalcoach\local\report
 * @covers \mod_criticalcoach\task\grade_attempt
 * @covers \mod_criticalcoach\task\retry_grading
 */
final class grading_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    protected \stdClass $course;

    /** @var \stdClass Participant. */
    protected \stdClass $student;

    /** @var \stdClass Tutor. */
    protected \stdClass $teacher;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        helper::use_fake_ai();
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
    }

    protected function tearDown(): void {
        helper::reset();
        parent::tearDown();
    }

    /**
     * Creates an activity and plays a whole conversation of the participant.
     *
     * @param array $record Fields of the activity.
     * @param \stdClass|null $user Participant; the default one when null.
     * @return array The activity and the grade record of the attempt, or null when there is none.
     */
    protected function finish(array $record, ?\stdClass $user = null): array {
        global $DB;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $instance = $generator->create_instance(['course' => $this->course->id, 'maxquestions' => 1] + $record);
        $attempt = $generator->create_attempt(['criticalcoachid' => $instance->id, 'userid' => ($user ?? $this->student)->id]);
        helper::play_all($attempt->id);
        return [$instance, $DB->get_record('criticalcoach_grades', ['attemptid' => $attempt->id]) ?: null];
    }

    /**
     * A grade leaves a Moodle event when it becomes final, with who published it and how.
     */
    public function test_publishing_a_grade_is_logged(): void {
        $sink = $this->redirectEvents();
        [, $grade] = $this->finish(['grade' => 100, 'grademode' => 'aireview']);
        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);
        $published = array_filter($sink->get_events(), static fn($e) => $e instanceof event\grade_published);
        $this->assertCount(0, $published);

        $this->setUser($this->teacher);
        grading::approve((int)$grade->id, (int)$this->teacher->id, 60.0, 'Reviewed.');
        $published = array_values(array_filter($sink->get_events(), static fn($e) => $e instanceof event\grade_published));
        $sink->close();
        $this->assertCount(1, $published);
        $this->assertEquals($grade->id, $published[0]->objectid);
        $this->assertEquals($this->student->id, $published[0]->relateduserid);
        $this->assertEquals($this->teacher->id, $published[0]->userid);
        $this->assertSame('modify', $published[0]->other['action']);
        $this->assertEquals($grade->attemptid, $published[0]->other['attemptid']);
        $this->assertNotEmpty($published[0]->get_description());
    }

    /**
     * Grade of a user in the gradebook.
     *
     * @param \stdClass $instance Activity.
     * @param int|null $userid User; the default participant when null.
     * @return \stdClass|null Grade, or null when the gradebook has none.
     */
    protected function gradebook(\stdClass $instance, ?int $userid = null): ?\stdClass {
        $userid = $userid ?? (int)$this->student->id;
        $grades = grade_get_grades($this->course->id, 'mod', 'criticalcoach', $instance->id, $userid);
        $grade = $grades->items[0]->grades[$userid] ?? null;
        return ($grade === null || $grade->grade === null) ? null : $grade;
    }

    public function test_no_grade(): void {
        global $DB;
        [$instance, $grade] = $this->finish(['grade' => 0]);
        $this->assertNull($grade);
        $this->assertFalse(grading::is_graded($instance));
        $this->assertSame(0, $DB->count_records('grade_items', ['itemmodule' => 'criticalcoach', 'iteminstance' => $instance->id]));
        $this->assertNotContains('grade', fake::tasks());
    }

    public function test_grade_by_completion(): void {
        [$instance, $grade] = $this->finish(['grade' => 50, 'grademode' => 'completion']);
        $this->assertSame(grading::STATUS_APPROVED, $grade->status);
        $this->assertEquals(50, $grade->finalgrade);
        $this->assertEquals(50, $this->gradebook($instance)->grade);
        $this->assertNotContains('grade', fake::tasks());
    }

    public function test_manual_grade_by_the_tutor(): void {
        global $DB;
        $sink = $this->redirectMessages();
        [$instance, $grade] = $this->finish(['grade' => 100, 'grademode' => 'manual']);
        $this->assertSame(grading::STATUS_MANUAL, $grade->status);
        $this->assertNull($this->gradebook($instance));
        $this->assertNotContains('grade', fake::tasks());

        // There is no proposal to accept.
        try {
            grading::approve((int)$grade->id, (int)$this->teacher->id);
            $this->fail('An empty grade was approved.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_nograde', $e->errorcode);
        }

        grading::approve((int)$grade->id, (int)$this->teacher->id, 70.0, 'Good reasons.');
        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertSame(grading::STATUS_APPROVED, $stored->status);
        $this->assertEquals(70, $this->gradebook($instance)->grade);
        $this->assertSame('Good reasons.', $this->gradebook($instance)->str_feedback);
        $log = $DB->get_record('criticalcoach_grade_log', ['gradeid' => $grade->id]);
        $this->assertSame('manual', $log->action);
        $this->assertNull($log->aigrade);
        $sink->close();
    }

    public function test_automatic_ai_grade_is_published_at_once(): void {
        fake::$grade = 80;
        [$instance, $grade] = $this->finish(['grade' => 50, 'grademode' => 'ai']);
        $this->assertSame(grading::STATUS_PENDINGAI, $grade->status);
        $this->assertNull($this->gradebook($instance));

        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);
        global $DB;
        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertSame(grading::STATUS_APPROVED, $stored->status);
        // 80 % of 50 points.
        $this->assertEquals(40, $stored->aigrade);
        $this->assertEquals(40, $this->gradebook($instance)->grade);
        $this->assertContains('grade', fake::tasks());
        $this->assertStringContainsString('You do not grade the formal quality of the work', end(fake::$calls)['system']);
    }

    public function test_ai_grade_with_review_stays_hidden_until_approved(): void {
        global $DB;
        $sink = $this->redirectMessages();
        fake::$grade = 60;
        [$instance, $grade] = $this->finish([
            'grade' => 100,
            'grademode' => 'aireview',
            'gradingcriteria' => "Depth of the answers\nUse of the evidence",
        ]);
        $this->assertSame(grading::STATUS_PENDINGAI, $grade->status);
        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);

        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertSame(grading::STATUS_PROPOSED, $stored->status);
        $this->assertEquals(60, $stored->aigrade);
        $this->assertNull($stored->finalgrade);
        $this->assertNotEmpty(json_decode($stored->aicriteria, true)[0]['justification']);
        $this->assertStringContainsString('Use of the evidence', end(fake::$calls)['user']);
        // Nothing reaches the gradebook, and the tutor is told.
        $this->assertNull($this->gradebook($instance));
        $this->assertSame([], grading::published((int)$instance->id));
        $messages = $sink->get_messages();
        $this->assertCount(1, $messages);
        $this->assertEquals($this->teacher->id, $messages[0]->useridto);
        $this->assertSame('gradereview', $messages[0]->eventtype);

        // The tutor changes the proposal: the change is recorded with both grades.
        grading::approve((int)$grade->id, (int)$this->teacher->id, 75.0, 'Stronger than the AI thought.');
        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertSame(grading::STATUS_APPROVED, $stored->status);
        $this->assertEquals(60, $stored->aigrade);
        $this->assertEquals(75, $stored->finalgrade);
        $this->assertEquals($this->teacher->id, $stored->reviewerid);
        $this->assertEquals(75, $this->gradebook($instance)->grade);
        $log = $DB->get_record('criticalcoach_grade_log', ['gradeid' => $grade->id]);
        $this->assertSame('modify', $log->action);
        $this->assertEquals($this->teacher->id, $log->userid);
        $this->assertEquals(60, $log->aigrade);
        $this->assertNull($log->oldgrade);
        $this->assertEquals(75, $log->newgrade);
        $this->assertGreaterThan(0, (int)$log->timecreated);
        $sink->close();
    }

    public function test_approving_a_proposal_as_it_is(): void {
        global $DB;
        $sink = $this->redirectMessages();
        [$instance, $grade] = $this->finish(['grade' => 100, 'grademode' => 'aireview']);
        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);
        grading::approve((int)$grade->id, (int)$this->teacher->id);

        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertEquals($stored->aigrade, $stored->finalgrade);
        $this->assertSame($stored->aifeedback, $stored->finalfeedback);
        $this->assertSame('approve', $DB->get_field('criticalcoach_grade_log', 'action', ['gradeid' => $grade->id]));
        $this->assertEquals(80, $this->gradebook($instance)->grade);
        $sink->close();
    }

    public function test_scale_grades(): void {
        global $DB;
        $sink = $this->redirectMessages();
        $scale = $this->getDataGenerator()->create_scale(['scale' => 'Poor,Fair,Good,Excellent']);
        fake::$grade = 100;
        [$instance, $grade] = $this->finish(['grade' => -$scale->id, 'grademode' => 'aireview']);
        $this->assertEquals(4, grading::max_grade($instance));
        $this->assertEquals(1, grading::from_percent($instance, 0));
        $this->assertEquals(4, grading::from_percent($instance, 100));

        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);
        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertEquals(4, $stored->aigrade);
        $this->assertSame('Excellent', grading::display($instance, $stored->aigrade));
        grading::approve((int)$grade->id, (int)$this->teacher->id, 3.0);
        $this->assertEquals(3, $this->gradebook($instance)->grade);
        $sink->close();
    }

    public function test_failed_ai_grading_is_retried_and_then_goes_to_the_tutor(): void {
        global $DB;
        $sink = $this->redirectMessages();
        [$instance, $grade] = $this->finish(['grade' => 100, 'grademode' => 'aireview']);

        // First failure: the provider is down.
        fake::$queue[] = new api_exception(503, 'down');
        $this->assertFalse(grading::run_ai((int)$grade->id));
        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertSame(grading::STATUS_PENDINGAI, $stored->status);
        $this->assertEquals(1, $stored->aiattempts);

        // The scheduled task waits before trying again.
        $task = new \mod_criticalcoach\task\retry_grading();
        fake::$queue[] = 'The participation deserves an 8 out of 10.';
        $task->execute();
        $this->assertEquals(1, $DB->get_field('criticalcoach_grades', 'aiattempts', ['id' => $grade->id]));

        // Second failure: an answer that is not the JSON asked for is never read as a grade.
        $DB->set_field('criticalcoach_grades', 'timemodified', time() - 3600, ['id' => $grade->id]);
        $task->execute();
        $this->assertEquals(2, $DB->get_field('criticalcoach_grades', 'aiattempts', ['id' => $grade->id]));

        // Third failure: a grade out of range.
        $DB->set_field('criticalcoach_grades', 'timemodified', time() - 3600, ['id' => $grade->id]);
        fake::$queue[] = json_encode(['grade' => 180, 'feedback' => 'x', 'criteria' => []]);
        $task->execute();
        $stored = $DB->get_record('criticalcoach_grades', ['id' => $grade->id]);
        $this->assertSame(grading::STATUS_MANUAL, $stored->status);
        $this->assertEquals(3, $stored->aiattempts);
        $this->assertNull($stored->aigrade);
        $this->assertNull($this->gradebook($instance));
        $this->assertCount(1, $sink->get_messages());

        // It is not tried again.
        $calls = count(fake::$calls);
        $DB->set_field('criticalcoach_grades', 'timemodified', time() - 3600, ['id' => $grade->id]);
        $task->execute();
        $this->assertCount($calls, fake::$calls);
        $sink->close();
    }

    public function test_retry_task_grades_what_was_left_pending(): void {
        global $DB;
        $sink = $this->redirectMessages();
        [, $grade] = $this->finish(['grade' => 100, 'grademode' => 'aireview']);
        $DB->delete_records('task_adhoc');
        $DB->set_field('criticalcoach_grades', 'timemodified', time() - 3600, ['id' => $grade->id]);
        (new \mod_criticalcoach\task\retry_grading())->execute();
        $this->assertSame(grading::STATUS_PROPOSED, $DB->get_field('criticalcoach_grades', 'status', ['id' => $grade->id]));
        $sink->close();
    }

    public function test_best_published_grade_goes_to_the_gradebook(): void {
        global $DB;
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $instance = $generator->create_instance([
            'course' => $this->course->id, 'maxquestions' => 1, 'grade' => 100, 'grademode' => 'manual',
        ]);
        $sink = $this->redirectMessages();
        foreach ([40.0, 90.0, 60.0] as $value) {
            $attempt = $generator->create_attempt(['criticalcoachid' => $instance->id, 'userid' => $this->student->id]);
            helper::play_all($attempt->id);
            $gradeid = (int)$DB->get_field('criticalcoach_grades', 'id', ['attemptid' => $attempt->id]);
            grading::approve($gradeid, (int)$this->teacher->id, $value);
        }
        $this->assertEquals(90, $this->gradebook($instance)->grade);

        // The report keeps every attempt, each with its own grade.
        $cm = get_fast_modinfo($this->course)->get_cm($instance->cmid);
        $this->setUser($this->teacher);
        $rows = report::rows($instance, $cm, \context_module::instance($cm->id), 0, false);
        $this->assertSame([1, 2, 3], array_column($rows, 'attempt'));
        $this->assertSame(['Attempt 1', 'Attempt 2', 'Attempt 3'], array_column($rows, 'attemptlabel'));
        $this->assertStringContainsString('40', $rows[0]['grade']);
        $this->assertStringContainsString('90', $rows[1]['grade']);
        $this->assertStringContainsString('60', $rows[2]['grade']);
        $this->assertCount(3, array_unique(array_column($rows, 'attempturl')));
        $sink->close();
    }

    public function test_report_rows_filter_and_groups(): void {
        global $DB;
        $sink = $this->redirectMessages();
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $idle = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $tutor = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $groupa = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        groups_add_member($groupa, $this->student);
        groups_add_member($groupa, $tutor);
        groups_add_member($groupb, $other);

        [$instance, $grade] = $this->finish(['grade' => 100, 'grademode' => 'aireview', 'groupmode' => SEPARATEGROUPS]);
        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $generator->create_attempt(['criticalcoachid' => $instance->id, 'userid' => $other->id]);

        $cm = get_fast_modinfo($this->course)->get_cm($instance->cmid);
        $context = \context_module::instance($cm->id);

        $this->setUser($this->teacher);
        $rows = report::rows($instance, $cm, $context, 0, false);
        $this->assertCount(3, $rows);
        $byname = array_column($rows, null, 'fullname');
        $mine = $byname[fullname($this->student)];
        $this->assertSame('Finished', $mine['status']);
        $this->assertSame('1 of 1', $mine['questions']);
        $this->assertStringContainsString('AI proposal: 80', $mine['grade']);
        $this->assertSame('In progress', $byname[fullname($other)]['status']);
        $this->assertSame('Not started', $byname[fullname($idle)]['status']);

        $this->assertSame(1, $mine['attempt']);
        $this->assertSame('', $byname[fullname($idle)]['attempt']);

        // Pending review only.
        $pending = report::rows($instance, $cm, $context, 0, true);
        $this->assertCount(1, $pending);
        $this->assertSame(fullname($this->student), $pending[0]['fullname']);
        grading::approve((int)$grade->id, (int)$this->teacher->id);
        $this->assertSame([], report::rows($instance, $cm, $context, 0, true));

        // A tutor without access to all groups only sees their own group.
        $this->setUser($tutor);
        $rows = report::rows($instance, $cm, $context, 0, false);
        $this->assertSame([fullname($this->student)], array_column($rows, 'fullname'));
        $this->assertTrue(report::can_see_user($cm, $context, (int)$this->student->id));
        $this->assertFalse(report::can_see_user($cm, $context, (int)$other->id));

        // Students have no access to the report at all.
        $this->assertFalse(has_capability('mod/criticalcoach:viewreports', $context, $this->student));
        $this->assertFalse(has_capability('mod/criticalcoach:grade', $context, $this->student));
        $this->assertTrue(has_capability('mod/criticalcoach:grade', $context, $tutor));
        $sink->close();
    }

    public function test_tutors_of_other_groups_are_not_notified(): void {
        $sink = $this->redirectMessages();
        $tutora = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $tutorb = $this->getDataGenerator()->create_and_enrol($this->course, 'teacher');
        $groupa = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        $groupb = $this->getDataGenerator()->create_group(['courseid' => $this->course->id]);
        groups_add_member($groupa, $this->student);
        groups_add_member($groupa, $tutora);
        groups_add_member($groupb, $tutorb);

        $this->finish(['grade' => 100, 'grademode' => 'aireview', 'groupmode' => SEPARATEGROUPS]);
        $this->runAdhocTasks(\mod_criticalcoach\task\grade_attempt::class);
        $reviews = array_filter($sink->get_messages(), static fn($message) => $message->eventtype === 'gradereview');
        $to = array_values(array_map(static fn($message) => (int)$message->useridto, $reviews));
        sort($to);
        $expected = [(int)$this->teacher->id, (int)$tutora->id];
        sort($expected);
        $this->assertSame($expected, $to);
        $sink->close();
    }
}
