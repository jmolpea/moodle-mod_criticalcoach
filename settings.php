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
 * Site settings of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

defined('MOODLE_INTERNAL') || die();

if ($ADMIN->fulltree) {
    $component = 'mod_criticalcoach';
    $text = static function (string $name, $default, string $type = PARAM_INT) use ($component) {
        return new admin_setting_configtext(
            'mod_criticalcoach/' . $name,
            get_string('settings_' . $name, $component),
            get_string('settings_' . $name . '_desc', $component),
            $default,
            $type
        );
    };

    $settings->add(new admin_setting_heading(
        'mod_criticalcoach/aiheading',
        get_string('settings_ai', $component),
        get_string('settings_ai_desc', $component)
    ));
    $settings->add(new admin_setting_configselect(
        'mod_criticalcoach/provider',
        get_string('settings_provider', $component),
        get_string('settings_provider_desc', $component),
        'openai',
        ['openai' => 'OpenAI', 'anthropic' => 'Anthropic', 'gemini' => 'Google Gemini']
    ));
    $providers = [
        'openai' => ['OpenAI', 'gpt-6-sol'],
        'anthropic' => ['Anthropic', 'claude-sonnet-5-5'],
        'gemini' => ['Google Gemini', 'gemini-3.8-flash'],
    ];
    foreach ($providers as $key => [$label, $model]) {
        $settings->add(new admin_setting_encryptedpassword(
            'mod_criticalcoach/' . $key . '_apikey',
            get_string('settings_apikey', $component, $label),
            get_string('settings_apikey_desc', $component, $label)
        ));
        $settings->add(new admin_setting_configtext(
            'mod_criticalcoach/' . $key . '_model',
            get_string('settings_model', $component, $label),
            get_string('settings_model_desc', $component, $model),
            $model,
            PARAM_RAW_TRIMMED
        ));
        $settings->add(new admin_setting_configtextarea(
            'mod_criticalcoach/' . $key . '_models',
            get_string('settings_models', $component, $label),
            get_string('settings_models_desc', $component),
            '',
            PARAM_TEXT,
            60,
            4
        ));
    }
    $settings->add($text('openai_baseurl', 'https://api.openai.com/v1', PARAM_URL));

    $settings->add(new admin_setting_heading(
        'mod_criticalcoach/ragheading',
        get_string('settings_rag', $component),
        get_string('settings_rag_desc', $component)
    ));
    $settings->add(new admin_setting_configselect(
        'mod_criticalcoach/embeddings_provider',
        get_string('settings_embeddings_provider', $component),
        get_string('settings_embeddings_provider_desc', $component),
        'auto',
        [
            'auto' => get_string('settings_embeddings_auto', $component),
            'openai' => 'OpenAI',
            'gemini' => 'Google Gemini',
            'none' => get_string('settings_embeddings_none', $component),
        ]
    ));
    $settings->add($text('embeddings_model', '', PARAM_RAW_TRIMMED));
    $settings->add($text('retrievek', 6));
    $settings->add($text('chunksize', 1500));
    $settings->add($text('chunkoverlap', 200));
    $settings->add(new admin_setting_configcheckbox(
        'mod_criticalcoach/fullcontext',
        get_string('settings_fullcontext', $component),
        get_string('settings_fullcontext_desc', $component),
        0
    ));
    $settings->add($text('fullcontextchars', 60000));

    $settings->add(new admin_setting_heading(
        'mod_criticalcoach/voiceheading',
        get_string('settings_voice', $component),
        get_string('settings_voice_desc', $component)
    ));
    $settings->add(new admin_setting_configcheckbox(
        'mod_criticalcoach/voice_enabled',
        get_string('settings_voice_enabled', $component),
        get_string('settings_voice_enabled_desc', $component),
        0
    ));
    $settings->add($text('voice_model', 'gpt-audio-1.5', PARAM_RAW_TRIMMED));
    $settings->add($text('voice_name', 'alloy', PARAM_ALPHANUMEXT));

    $settings->add(new admin_setting_heading(
        'mod_criticalcoach/limitsheading',
        get_string('settings_limits', $component),
        get_string('settings_limits_desc', $component)
    ));
    $settings->add($text('maxworkchars', 40000));
    $settings->add($text('maxtokens', 4096));
    $settings->add($text('timeout', 120));
    $settings->add($text('ratelimituser', 30));
    $settings->add($text('ratelimitsite', 2000));
}
