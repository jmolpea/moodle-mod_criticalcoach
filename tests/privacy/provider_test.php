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
 * Tests of the privacy provider.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_criticalcoach\local\grading;
use mod_criticalcoach_test_helper as helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\privacy\provider::class)]
/**
 * Tests of the privacy provider.
 *
 * @covers \mod_criticalcoach\privacy\provider
 */
final class provider_test extends \core_privacy\tests\provider_testcase {
    /** @var \stdClass Course. */
    protected \stdClass $course;

    /** @var \stdClass Activity. */
    protected \stdClass $instance;

    /** @var \context_module Context of the activity. */
    protected \context_module $context;

    /** @var \stdClass First participant. */
    protected \stdClass $ana;

    /** @var \stdClass Second participant. */
    protected \stdClass $ben;

    /** @var \stdClass Tutor. */
    protected \stdClass $tutor;

    /** @var \stdClass[] Attempts by user id. */
    protected array $attempts = [];

    protected function setUp(): void {
        global $DB;
        parent::setUp();
        $this->resetAfterTest();
        helper::use_fake_ai();
        $sink = $this->redirectMessages();
        $this->course = $this->getDataGenerator()->create_course();
        $this->ana = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->ben = $this->getDataGenerator()->create_and_enrol($this->course, 'student');
        $this->tutor = $this->getDataGenerator()->create_and_enrol($this->course, 'editingteacher');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $this->instance = $generator->create_instance([
            'course' => $this->course->id, 'maxquestions' => 1, 'grade' => 100, 'grademode' => 'manual',
        ]);
        $this->context = \context_module::instance($this->instance->cmid);
        foreach ([$this->ana, $this->ben] as $user) {
            $attempt = $generator->create_attempt([
                'criticalcoachid' => $this->instance->id,
                'userid' => $user->id,
                'worktext' => 'Work of user ' . $user->id,
            ]);
            helper::play_all($attempt->id);
            get_file_storage()->create_file_from_string([
                'contextid' => $this->context->id, 'component' => 'mod_criticalcoach', 'filearea' => 'work',
                'itemid' => $attempt->id, 'filepath' => '/', 'filename' => 'work.txt',
            ], 'Work file of user ' . $user->id);
            $gradeid = (int)$DB->get_field('criticalcoach_grades', 'id', ['attemptid' => $attempt->id]);
            grading::approve($gradeid, (int)$this->tutor->id, 70.0, 'Comment for ' . $user->id);
            $this->attempts[$user->id] = $attempt;
        }
        $sink->close();
    }

    public function tearDown(): void {
        helper::reset();
        parent::tearDown();
    }

    public function test_metadata(): void {
        $collection = provider::get_metadata(new collection('mod_criticalcoach'));
        $names = array_map(static fn($item) => $item->get_name(), $collection->get_collection());
        foreach (
            ['criticalcoach_attempts', 'criticalcoach_messages', 'criticalcoach_decisions', 'criticalcoach_grades',
                'criticalcoach_grade_log', 'core_files', 'mod_criticalcoach_autoread', 'aiprovider', 'browserspeech'] as $name
        ) {
            $this->assertContains($name, $names);
        }
    }

    public function test_contexts_and_users(): void {
        foreach ([$this->ana, $this->ben, $this->tutor] as $user) {
            $contexts = provider::get_contexts_for_userid((int)$user->id)->get_contextids();
            $this->assertEquals([$this->context->id], array_values(array_unique($contexts)));
        }
        $stranger = $this->getDataGenerator()->create_user();
        $this->assertSame([], provider::get_contexts_for_userid((int)$stranger->id)->get_contextids());

        $userlist = new userlist($this->context, 'mod_criticalcoach');
        provider::get_users_in_context($userlist);
        $this->assertEqualsCanonicalizing(
            [(int)$this->ana->id, (int)$this->ben->id, (int)$this->tutor->id],
            array_map('intval', $userlist->get_userids())
        );
    }

    public function test_export_of_a_participant(): void {
        $this->export_context_data_for_user((int)$this->ana->id, $this->context, 'mod_criticalcoach');
        $writer = writer::with_context($this->context);
        $this->assertTrue($writer->has_any_data());
        $data = $writer->get_data(['Attempt 1']);
        $this->assertSame('Work of user ' . $this->ana->id, $data->work);
        $this->assertSame('finished', $data->status);
        $this->assertNotEmpty($data->messages);
        $this->assertSame('accept', $data->decisions[0]['decision']);
        $this->assertEquals(70, $data->grade['grade']);
        $this->assertNotEmpty($writer->get_files(['Attempt 1']));
        $this->assertStringNotContainsString('Work of user ' . $this->ben->id, json_encode($data));
    }

    public function test_unpublished_grade_is_not_exported(): void {
        global $DB;
        $DB->set_field('criticalcoach_grades', 'status', 'proposed', ['userid' => $this->ana->id]);
        $this->export_context_data_for_user((int)$this->ana->id, $this->context, 'mod_criticalcoach');
        $data = writer::with_context($this->context)->get_data(['Attempt 1']);
        $this->assertObjectNotHasProperty('grade', $data);
    }

    public function test_export_of_a_tutor_and_of_the_preference(): void {
        $this->export_context_data_for_user((int)$this->tutor->id, $this->context, 'mod_criticalcoach');
        $data = writer::with_context($this->context)->get_data(['History of changes']);
        $this->assertCount(2, $data->reviews);
        $this->assertSame('manual', $data->reviews[0]['action']);

        set_user_preference('mod_criticalcoach_autoread', 0, $this->ana);
        provider::export_user_preferences((int)$this->ana->id);
        $preferences = writer::with_context(\context_system::instance())->get_user_preferences('mod_criticalcoach');
        $this->assertObjectHasProperty('mod_criticalcoach_autoread', $preferences);
    }

    public function test_delete_one_participant(): void {
        global $DB;
        $contextlist = new approved_contextlist($this->ana, 'mod_criticalcoach', [$this->context->id]);
        provider::delete_data_for_user($contextlist);

        $anaattempt = $this->attempts[$this->ana->id]->id;
        $benattempt = $this->attempts[$this->ben->id]->id;
        $this->assertFalse($DB->record_exists('criticalcoach_attempts', ['userid' => $this->ana->id]));
        $this->assertFalse($DB->record_exists('criticalcoach_messages', ['attemptid' => $anaattempt]));
        $this->assertFalse($DB->record_exists('criticalcoach_decisions', ['attemptid' => $anaattempt]));
        $this->assertFalse($DB->record_exists('criticalcoach_grades', ['userid' => $this->ana->id]));
        $fs = get_file_storage();
        $this->assertTrue($fs->is_area_empty($this->context->id, 'mod_criticalcoach', 'work', $anaattempt));

        // The other participant keeps everything.
        $this->assertTrue($DB->record_exists('criticalcoach_messages', ['attemptid' => $benattempt]));
        $this->assertTrue($DB->record_exists('criticalcoach_grades', ['userid' => $this->ben->id]));
        $this->assertFalse($fs->is_area_empty($this->context->id, 'mod_criticalcoach', 'work', $benattempt));
        $this->assertSame(1, $DB->count_records('criticalcoach_grade_log'));
    }

    public function test_delete_a_tutor_keeps_the_grades_of_participants(): void {
        global $DB;
        $userlist = new approved_userlist($this->context, 'mod_criticalcoach', [(int)$this->tutor->id]);
        provider::delete_data_for_users($userlist);

        $this->assertSame(2, $DB->count_records('criticalcoach_grades', ['status' => 'approved']));
        $this->assertSame(0, $DB->count_records('criticalcoach_grades', ['reviewerid' => $this->tutor->id]));
        $this->assertSame(0, $DB->count_records('criticalcoach_grade_log'));
        $this->assertEquals(70, $DB->get_field('criticalcoach_grades', 'finalgrade', ['userid' => $this->ana->id]));
    }

    public function test_delete_everything_in_the_activity(): void {
        global $DB;
        provider::delete_data_for_all_users_in_context($this->context);
        foreach (['attempts', 'grades'] as $table) {
            $this->assertSame(0, $DB->count_records('criticalcoach_' . $table, ['criticalcoachid' => $this->instance->id]));
        }
        $this->assertSame(0, $DB->count_records('criticalcoach_messages'));
        $this->assertSame(0, $DB->count_records('criticalcoach_decisions'));
        $this->assertSame(0, $DB->count_records('criticalcoach_grade_log'));
        // The configuration of the activity is not personal data.
        $this->assertSame(2, $DB->count_records('criticalcoach_blocks', ['criticalcoachid' => $this->instance->id]));
        $this->assertTrue($DB->record_exists('criticalcoach_chunks', ['criticalcoachid' => $this->instance->id]));
    }
}
