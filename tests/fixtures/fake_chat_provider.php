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
 * Scripted AI provider for the tests.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

use mod_criticalcoach\ai\api_exception;
use mod_criticalcoach\ai\chat_provider;
use mod_criticalcoach\ai\result;

/**
 * An AI that needs no network.
 *
 * It recognises the task at the end of each prompt and gives a fixed answer
 * of the right shape. PHPUnit tests can queue other answers, or failures, and
 * read the prompts it received. Behat scenarios always talk to this class.
 *
 * Two markers in the participant's text change its behaviour, so a Behat
 * scenario can steer it without touching PHP: an answer containing [vague]
 * gets a follow-up question, and a work containing [aidown] makes every call
 * fail.
 */
class mod_criticalcoach_fake_chat_provider implements chat_provider {
    /** @var array Answers to give before the automatic ones: strings, or exceptions to throw. */
    public static array $queue = [];

    /** @var array Calls received: ['system' => string, 'user' => string, 'options' => array, 'userid' => int]. */
    public static array $calls = [];

    /** @var int Grade, from 0 to 100, of the automatic grading answer. */
    public static int $grade = 80;

    /**
     * Forgets the queue and the calls.
     */
    public static function reset(): void {
        self::$queue = [];
        self::$calls = [];
        self::$grade = 80;
    }

    /**
     * The task part of the calls received, in order.
     *
     * @return string[] One of plan, question, followup, advance, grade or unknown per call.
     */
    public static function tasks(): array {
        return array_map(static fn(array $call): string => self::task_of($call['user']), self::$calls);
    }

    /**
     * Names the task a prompt asks for.
     *
     * @param string $prompt User message of the call.
     * @return string
     */
    protected static function task_of(string $prompt): string {
        $map = [
            'TASK. Read the work against' => 'plan',
            'TASK. Write critical question' => 'question',
            'You may ask one follow-up question' => 'followup',
            'TASK. The participant has decided' => 'advance',
            'TASK. Grade the participation' => 'grade',
        ];
        foreach ($map as $needle => $task) {
            if (strpos($prompt, $needle) !== false) {
                return $task;
            }
        }
        return 'unknown';
    }

    #[\Override]
    public function chat(array $messages, array $options = [], int $userid = 0): result {
        $system = '';
        $user = '';
        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $system .= $message['content'];
            } else {
                $user .= $message['content'];
            }
        }
        self::$calls[] = ['system' => $system, 'user' => $user, 'options' => $options, 'userid' => $userid];

        if (!empty(self::$queue)) {
            $next = array_shift(self::$queue);
            if ($next instanceof \Throwable) {
                throw $next;
            }
            return new result((string)$next, 10, 5);
        }
        if (strpos($user, '[aidown]') !== false) {
            throw new api_exception(503, 'The fake AI is down');
        }
        return new result($this->automatic($user), 10, 5);
    }

    /**
     * The fixed answer for a task.
     *
     * @param string $prompt User message of the call.
     * @return string
     */
    protected function automatic(string $prompt): string {
        $task = substr($prompt, (int)strrpos($prompt, 'TASK.'));
        switch (self::task_of($prompt)) {
            case 'plan':
                preg_match('/for (\d+) questions/', $task, $match);
                return json_encode(['plan' => range(1, max(1, (int)($match[1] ?? 1)))]);
            case 'question':
                preg_match('/Focus: (.*)/', $task, $match);
                return $this->question(trim($match[1] ?? ''));
            case 'followup':
                // The last answer of the participant is the last line of the transcript.
                $transcript = substr($prompt, 0, (int)strpos($prompt, '=== CONVERSATION SO FAR END ==='));
                $last = substr($transcript, (int)strrpos($transcript, 'PARTICIPANT ('));
                $vague = strpos($last, '[vague]') !== false;
                return json_encode(['followup' => $vague ? 'Which part of your work shows that?' : '']);
            case 'advance':
                $data = ['reaction' => 'Your decision is noted.'];
                if (strpos($task, '"note"') !== false) {
                    $data['note'] = 'Review the point discussed in this question.';
                }
                if (preg_match('/"question": critical question \d+ of \d+\. Focus: (.*?)\. What to challenge/', $task, $match)) {
                    $data['question'] = $this->question($match[1]);
                }
                return json_encode($data);
            case 'grade':
                return json_encode([
                    'grade' => self::$grade,
                    'feedback' => 'You answered every question and justified your decisions.',
                    'criteria' => [
                        ['criterion' => 'Depth', 'score' => self::$grade, 'justification' => 'The answers pointed to the work.'],
                    ],
                ]);
        }
        return '';
    }

    /**
     * A question about a focus.
     *
     * @param string $focus Focus of the block.
     * @return string
     */
    protected function question(string $focus): string {
        return 'What in your work supports what you state about ' . $focus . '?';
    }
}
