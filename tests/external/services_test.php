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
 * Tests of the web services of the chat.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\external;

use core_external\external_api;
use mod_criticalcoach\ai\api_exception;
use mod_criticalcoach_fake_chat_provider as fake;
use mod_criticalcoach_test_helper as helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\external\get_state::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\external\next_turn::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\external\submit_answer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\external\submit_decision::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\external\helper::class)]
/**
 * Tests of the web services of the chat.
 *
 * @covers \mod_criticalcoach\external\get_state
 * @covers \mod_criticalcoach\external\next_turn
 * @covers \mod_criticalcoach\external\submit_answer
 * @covers \mod_criticalcoach\external\submit_decision
 * @covers \mod_criticalcoach\external\helper
 */
final class services_test extends \advanced_testcase {
    /** @var \stdClass Course. */
    protected \stdClass $course;

    /** @var \stdClass Participant. */
    protected \stdClass $student;

    /** @var \stdClass Attempt. */
    protected \stdClass $attempt;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        helper::use_fake_ai();
        $this->course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $instance = $generator->create_instance(['course' => $this->course->id, 'maxquestions' => 1]);
        $this->attempt = $generator->create_attempt(['criticalcoachid' => $instance->id, 'userid' => $this->student->id]);
    }

    protected function tearDown(): void {
        helper::reset();
        parent::tearDown();
    }

    /**
     * Calls a service and cleans its result as the web service layer does.
     *
     * @param string $class Class of the service.
     * @param array $args Arguments.
     * @return array
     */
    protected function call(string $class, array $args): array {
        $result = $class::execute(...$args);
        return external_api::clean_returnvalue($class::execute_returns(), $result);
    }

    public function test_whole_conversation_through_the_services(): void {
        $this->setUser($this->student);
        $id = (int)$this->attempt->id;

        $state = $this->call(get_state::class, [$id]);
        $this->assertSame('coach', $state['awaiting']);
        $this->assertSame([], $state['messages']);
        $this->assertCount(0, fake::$calls);

        $state = $this->call(next_turn::class, [$id]);
        $this->assertSame('answer', $state['awaiting']);
        $this->assertSame('', $state['error']);
        $this->assertCount(1, $state['messages']);

        // Calling it again when nothing is pending changes nothing.
        $state = $this->call(next_turn::class, [$id]);
        $this->assertCount(1, $state['messages']);

        // The answer and the turn of the coach that follows travel in one call.
        $state = $this->call(submit_answer::class, [$id, 'The annex has the figure.']);
        $this->assertSame('decision', $state['awaiting']);

        $state = $this->call(submit_decision::class, [$id, 'reject', 'The annex <b>covers</b> it.', '']);
        $this->assertTrue($state['finished']);
        $this->assertSame('none', $state['awaiting']);
        $summary = end($state['messages']);
        $this->assertSame('summary', $summary['kind']);
        $this->assertStringContainsString('Reason: The annex covers it.', $summary['content']);
    }

    public function test_reject_without_reason_is_refused(): void {
        $this->setUser($this->student);
        $id = (int)$this->attempt->id;
        $this->call(next_turn::class, [$id]);
        $this->call(submit_answer::class, [$id, 'No.']);
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('Give a brief reason');
        $this->call(submit_decision::class, [$id, 'reject', '', '']);
    }

    public function test_ai_failure_is_reported_and_can_be_retried(): void {
        $this->setUser($this->student);
        $id = (int)$this->attempt->id;
        fake::$queue[] = new api_exception(503, 'down');
        $state = $this->call(next_turn::class, [$id]);
        $this->assertSame('coach', $state['awaiting']);
        $this->assertStringContainsString('could not answer right now', $state['error']);
        $this->assertSame([], $state['messages']);

        $state = $this->call(next_turn::class, [$id]);
        $this->assertSame('', $state['error']);
        $this->assertSame('answer', $state['awaiting']);

        // The answer is kept even when the coach turn after it fails.
        fake::$queue[] = new api_exception(503, 'down');
        $state = $this->call(submit_answer::class, [$id, 'My answer.']);
        $this->assertNotSame('', $state['error']);
        $this->assertSame('coach', $state['awaiting']);
        $this->assertSame('My answer.', end($state['messages'])['content']);
    }

    public function test_only_the_owner_can_use_the_services(): void {
        $id = (int)$this->attempt->id;
        $other = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->setUser($other);
        try {
            $this->call(get_state::class, [$id]);
            $this->fail('Another participant read the conversation.');
        } catch (\moodle_exception $e) {
            $this->assertSame('error_notyourattempt', $e->errorcode);
        }

        // Not even a teacher: the report is the way to read conversations.
        $teacher = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $this->setUser($teacher);
        $this->expectException(\moodle_exception::class);
        $this->call(next_turn::class, [$id]);
    }

    public function test_user_outside_the_course_is_refused(): void {
        $this->setUser($this->getDataGenerator()->create_user());
        $this->expectException(\moodle_exception::class);
        $this->call(get_state::class, [(int)$this->attempt->id]);
    }
}
