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
 * Chooses the chat provider configured for the site.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2026 RSMAX Consulting (portions adapted from mod_ailivesession)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai;

/**
 * Entry point to the AI: every call of the plugin asks this class for the provider.
 */
class factory {
    /** @var string[] Provider classes by setting value. */
    public const PROVIDERS = [
        'openai' => provider\openai_compatible::class,
        'anthropic' => provider\anthropic::class,
        'gemini' => provider\gemini::class,
    ];

    /** @var chat_provider|null Provider injected by the tests. */
    protected static ?chat_provider $testprovider = null;

    /**
     * Name of the configured provider.
     *
     * @return string One of the keys of PROVIDERS.
     */
    public static function provider_name(): string {
        $name = (string)get_config('mod_criticalcoach', 'provider');
        return isset(self::PROVIDERS[$name]) ? $name : 'openai';
    }

    /**
     * Models teachers may choose in an activity for a provider.
     *
     * The administrator lists them in the site settings, one per line. A
     * teacher never types a model: an activity can only use one of these or
     * the default model of the site.
     *
     * @param string|null $provider Provider key, or null for the configured one.
     * @return string[] Model ids.
     */
    public static function allowed_models(?string $provider = null): array {
        $provider = $provider ?? self::provider_name();
        $raw = (string)get_config('mod_criticalcoach', $provider . '_models');
        $models = [];
        foreach (preg_split('/[\r\n,]+/', $raw) as $line) {
            $model = trim($line);
            if ($model !== '' && preg_match('/^[A-Za-z0-9._:\/@-]{1,100}$/', $model)) {
                $models[$model] = $model;
            }
        }
        return array_values($models);
    }

    /**
     * Default model of the site for the configured provider.
     *
     * @return string
     */
    public static function default_model(): string {
        $provider = self::provider_name();
        $model = trim((string)get_config('mod_criticalcoach', $provider . '_model'));
        if ($model !== '') {
            return $model;
        }
        $class = self::PROVIDERS[$provider];
        return $class::DEFAULT_MODEL;
    }

    /**
     * The model an activity really uses.
     *
     * The choice of the activity counts only while the administrator still
     * offers it for the provider in use. Otherwise (the provider changed, the
     * model was withdrawn) the activity goes back to the default of the site.
     *
     * @param string $chosen Model stored in the activity, empty for the default.
     * @return string Model id.
     */
    public static function model_for(string $chosen): string {
        $chosen = trim($chosen);
        if ($chosen !== '' && in_array($chosen, self::allowed_models(), true)) {
            return $chosen;
        }
        return self::default_model();
    }

    /**
     * The chat provider to use.
     *
     * Unit tests inject their own with set_test_provider(). A Behat site always
     * gets the scripted provider of the test fixtures, so no scenario can reach
     * a real service or spend money.
     *
     * @return chat_provider
     */
    public static function chat(): chat_provider {
        global $CFG;
        if (self::$testprovider !== null) {
            return self::$testprovider;
        }
        if (defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING) {
            require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/fake_chat_provider.php');
            return new \mod_criticalcoach_fake_chat_provider();
        }
        $class = self::PROVIDERS[self::provider_name()];
        return new $class();
    }

    /**
     * Tells whether the site has what it needs to talk to the AI.
     *
     * @return bool
     */
    public static function is_configured(): bool {
        if (self::$testprovider !== null || (defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING)) {
            return true;
        }
        $setting = self::provider_name() . '_apikey';
        return provider\base::decrypt((string)get_config('mod_criticalcoach', $setting)) !== '';
    }

    /**
     * Replaces the provider in unit tests.
     *
     * @param chat_provider|null $provider Provider to use, or null to go back to the configured one.
     * @throws \coding_exception Outside unit tests.
     */
    public static function set_test_provider(?chat_provider $provider): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Only unit tests may replace the AI provider');
        }
        self::$testprovider = $provider;
    }
}
