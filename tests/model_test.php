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
 * Tests of the model an activity uses.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach;

use mod_criticalcoach\ai\factory;
use mod_criticalcoach\ai\provider\anthropic;
use mod_criticalcoach\ai\provider\openai_compatible;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');

#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\ai\factory::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\ai\provider\base::class)]
/**
 * Tests of the model an activity uses.
 *
 * @package    mod_criticalcoach
 * @category   test
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @covers \mod_criticalcoach\ai\factory
 * @covers \mod_criticalcoach\ai\provider\base
 */
final class model_test extends \advanced_testcase {
    /**
     * Sets a clean site with Anthropic as the provider.
     */
    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        set_config('provider', 'anthropic', 'mod_criticalcoach');
        set_config('anthropic_model', 'model-default', 'mod_criticalcoach');
        set_config('anthropic_models', "model-fast\nmodel-deep, model-fast\n<script>\n", 'mod_criticalcoach');
        set_config('openai_models', 'other-model', 'mod_criticalcoach');
    }

    /**
     * Stops using the fake AI.
     */
    protected function tearDown(): void {
        \mod_criticalcoach_test_helper::reset();
        parent::tearDown();
    }

    /**
     * The list of the administrator is cleaned and belongs to one provider.
     */
    public function test_allowed_models_of_the_provider_in_use(): void {
        $this->assertSame(['model-fast', 'model-deep'], factory::allowed_models());
        $this->assertSame(['other-model'], factory::allowed_models('openai'));
        $this->assertSame([], factory::allowed_models('gemini'));
    }

    /**
     * An activity uses its model only while the site offers it.
     */
    public function test_model_of_an_activity(): void {
        $this->assertSame('model-default', factory::model_for(''));
        $this->assertSame('model-deep', factory::model_for('model-deep'));
        $this->assertSame('model-default', factory::model_for('other-model'));
        $this->assertSame('model-default', factory::model_for('made-up'));

        set_config('anthropic_model', '', 'mod_criticalcoach');
        $this->assertSame(anthropic::DEFAULT_MODEL, factory::model_for(''));

        // The provider changes: the choice of the activity no longer applies.
        set_config('provider', 'openai', 'mod_criticalcoach');
        $this->assertSame(openai_compatible::DEFAULT_MODEL, factory::model_for('model-deep'));
        $this->assertSame('other-model', factory::model_for('other-model'));
    }

    /**
     * The provider never sends a model the site does not offer.
     */
    public function test_provider_ignores_models_not_offered(): void {
        $provider = new class extends anthropic {
            /**
             * Exposes the model of a call.
             *
             * @param string $chosen Model asked for.
             * @return string
             */
            public function pick(string $chosen): string {
                return $this->model(['model' => $chosen]);
            }
        };
        $this->assertSame('model-deep', $provider->pick('model-deep'));
        $this->assertSame('model-default', $provider->pick('other-model'));
        $this->assertSame('model-default', $provider->pick(''));
    }

    /**
     * The key and the work are never sent to an address without TLS.
     */
    public function test_openai_address_must_be_https(): void {
        set_config('openai_baseurl', 'https://gateway.example.org/v1/', 'mod_criticalcoach');
        $this->assertSame('https://gateway.example.org/v1', openai_compatible::base_url());
        set_config('openai_baseurl', '', 'mod_criticalcoach');
        $this->assertSame(openai_compatible::DEFAULT_BASE_URL, openai_compatible::base_url());

        set_config('openai_baseurl', 'http://gateway.example.org/v1', 'mod_criticalcoach');
        $this->expectException(\moodle_exception::class);
        $this->expectExceptionMessage('https://');
        openai_compatible::base_url();
    }

    /**
     * The form keeps only offered models, and the coach and the grading ask for the model of the activity.
     */
    public function test_activity_model_reaches_every_call(): void {
        global $DB;
        \mod_criticalcoach_test_helper::use_fake_ai();
        $course = $this->getDataGenerator()->create_course();
        $student = $this->getDataGenerator()->create_and_enrol($course, 'student');
        $generator = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach');

        $instance = $generator->create_instance(['course' => $course->id, 'model' => 'made-up']);
        $this->assertSame('', (string)$DB->get_field('criticalcoach', 'model', ['id' => $instance->id]));

        $instance = $generator->create_instance([
            'course' => $course->id,
            'model' => 'model-deep',
            'maxquestions' => 1,
            'grade' => 100,
            'grademode' => 'ai',
        ]);
        $this->assertSame('model-deep', $DB->get_field('criticalcoach', 'model', ['id' => $instance->id]));

        $attempt = $generator->create_attempt(['criticalcoachid' => $instance->id, 'userid' => $student->id]);
        $this->setUser($student);
        \mod_criticalcoach_test_helper::play_all($attempt->id);
        $this->setAdminUser();
        $this->runAdhocTasks();

        $calls = \mod_criticalcoach_fake_chat_provider::$calls;
        $this->assertGreaterThanOrEqual(3, count($calls));
        foreach ($calls as $call) {
            $this->assertSame('model-deep', $call['options']['model']);
        }
        $this->assertContains('grade', \mod_criticalcoach_fake_chat_provider::tasks());
    }
}
