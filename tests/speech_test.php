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
 * Tests of the reading aloud with the speech service of the site.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach;

use mod_criticalcoach\ai\provider\openai_speech;
use mod_criticalcoach\external\get_speech;
use mod_criticalcoach\local\attempts;
use mod_criticalcoach\local\conversation;
use mod_criticalcoach\local\speech;
use mod_criticalcoach_test_helper as helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\ai\provider\openai_speech::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\local\speech::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\external\get_speech::class)]
/**
 * Tests of the reading aloud with the speech service of the site.
 *
 * @covers \mod_criticalcoach\ai\provider\openai_speech
 * @covers \mod_criticalcoach\local\speech
 * @covers \mod_criticalcoach\external\get_speech
 */
final class speech_test extends \advanced_testcase {
    /** @var \stdClass Participant. */
    protected \stdClass $student;

    /** @var \stdClass Attempt. */
    protected \stdClass $attempt;

    /** @var \context_module Context of the activity. */
    protected \context_module $context;

    /** @var array Bodies sent to the speech service. */
    protected array $requests = [];

    /** @var string|null Transcript the service returns; null to repeat the text it was given. */
    protected ?string $transcript = null;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        helper::use_fake_ai();
        $course = $this->getDataGenerator()->create_course();
        $this->student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $instance = $generator->create_instance(['course' => $course->id, 'maxquestions' => 1, 'readaloud' => 1]);
        $this->context = \context_module::instance($instance->cmid);
        $this->attempt = $generator->create_attempt(['criticalcoachid' => $instance->id, 'userid' => $this->student->id]);
        helper::coach_turn((int)$this->attempt->id);

        set_config('voice_enabled', 1, 'mod_criticalcoach');
        $this->requests = [];
        $this->transcript = null;
        openai_speech::set_test_request(function (array $body): array {
            $this->requests[] = $body;
            $text = $this->transcript ?? $body['messages'][1]['content'];
            return ['choices' => [['message' => ['audio' => ['data' => base64_encode('AUDIO'), 'transcript' => $text]]]]];
        });
        $this->setUser($this->student);
    }

    protected function tearDown(): void {
        openai_speech::set_test_request(null);
        helper::reset();
        parent::tearDown();
    }

    /**
     * The first coach message of the attempt.
     *
     * @return array
     */
    protected function coach_message(): array {
        foreach (conversation::load((int)$this->attempt->id)->state()['messages'] as $message) {
            if ($message['role'] === 'coach') {
                return $message;
            }
        }
        $this->fail('The attempt has no coach message');
    }

    /**
     * Audio files kept for the attempt.
     *
     * @return \stored_file[]
     */
    protected function files(): array {
        return get_file_storage()->get_area_files(
            $this->context->id,
            'mod_criticalcoach',
            speech::FILEAREA,
            (int)$this->attempt->id,
            'id',
            false
        );
    }

    public function test_transcript_must_say_the_text(): void {
        $this->assertTrue(openai_speech::matches('¿Qué dato usas? El 12 %.', 'qué dato usas, el 12'));
        $this->assertFalse(openai_speech::matches('¿Qué dato usas?', 'Qué dato usas. Yo diría que ninguno.'));
        $this->assertFalse(openai_speech::matches('What evidence supports it?', 'What evidence supports this?'));
        $this->assertFalse(openai_speech::matches('...', ''));
    }

    public function test_audio_is_made_once_and_kept_with_the_attempt(): void {
        $message = $this->coach_message();

        $first = get_speech::execute((int)$this->attempt->id, (int)$message['id']);
        $this->assertStringContainsString('/mod_criticalcoach/speech/' . $this->attempt->id . '/', $first['url']);
        $this->assertCount(1, $this->requests);
        $this->assertSame('gpt-audio-1.5', $this->requests[0]['model']);
        $this->assertSame(['voice' => 'alloy', 'format' => 'mp3'], $this->requests[0]['audio']);
        $this->assertStringContainsString($message['content'], $this->requests[0]['messages'][1]['content']);
        $files = array_values($this->files());
        $this->assertCount(1, $files);
        $this->assertSame('AUDIO', $files[0]->get_content());

        // Listening again does not call the service.
        $second = get_speech::execute((int)$this->attempt->id, (int)$message['id']);
        $this->assertSame($first['url'], $second['url']);
        $this->assertCount(1, $this->requests);

        // The audio goes away with the attempt.
        attempts::delete([(int)$this->attempt->id], $this->context);
        $this->assertCount(0, $this->files());
    }

    public function test_audio_that_says_something_else_is_discarded(): void {
        $message = $this->coach_message();
        $this->transcript = 'Sure! Here is my own answer to that question.';

        $result = get_speech::execute((int)$this->attempt->id, (int)$message['id']);
        $this->assertSame('', $result['url']);
        $this->assertCount(0, $this->files());

        // A failed message is not paid for again.
        $this->transcript = null;
        $result = get_speech::execute((int)$this->attempt->id, (int)$message['id']);
        $this->assertSame('', $result['url']);
        $this->assertCount(1, $this->requests);
    }

    public function test_nothing_is_sent_when_it_is_off(): void {
        global $DB;
        $message = $this->coach_message();

        set_config('voice_enabled', 0, 'mod_criticalcoach');
        $this->assertSame('', get_speech::execute((int)$this->attempt->id, (int)$message['id'])['url']);

        set_config('voice_enabled', 1, 'mod_criticalcoach');
        $DB->set_field('criticalcoach', 'readaloud', 0, ['id' => $this->attempt->criticalcoachid]);
        $this->assertSame('', get_speech::execute((int)$this->attempt->id, (int)$message['id'])['url']);

        // A message that is not of the coach, or not of this attempt, is never read.
        $DB->set_field('criticalcoach', 'readaloud', 1, ['id' => $this->attempt->criticalcoachid]);
        $this->assertSame('', get_speech::execute((int)$this->attempt->id, 0)['url']);
        $this->assertCount(0, $this->requests);
    }

    public function test_only_the_participant_gets_the_audio(): void {
        $message = $this->coach_message();
        $course = get_course($this->context->get_course_context()->instanceid);
        $other = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $this->setUser($other);

        $this->expectException(\moodle_exception::class);
        get_speech::execute((int)$this->attempt->id, (int)$message['id']);
    }
}
