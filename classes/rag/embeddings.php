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
 * Embeddings through the OpenAI or the Gemini API.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from block_openaiagent)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

use mod_criticalcoach\ai\provider\base;
use mod_criticalcoach\ai\provider\gemini;
use mod_criticalcoach\ai\provider\openai_compatible;

/**
 * Embeds texts with the provider chosen in the site settings.
 *
 * Anthropic has no embeddings API, so the embeddings provider is chosen apart
 * from the chat provider. When there is none, retrieval is lexical.
 */
class embeddings implements embedder {
    /** @var int Texts per request. */
    protected const BATCH = 64;

    /** @var int Characters per text. */
    protected const MAX_CHARS = 8000;

    /** @var embedder|null Embedder injected by the tests. */
    protected static ?embedder $testembedder = null;

    /** @var string openai or gemini. */
    protected string $provider;

    /**
     * Constructor.
     *
     * @param string $provider openai or gemini.
     */
    protected function __construct(string $provider) {
        $this->provider = $provider;
    }

    /**
     * The embedder to use, or null when the site has none.
     *
     * @return embedder|null
     */
    public static function instance(): ?embedder {
        global $CFG;
        if (self::$testembedder !== null) {
            return self::$testembedder;
        }
        if (defined('BEHAT_SITE_RUNNING') && BEHAT_SITE_RUNNING) {
            return null;
        }
        require_once($CFG->libdir . '/filelib.php');
        $provider = self::provider();
        return $provider === '' ? null : new self($provider);
    }

    /**
     * Replaces the embedder in unit tests.
     *
     * @param embedder|null $embedder Embedder to use, or null to go back to the configured one.
     * @throws \coding_exception Outside unit tests.
     */
    public static function set_test_embedder(?embedder $embedder): void {
        if (!defined('PHPUNIT_TEST') || !PHPUNIT_TEST) {
            throw new \coding_exception('Only unit tests may replace the embedder');
        }
        self::$testembedder = $embedder;
    }

    /**
     * Provider that will embed, from the settings.
     *
     * In automatic mode the chat provider is preferred when it has embeddings,
     * then any provider with a key.
     *
     * @return string openai, gemini or an empty string when there is none.
     */
    public static function provider(): string {
        $configured = (string)get_config('mod_criticalcoach', 'embeddings_provider');
        if ($configured === 'none') {
            return '';
        }
        if ($configured === 'openai' || $configured === 'gemini') {
            return self::has_key($configured) ? $configured : '';
        }
        foreach ([(string)get_config('mod_criticalcoach', 'provider'), 'openai', 'gemini'] as $candidate) {
            if (($candidate === 'openai' || $candidate === 'gemini') && self::has_key($candidate)) {
                return $candidate;
            }
        }
        return '';
    }

    /**
     * Tells whether a provider has a key.
     *
     * @param string $provider openai or gemini.
     * @return bool
     */
    protected static function has_key(string $provider): bool {
        return base::decrypt((string)get_config('mod_criticalcoach', $provider . '_apikey')) !== '';
    }

    #[\Override]
    public function model(): string {
        $model = trim((string)get_config('mod_criticalcoach', 'embeddings_model'));
        if ($model !== '') {
            return $model;
        }
        return $this->provider === 'gemini' ? 'gemini-embedding-001' : 'text-embedding-3-small';
    }

    #[\Override]
    public function embed(array $texts): ?array {
        if (empty($texts)) {
            return [];
        }
        $texts = array_map(static function ($text): string {
            $text = \core_text::substr(trim((string)$text), 0, self::MAX_CHARS);
            // One invalid byte makes json_encode() fail for the whole batch.
            if ($text !== '' && !mb_check_encoding($text, 'UTF-8')) {
                $text = (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
            }
            // The APIs reject empty inputs: a space keeps the batch aligned.
            return trim($text) === '' ? ' ' : $text;
        }, array_values($texts));

        $vectors = [];
        foreach (array_chunk($texts, self::BATCH) as $batch) {
            $result = $this->provider === 'gemini' ? $this->embed_gemini($batch) : $this->embed_openai($batch);
            if ($result === null || count($result) !== count($batch)) {
                return null;
            }
            $vectors = array_merge($vectors, $result);
        }
        return $vectors;
    }

    /**
     * Embeds a batch with the OpenAI embeddings endpoint.
     *
     * @param string[] $batch Texts.
     * @return array|null Vectors, or null on failure.
     */
    protected function embed_openai(array $batch): ?array {
        $key = base::decrypt((string)get_config('mod_criticalcoach', 'openai_apikey'));
        $decoded = $this->post(
            openai_compatible::base_url() . '/embeddings',
            ['model' => $this->model(), 'input' => $batch],
            ['Authorization: Bearer ' . $key]
        );
        if ($decoded === null || !is_array($decoded['data'] ?? null)) {
            return null;
        }
        $vectors = [];
        foreach ($decoded['data'] as $item) {
            if (!is_array($item['embedding'] ?? null)) {
                return null;
            }
            $vectors[(int)($item['index'] ?? count($vectors))] = array_map('floatval', $item['embedding']);
        }
        ksort($vectors);
        return array_values($vectors);
    }

    /**
     * Embeds a batch with the Gemini batchEmbedContents endpoint.
     *
     * @param string[] $batch Texts.
     * @return array|null Vectors, or null on failure.
     */
    protected function embed_gemini(array $batch): ?array {
        $model = $this->model();
        $requests = [];
        foreach ($batch as $text) {
            $requests[] = ['model' => 'models/' . $model, 'content' => ['parts' => [['text' => $text]]]];
        }
        $key = base::decrypt((string)get_config('mod_criticalcoach', 'gemini_apikey'));
        $decoded = $this->post(
            gemini::BASE_URL . '/models/' . rawurlencode($model) . ':batchEmbedContents',
            ['requests' => $requests],
            ['x-goog-api-key: ' . $key]
        );
        if ($decoded === null || !is_array($decoded['embeddings'] ?? null)) {
            return null;
        }
        $vectors = [];
        foreach ($decoded['embeddings'] as $item) {
            if (!is_array($item['values'] ?? null)) {
                return null;
            }
            $vectors[] = array_map('floatval', $item['values']);
        }
        return $vectors;
    }

    /**
     * POSTs JSON and decodes the answer.
     *
     * @param string $url Endpoint.
     * @param array $payload Body.
     * @param string[] $headers Extra headers.
     * @return array|null Decoded answer, or null on any failure.
     */
    protected function post(string $url, array $payload, array $headers): ?array {
        $body = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($body === false) {
            return null;
        }
        $curl = new \curl();
        $curl->setHeader(array_merge(['Content-Type: application/json'], $headers));
        $raw = $curl->post($url, $body, ['CURLOPT_TIMEOUT' => 60, 'CURLOPT_CONNECTTIMEOUT' => 15]);
        $info = $curl->get_info();
        $status = (int)($info['http_code'] ?? 0);
        if ($curl->get_errno() || $status < 200 || $status >= 300) {
            return null;
        }
        $decoded = json_decode((string)$raw, true);
        return is_array($decoded) ? $decoded : null;
    }
}
