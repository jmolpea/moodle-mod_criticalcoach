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
 * Shared HTTP layer of the AI providers.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from mod_airoleplay)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\ai\provider;

use mod_criticalcoach\ai\api_exception;
use mod_criticalcoach\ai\chat_provider;

/**
 * Everything the providers have in common: the key, the limits and a POST that
 * retries transient failures inside a time budget.
 */
abstract class base implements chat_provider {
    /** @var string Key of the provider in the settings; every provider sets its own. */
    public const KEY = '';

    /** @var int Attempts per request. */
    protected const MAX_ATTEMPTS = 3;

    /** @var int Seconds to establish the connection. */
    protected const CONNECT_TIMEOUT = 10;

    /** @var int Seconds a chat turn may take, retries included: the participant is waiting. */
    public const INTERACTIVE_TIMEOUT = 60;

    /** @var string API key. */
    protected string $apikey;

    /** @var string Model id. */
    protected string $model;

    /** @var int Site timeout for one request, in seconds. */
    protected int $timeout;

    /** @var int Site cap for the tokens of an answer. */
    protected int $maxtokens;

    /**
     * Constructor.
     */
    public function __construct() {
        global $CFG;
        // The curl class is not autoloaded and tasks may not have loaded it.
        require_once($CFG->libdir . '/filelib.php');

        $config = get_config('mod_criticalcoach');
        $keyname = $this->key_setting();
        $this->apikey = self::decrypt((string)($config->$keyname ?? ''));
        $modelname = $this->model_setting();
        $this->model = trim((string)($config->$modelname ?? '')) ?: $this->default_model();
        $this->timeout = max(30, (int)($config->timeout ?? 120));
        $this->maxtokens = max(256, (int)($config->maxtokens ?? 4096));
    }

    /**
     * Name shown in error details.
     *
     * @return string
     */
    abstract public function name(): string;

    /**
     * Setting that stores the API key of this provider.
     *
     * @return string
     */
    abstract protected function key_setting(): string;

    /**
     * Setting that stores the model of this provider.
     *
     * @return string
     */
    abstract protected function model_setting(): string;

    /**
     * Model used when the setting is empty.
     *
     * @return string
     */
    abstract public function default_model(): string;

    /**
     * Decrypts a key stored by an encrypted admin setting.
     *
     * A value that cannot be decrypted is never used as it is: the call fails
     * as "not configured" instead of sending a wrong secret to the provider.
     *
     * @param string $stored Stored value.
     * @return string The key, or an empty string.
     */
    public static function decrypt(string $stored): string {
        if ($stored === '') {
            return '';
        }
        try {
            return trim((string)\core\encryption::decrypt($stored));
        } catch (\Throwable $e) {
            debugging('mod_criticalcoach: an API key could not be decrypted', DEBUG_DEVELOPER);
            return '';
        }
    }

    /**
     * Stops when the provider has no API key.
     *
     * @throws \moodle_exception
     */
    protected function require_key(): void {
        if ($this->apikey === '') {
            throw new \moodle_exception('error_notconfigured', 'mod_criticalcoach');
        }
    }

    /**
     * Model of a call: the one the activity chose, if the site still offers it,
     * or the default of the site.
     *
     * @param array $options Chat options.
     * @return string Model id.
     */
    protected function model(array $options): string {
        $chosen = trim((string)($options['model'] ?? ''));
        if ($chosen !== '' && in_array($chosen, \mod_criticalcoach\ai\factory::allowed_models(static::KEY), true)) {
            return $chosen;
        }
        return $this->model;
    }

    /**
     * Token cap of a call: what the caller asks for, never above the site cap.
     *
     * @param array $options Chat options.
     * @return int
     */
    protected function cap(array $options): int {
        $asked = (int)($options['max_tokens'] ?? 0);
        return $asked > 0 ? min($asked, $this->maxtokens) : $this->maxtokens;
    }

    /**
     * Time budget of a call, in seconds.
     *
     * @param array $options Chat options.
     * @return int
     */
    protected function budget(array $options): int {
        return empty($options['background']) ? min(self::INTERACTIVE_TIMEOUT, $this->timeout) : $this->timeout;
    }

    /**
     * Counts one call against the per-user and the site limits.
     *
     * @param int $userid User the call is made for, 0 to count only against the site limit.
     * @throws \moodle_exception When a limit is reached.
     */
    protected function count_call(int $userid): void {
        $config = get_config('mod_criticalcoach');
        $sitelimit = max(1, (int)($config->ratelimitsite ?? 2000));
        $userlimit = max(1, (int)($config->ratelimituser ?? 30));
        $cache = \cache::make('mod_criticalcoach', 'ratelimit');
        $window = (int)floor(time() / 60);

        $sitekey = 'site_' . $window;
        $sitecount = (int)$cache->get($sitekey);
        if ($sitecount >= $sitelimit) {
            throw new \moodle_exception('error_ratelimit', 'mod_criticalcoach');
        }
        $cache->set($sitekey, $sitecount + 1);

        if ($userid > 0) {
            $userkey = 'user_' . $userid . '_' . $window;
            $usercount = (int)$cache->get($userkey);
            if ($usercount >= $userlimit) {
                throw new \moodle_exception('error_ratelimit', 'mod_criticalcoach');
            }
            $cache->set($userkey, $usercount + 1);
        }
    }

    /**
     * POSTs a JSON body and decodes the JSON answer, retrying transient failures.
     *
     * Network errors, 429 and 5xx are retried with an exponential pause while
     * the budget allows. Any other status fails at once.
     *
     * @param string $url Full URL.
     * @param array $body Request body.
     * @param array $headers HTTP headers, authentication included.
     * @param int $budget Seconds available, retries included.
     * @return array Decoded answer.
     * @throws api_exception
     */
    protected function post(string $url, array $body, array $headers, int $budget): array {
        $encoded = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($encoded === false) {
            throw new api_exception(0, 'The request could not be encoded as JSON');
        }
        $deadline = microtime(true) + $budget;
        $status = 0;
        $detail = '';

        for ($attempt = 1; $attempt <= self::MAX_ATTEMPTS; $attempt++) {
            $remaining = (int)max(1, ceil($deadline - microtime(true)));
            $curl = new \curl();
            $curl->setHeader($headers);
            $raw = $curl->post($url, $encoded, [
                'CURLOPT_TIMEOUT' => $remaining,
                'CURLOPT_CONNECTTIMEOUT' => min(self::CONNECT_TIMEOUT, $remaining),
            ]);

            if ($curl->get_errno()) {
                $status = 0;
                $detail = (string)$curl->error;
            } else {
                $info = $curl->get_info();
                $status = (int)($info['http_code'] ?? 0);
                $decoded = json_decode((string)$raw, true);
                if ($status >= 200 && $status < 300) {
                    if (!is_array($decoded)) {
                        throw new api_exception($status, $this->name() . ': the answer is not valid JSON');
                    }
                    return $decoded;
                }
                $detail = is_array($decoded) ? (string)($decoded['error']['message'] ?? '') : '';
                $detail = $detail !== '' ? $detail : 'HTTP ' . $status;
                if ($status !== 429 && $status < 500) {
                    break;
                }
            }

            if (!$this->pause($attempt, $deadline)) {
                break;
            }
        }

        throw new api_exception($status, $this->name() . ': ' . $detail);
    }

    /**
     * Waits before a retry, never beyond the deadline.
     *
     * @param int $attempt Attempt that has just failed, from 1.
     * @param float $deadline Moment the budget ends (microtime).
     * @return bool False when there is no time left to retry.
     */
    protected function pause(int $attempt, float $deadline): bool {
        $remaining = $deadline - microtime(true);
        if ($remaining <= 1) {
            return false;
        }
        if (!(defined('PHPUNIT_TEST') && PHPUNIT_TEST)) {
            // Never spend more than half of what is left waiting.
            sleep((int)max(0, min(2 ** ($attempt - 1), floor($remaining / 2))));
        }
        return ($deadline - microtime(true)) > 0;
    }

    /**
     * Splits the messages into the system text and alternating user/assistant turns.
     *
     * Anthropic and Gemini take the system text apart and reject two turns in a
     * row from the same role or a conversation that does not start with the user.
     *
     * @param array $messages Messages in the internal format.
     * @return array ['system' => string, 'turns' => [['role' => user|assistant, 'content' => string], ...]]
     */
    protected function split_turns(array $messages): array {
        $system = [];
        $turns = [];
        foreach ($messages as $message) {
            $content = trim((string)($message['content'] ?? ''));
            if ($content === '') {
                continue;
            }
            $role = (string)($message['role'] ?? 'user');
            if ($role === 'system') {
                $system[] = $content;
                continue;
            }
            $role = $role === 'assistant' ? 'assistant' : 'user';
            $last = count($turns) - 1;
            if ($last >= 0 && $turns[$last]['role'] === $role) {
                $turns[$last]['content'] .= "\n\n" . $content;
            } else {
                $turns[] = ['role' => $role, 'content' => $content];
            }
        }
        if (empty($turns) || $turns[0]['role'] === 'assistant') {
            array_unshift($turns, ['role' => 'user', 'content' => '(Start.)']);
        }
        return ['system' => implode("\n\n", $system), 'turns' => $turns];
    }
}
