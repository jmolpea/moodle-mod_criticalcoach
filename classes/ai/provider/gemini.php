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
 * Chat provider for the Google Gemini API.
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
 * Google Gemini chat.
 */
class gemini extends base {
    /** @var string Key of the provider in the settings. */
    public const KEY = 'gemini';

    /** @var string Model used when the setting is empty. */
    public const DEFAULT_MODEL = 'gemini-3.8-flash';

    /** @var string Base URL. */
    public const BASE_URL = 'https://generativelanguage.googleapis.com/v1beta';

    #[\Override]
    public function name(): string {
        return 'Gemini';
    }

    #[\Override]
    protected function key_setting(): string {
        return 'gemini_apikey';
    }

    #[\Override]
    protected function model_setting(): string {
        return 'gemini_model';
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
        $contents = [];
        foreach ($split['turns'] as $turn) {
            $contents[] = [
                'role' => $turn['role'] === 'assistant' ? 'model' : 'user',
                'parts' => [['text' => $turn['content']]],
            ];
        }
        $body = [
            'contents' => $contents,
            'generationConfig' => ['maxOutputTokens' => $this->cap($options)],
        ];
        if ($split['system'] !== '') {
            $body['systemInstruction'] = ['parts' => [['text' => $split['system']]]];
        }
        if (!empty($options['json'])) {
            $body['generationConfig']['responseMimeType'] = 'application/json';
        }

        $url = self::BASE_URL . '/models/' . rawurlencode($this->model($options)) . ':generateContent';
        $response = $this->post($url, $body, [
            'x-goog-api-key: ' . $this->apikey,
            'Content-Type: application/json',
        ], $this->budget($options));

        $candidate = $response['candidates'][0] ?? [];
        $text = '';
        foreach (($candidate['content']['parts'] ?? []) as $part) {
            if (empty($part['thought'])) {
                $text .= (string)($part['text'] ?? '');
            }
        }
        $text = trim($text);
        if ($text === '') {
            $reason = (string)($candidate['finishReason'] ?? 'empty');
            throw new api_exception(200, $this->name() . ' returned no text (reason: ' . $reason . ')');
        }
        return new result(
            $text,
            (int)($response['usageMetadata']['promptTokenCount'] ?? 0),
            (int)($response['usageMetadata']['candidatesTokenCount'] ?? 0)
        );
    }
}
