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
 * Chat provider for the Anthropic Messages API.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from mod_airoleplay)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai\provider;

use mod_criticalcoach\ai\api_exception;
use mod_criticalcoach\ai\result;

/**
 * Anthropic (Claude) chat.
 */
class anthropic extends base {
    /** @var string Key of the provider in the settings. */
    public const KEY = 'anthropic';

    /** @var string Model used when the setting is empty. */
    public const DEFAULT_MODEL = 'claude-sonnet-5-5';

    /** @var string Endpoint. */
    protected const URL = 'https://api.anthropic.com/v1/messages';

    /** @var string API version header. */
    protected const API_VERSION = '2023-06-01';

    #[\Override]
    public function name(): string {
        return 'Anthropic';
    }

    #[\Override]
    protected function key_setting(): string {
        return 'anthropic_apikey';
    }

    #[\Override]
    protected function model_setting(): string {
        return 'anthropic_model';
    }

    #[\Override]
    public function default_model(): string {
        return self::DEFAULT_MODEL;
    }

    #[\Override]
    public function chat(array $messages, array $options = [], int $userid = 0): result {
        $this->require_key();
        $this->count_call($userid);

        $split = $this->split_turns($messages);
        $system = $split['system'];
        if (!empty($options['json'])) {
            $system .= "\n\nAnswer with a single JSON object and nothing else.";
        }
        $body = [
            'model' => $this->model($options),
            'max_tokens' => $this->cap($options),
            'messages' => $split['turns'],
        ];
        if (trim($system) !== '') {
            $body['system'] = trim($system);
        }

        $response = $this->post(self::URL, $body, [
            'x-api-key: ' . $this->apikey,
            'anthropic-version: ' . self::API_VERSION,
            'Content-Type: application/json',
        ], $this->budget($options));

        $text = '';
        foreach (($response['content'] ?? []) as $part) {
            if (($part['type'] ?? '') === 'text') {
                $text .= (string)($part['text'] ?? '');
            }
        }
        $text = trim($text);
        if ($text === '') {
            $reason = (string)($response['stop_reason'] ?? 'empty');
            throw new api_exception(200, $this->name() . ' returned no text (reason: ' . $reason . ')');
        }
        return new result(
            $text,
            (int)($response['usage']['input_tokens'] ?? 0),
            (int)($response['usage']['output_tokens'] ?? 0)
        );
    }
}
