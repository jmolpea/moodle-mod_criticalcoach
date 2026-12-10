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
 * Chat provider for OpenAI and services that speak its API.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from mod_airoleplay)
 * @copyright  2026 RSMAX Consulting (portions adapted from mod_ailivesession)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai\provider;

use mod_criticalcoach\ai\api_exception;
use mod_criticalcoach\ai\result;

/**
 * OpenAI chat completions. The base URL is a setting, so Azure OpenAI gateways
 * and other compatible services work with the same code.
 */
class openai_compatible extends base {
    /** @var string Key of the provider in the settings. */
    public const KEY = 'openai';

    /** @var string Model used when the setting is empty. */
    public const DEFAULT_MODEL = 'gpt-6-sol';

    /** @var string Default base URL. */
    public const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    #[\Override]
    public function name(): string {
        return 'OpenAI';
    }

    #[\Override]
    protected function key_setting(): string {
        return 'openai_apikey';
    }

    #[\Override]
    protected function model_setting(): string {
        return 'openai_model';
    }

    #[\Override]
    public function default_model(): string {
        return self::DEFAULT_MODEL;
    }

    /**
     * Base URL of the API, without the trailing slash.
     *
     * @return string
     */
    public static function base_url(): string {
        $url = trim((string)get_config('mod_criticalcoach', 'openai_baseurl'));
        $url = rtrim($url !== '' ? $url : self::DEFAULT_BASE_URL, '/');
        // The key and the work of the participants never travel without TLS.
        if (stripos($url, 'https://') !== 0) {
            throw new \moodle_exception('error_insecureurl', 'mod_criticalcoach');
        }
        return $url;
    }

    #[\Override]
    public function chat(array $messages, array $options = [], int $userid = 0): result {
        $this->require_key();
        $this->count_call($userid);

        $body = [
            'model' => $this->model($options),
            'messages' => array_values($messages),
            'max_completion_tokens' => $this->cap($options),
        ];
        if (!empty($options['json'])) {
            $body['response_format'] = ['type' => 'json_object'];
        }
        $headers = ['Authorization: Bearer ' . $this->apikey, 'Content-Type: application/json'];
        $url = self::base_url() . '/chat/completions';

        try {
            $response = $this->post($url, $body, $headers, $this->budget($options));
        } catch (api_exception $e) {
            if ($e->httpstatus !== 400) {
                throw $e;
            }
            // Older and compatible services only know the previous name of the cap.
            $body['max_tokens'] = $body['max_completion_tokens'];
            unset($body['max_completion_tokens']);
            $response = $this->post($url, $body, $headers, $this->budget($options));
        }

        $choice = $response['choices'][0] ?? [];
        $text = trim((string)($choice['message']['content'] ?? ''));
        if ($text === '') {
            $reason = (string)($choice['finish_reason'] ?? 'empty');
            throw new api_exception(200, $this->name() . ' returned no text (reason: ' . $reason . ')');
        }
        return new result(
            $text,
            (int)($response['usage']['prompt_tokens'] ?? 0),
            (int)($response['usage']['completion_tokens'] ?? 0)
        );
    }
}
