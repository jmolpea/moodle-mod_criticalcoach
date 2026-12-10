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
 * Tests of what the pages show: avatar, messages and files.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach;

use mod_criticalcoach\local\view;
use mod_criticalcoach_test_helper as helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\local\view::class)]
/**
 * Tests of what the pages show.
 *
 * @covers \mod_criticalcoach\local\view
 */
final class view_test extends \advanced_testcase {
    /** @var \stdClass Activity. */
    protected \stdClass $instance;

    /** @var \context_module Context of the activity. */
    protected \context_module $context;

    /** @var \stdClass Attempt of a participant. */
    protected \stdClass $attempt;

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        helper::use_fake_ai();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');
        $this->instance = $generator->create_instance(['course' => $course->id, 'maxquestions' => 1]);
        $this->context = \context_module::instance($this->instance->cmid);
        $this->attempt = $generator->create_attempt(['criticalcoachid' => $this->instance->id, 'userid' => $student->id]);
        helper::play_all($this->attempt->id);
    }

    protected function tearDown(): void {
        helper::reset();
        parent::tearDown();
    }

    /**
     * Uploads an avatar image.
     *
     * @param string $area avataridle or avatartalking.
     * @param string $filename File name.
     */
    protected function add_avatar(string $area, string $filename): void {
        get_file_storage()->create_file_from_string([
            'contextid' => $this->context->id, 'component' => 'mod_criticalcoach', 'filearea' => $area,
            'itemid' => 0, 'filepath' => '/', 'filename' => $filename,
        ], 'image');
    }

    public function test_chat_without_avatar(): void {
        global $OUTPUT;
        $avatar = view::avatar($this->instance, $this->context);
        $this->assertFalse($avatar['hasavatar']);
        $this->assertSame('', $avatar['idleurl']);
        $this->assertSame('Coach', $avatar['avataralt']);

        $state = local\conversation::load($this->attempt->id)->state();
        $messages = view::messages($state, $avatar, true);
        $this->assertCount(count($state['messages']), $messages);
        foreach ($messages as $message) {
            $this->assertFalse($message['hasavatar']);
            $this->assertSame($message['role'] === 'coach', $message['canspeak']);
        }
        $this->assertTrue(end($messages)['issummary']);

        $html = $OUTPUT->render_from_template('mod_criticalcoach/chat', $avatar + [
            'attemptid' => $this->attempt->id, 'messages' => $messages, 'finished' => true, 'progress' => '',
        ]);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('has-avatar', $html);
        $this->assertStringContainsString('role="log"', $html);
        $this->assertStringContainsString('aria-live="polite"', $html);
    }

    public function test_chat_with_avatar(): void {
        global $OUTPUT;
        $this->instance->avataralt = 'The reviewer';

        // A single image serves both states.
        $this->add_avatar('avataridle', 'idle.png');
        $avatar = view::avatar($this->instance, $this->context);
        $this->assertTrue($avatar['hasavatar']);
        $this->assertStringContainsString('/avataridle/0/idle.png', $avatar['idleurl']);
        $this->assertSame($avatar['idleurl'], $avatar['talkingurl']);
        $this->assertSame('The reviewer', $avatar['avataralt']);

        $this->add_avatar('avatartalking', 'talking.gif');
        $avatar = view::avatar($this->instance, $this->context);
        $this->assertStringContainsString('/avatartalking/0/talking.gif', $avatar['talkingurl']);
        $this->assertNotSame($avatar['idleurl'], $avatar['talkingurl']);

        $state = local\conversation::load($this->attempt->id)->state();
        $messages = view::messages($state, $avatar, false);
        foreach ($messages as $message) {
            $this->assertSame($message['role'] === 'coach', $message['hasavatar']);
            $this->assertFalse($message['canspeak']);
        }
        $html = $OUTPUT->render_from_template('mod_criticalcoach/chat', $avatar + [
            'attemptid' => $this->attempt->id, 'messages' => $messages, 'finished' => true, 'progress' => '',
        ]);
        $this->assertStringContainsString('has-avatar', $html);
        $this->assertStringContainsString('alt="The reviewer"', $html);
        $this->assertStringContainsString('idle.png', $html);
        // The page starts with the image at rest; the script swaps it while the coach writes or speaks.
        $this->assertStringNotContainsString('talking.gif', $html);
    }

    public function test_speech_language_tags(): void {
        $this->assertSame('en', view::speech_lang('en'));
        $this->assertSame('pt-BR', view::speech_lang('pt_br'));
        $this->assertSame('es-MX', view::speech_lang('es_mx'));
    }
}
