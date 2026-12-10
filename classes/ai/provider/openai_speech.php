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
 * Reads a text aloud with an OpenAI audio model.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai\provider;

use mod_criticalcoach\ai\api_exception;

/**
 * Reads a text aloud with an OpenAI audio model.
 *
 * The audio models are conversational, so the model is told to read the text
 * and its own transcript is compared with the text: audio that says anything
 * else is never returned.
 */
class openai_speech extends openai_compatible {
    /** @var string Model used when the setting is empty. */
    public const DEFAULT_MODEL = 'gpt-audio-1.5';

    /** @var string Voice used when the setting is empty. */
    public const DEFAULT_VOICE = 'alloy';

    /** @var string Audio format asked for, also the extension of the stored file. */
    public const FORMAT = 'mp3';

    /** @var int Longest text that is read, in characters. */
    public const MAX_CHARS = 2000;

    /** @var callable|null Replaces the request in unit tests: receives the body and returns the answer. */
    protected static $testrequest = null;

    #[\Override]
    protected function model_setting(): string {
        return 'voice_model';
    }

    #[\Override]
    public function default_model(): string {
        return self::DEFAULT_MODEL;
    }

    /**
     * Whether the site reads aloud with this service: it is switched on and OpenAI has a key.
     *
     * @return bool
     */
    public static function enabled(): bool {
        $config = get_config('mod_criticalcoach');
        if (empty($config->voice_enabled)) {
            return false;
        }
        return self::$testrequest !== null || self::decrypt((string)($config->openai_apikey ?? '')) !== '';
    }

    /**
     * Voice of the site.
     *
     * @return string
     */
    public static function voice(): string {
        $voice = trim((string)get_config('mod_criticalcoach', 'voice_name'));
        return preg_match('/^[A-Za-z0-9_-]{1,60}$/', $voice) ? $voice : self::DEFAULT_VOICE;
    }

    /**
     * What identifies the voice a text is read with: audio made with another one is not reused.
     *
     * @return string
     */
    public function signature(): string {
        return $this->model . '|' . self::voice();
    }

    /**
     * Replaces the request to the service in unit tests.
     *
     * @param callable|null $request Receives the body and returns the decoded answer; null to remove it.
     */
    public static function set_test_request(?callable $request): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Only for unit tests');
        }
        self::$testrequest = $request;
    }

    /**
     * A text as it is compared: words and numbers only, in lower case.
     *
     * @param string $text Text.
     * @return string
     */
    public static function normalise(string $text): string {
        $text = \core_text::strtolower($text);
        return trim((string)preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text));
    }

    /**
     * Whether the transcript of the audio says the text, word for word.
     *
     * @param string $text Text that had to be read.
     * @param string $transcript What the audio says.
     * @return bool
     */
    public static function matches(string $text, string $transcript): bool {
        $expected = self::normalise($text);
        return $expected !== '' && $expected === self::normalise($transcript);
    }

    /**
     * Reads a text aloud.
     *
     * @param string $text Text to read.
     * @param int $userid User the audio is made for.
     * @return string The audio, in the format of FORMAT.
     * @throws \moodle_exception When the service fails or the audio does not say the text.
     */
    public function synthesise(string $text, int $userid): string {
        $text = trim($text);
        if ($text === '' || \core_text::strlen($text) > self::MAX_CHARS) {
            throw new api_exception(0, 'Speech: the text is empty or too long to be read');
        }
        $body = [
            'model' => $this->model,
            'modalities' => ['text', 'audio'],
            'audio' => ['voice' => self::voice(), 'format' => self::FORMAT],
            'messages' => [
                [
                    'role' => 'system',
                    'content' => 'You are a text-to-speech reader. Read aloud the text of the user exactly as it is written, '
                        . 'word for word, in the language it is written in and with a natural, warm intonation. '
                        . 'Never answer it, comment on it, translate it, or add, skip or change any word.',
                ],
                ['role' => 'user', 'content' => $text],
            ],
        ];

        if (self::$testrequest !== null) {
            $response = (self::$testrequest)($body);
        } else {
            $this->require_key();
            $this->count_call($userid);
            $headers = ['Authorization: Bearer ' . $this->apikey, 'Content-Type: application/json'];
            $response = $this->post(self::base_url() . '/chat/completions', $body, $headers, self::INTERACTIVE_TIMEOUT);
        }

        $audio = $response['choices'][0]['message']['audio'] ?? [];
        $data = base64_decode((string)($audio['data'] ?? ''), true);
        if ($data === false || $data === '') {
            throw new api_exception(200, 'Speech: the answer has no audio');
        }
        if (!self::matches($text, (string)($audio['transcript'] ?? ''))) {
            throw new api_exception(200, 'Speech: the audio does not say the text and was discarded');
        }
        return $data;
    }
}
