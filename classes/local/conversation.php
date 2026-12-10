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
 * The turn-by-turn conversation between the coach and a participant.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

use mod_criticalcoach\ai\factory;
use mod_criticalcoach\ai\result;
use mod_criticalcoach\rag\retriever;

/**
 * Runs one attempt.
 *
 * The server decides everything: which question comes next, how many are left,
 * whether a follow-up is allowed and when the conversation closes. The browser
 * only sends the text and the decision of the participant. Each question goes
 * through the same steps:
 *
 *   coach asks -> participant answers -> (one optional follow-up and its answer)
 *   -> participant decides -> coach reacts and asks the next question, or closes.
 */
class conversation {
    /** @var int Most characters of an answer. */
    public const MAX_ANSWER_CHARS = 6000;

    /** @var int Most characters of the reason and of the note of a decision. */
    public const MAX_NOTE_CHARS = 1000;

    /** @var \stdClass Attempt record. */
    protected \stdClass $attempt;

    /** @var \stdClass Activity record. */
    protected \stdClass $instance;

    /** @var \stdClass Course module. */
    protected \stdClass $cm;

    /** @var \stdClass[]|null Blocks of the activity by id, loaded on demand. */
    protected ?array $blocks = null;

    /**
     * Constructor.
     *
     * @param \stdClass $attempt Attempt record.
     * @param \stdClass $instance Activity record.
     * @param \stdClass $cm Course module.
     */
    public function __construct(\stdClass $attempt, \stdClass $instance, \stdClass $cm) {
        $this->attempt = $attempt;
        $this->instance = $instance;
        $this->cm = $cm;
    }

    /**
     * Loads the conversation of an attempt.
     *
     * @param int $attemptid Attempt id.
     * @return self
     */
    public static function load(int $attemptid): self {
        global $DB;
        $attempt = $DB->get_record('criticalcoach_attempts', ['id' => $attemptid], '*', MUST_EXIST);
        $instance = $DB->get_record('criticalcoach', ['id' => $attempt->criticalcoachid], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('criticalcoach', $instance->id, $instance->course, false, MUST_EXIST);
        return new self($attempt, $instance, $cm);
    }

    /**
     * The attempt record.
     *
     * @return \stdClass
     */
    public function attempt(): \stdClass {
        return $this->attempt;
    }

    /**
     * The activity record.
     *
     * @return \stdClass
     */
    public function instance(): \stdClass {
        return $this->instance;
    }

    /**
     * The course module.
     *
     * @return \stdClass
     */
    public function cm(): \stdClass {
        return $this->cm;
    }

    /**
     * Runs a change to the attempt while no other request can change it.
     *
     * Two tabs, or a double click, must not produce two questions or two decisions.
     *
     * @param int $attemptid Attempt id.
     * @param callable $work Receives the conversation, freshly loaded, and returns the result.
     * @return mixed What the callable returns.
     */
    public static function locked(int $attemptid, callable $work) {
        $factory = \core\lock\lock_config::get_lock_factory('mod_criticalcoach');
        $lock = $factory->get_lock('attempt_' . $attemptid, 5);
        if (!$lock) {
            throw new \moodle_exception('error_busy', 'mod_criticalcoach');
        }
        try {
            return $work(self::load($attemptid));
        } finally {
            $lock->release();
        }
    }

    /**
     * Tells whether the coach owes a turn.
     *
     * @return bool
     */
    public function is_pending(): bool {
        return in_array($this->attempt->phase, [
            attempts::PHASE_PENDINGQUESTION,
            attempts::PHASE_PENDINGFOLLOWUP,
            attempts::PHASE_PENDINGADVANCE,
        ], true);
    }

    /**
     * Stores the answer of the participant to the question or to its follow-up.
     *
     * @param string $text Answer.
     */
    public function submit_answer(string $text): void {
        $phase = $this->attempt->phase;
        if ($phase !== attempts::PHASE_ANSWER && $phase !== attempts::PHASE_FOLLOWUP) {
            throw new \moodle_exception('error_wrongphase', 'mod_criticalcoach');
        }
        $text = trim($text);
        if ($text === '') {
            throw new \moodle_exception('error_emptyanswer', 'mod_criticalcoach');
        }
        $text = \core_text::substr($text, 0, self::MAX_ANSWER_CHARS);
        $this->add_message('participant', 'answer', $text);
        if ($phase === attempts::PHASE_ANSWER) {
            $this->set_phase(attempts::PHASE_PENDINGFOLLOWUP);
        } else {
            // The single follow-up has been used: the decision comes next.
            $this->ask_for_decision();
        }
    }

    /**
     * Stores the decision of the participant on the current question.
     *
     * @param string $decision accept, adapt, reject or unresolved.
     * @param string $reason Why the observation is rejected; required for reject.
     * @param string $note What the participant intends to change; the coach summarises it when empty.
     */
    public function submit_decision(string $decision, string $reason, string $note): void {
        global $DB;
        if ($this->attempt->phase !== attempts::PHASE_DECISION) {
            throw new \moodle_exception('error_wrongphase', 'mod_criticalcoach');
        }
        if (!in_array($decision, attempts::DECISIONS, true)) {
            throw new \moodle_exception('error_invaliddecision', 'mod_criticalcoach');
        }
        $reason = \core_text::substr(trim($reason), 0, self::MAX_NOTE_CHARS);
        $note = \core_text::substr(trim($note), 0, self::MAX_NOTE_CHARS);
        if ($decision === 'reject' && $reason === '') {
            throw new \moodle_exception('error_reasonrequired', 'mod_criticalcoach');
        }
        $number = (int)$this->attempt->currentquestion;
        $block = $this->block_for($number);

        $transaction = $DB->start_delegated_transaction();
        $DB->insert_record('criticalcoach_decisions', (object)[
            'attemptid' => $this->attempt->id,
            'questionnumber' => $number,
            'blockid' => $block->id ?? null,
            'focus' => $block->focus,
            'decision' => $decision,
            'reason' => $decision === 'reject' ? $reason : null,
            'note' => $note !== '' ? $note : null,
            'noteauthor' => 'participant',
            'timecreated' => time(),
        ]);
        $content = $this->str('decision_' . $decision);
        if ($decision === 'reject') {
            $content .= "\n" . $this->str('decision_reasonline', $reason);
        }
        if ($note !== '') {
            $content .= "\n" . $this->str('decision_noteline', $note);
        }
        $this->add_message('participant', 'decision', $content);
        $this->set_phase(attempts::PHASE_PENDINGADVANCE);
        $transaction->allow_commit();
    }

    /**
     * Writes the coach turn that is pending, if there is one.
     *
     * The AI is called before anything is stored, so a failure leaves the
     * attempt as it was and the same call can simply be repeated.
     *
     * @throws \moodle_exception When the AI cannot be reached; the attempt is unchanged.
     */
    public function run_pending(): void {
        switch ($this->attempt->phase) {
            case attempts::PHASE_PENDINGQUESTION:
                $this->ask_question();
                break;
            case attempts::PHASE_PENDINGFOLLOWUP:
                $this->maybe_follow_up();
                break;
            case attempts::PHASE_PENDINGADVANCE:
                $this->advance();
                break;
        }
    }

    /**
     * Writes the question the coach owes. The first time it also plans the conversation.
     */
    protected function ask_question(): void {
        global $DB;
        $number = (int)$this->attempt->currentquestion;
        if (empty($this->plan())) {
            $this->make_plan();
        }
        $block = $this->block_for($number);
        $chunks = $this->knowledge($block->focus . "\n" . $block->guidance);
        $task = prompts::task_question($block, $number, (int)$this->attempt->totalquestions, $this->used_before($number));
        $question = $this->coach_text($task, $chunks);
        if ($question === '') {
            $question = $this->str('fallbackquestion', $block->focus);
        }

        $transaction = $DB->start_delegated_transaction();
        $this->add_message('coach', 'question', $question);
        $this->set_phase(attempts::PHASE_ANSWER);
        $transaction->allow_commit();
    }

    /**
     * Lets the coach ask the single follow-up of a question, or moves on to the decision.
     */
    protected function maybe_follow_up(): void {
        global $DB;
        $number = (int)$this->attempt->currentquestion;
        $block = $this->block_for($number);
        $chunks = $this->knowledge($block->focus . "\n" . $block->guidance . "\n" . $this->last_answer());
        $reply = $this->call(prompts::task_followup($number), $chunks, true);
        $data = $reply->json();
        $followup = output_guard::tidy(trim((string)($data['followup'] ?? '')));
        if ($followup !== '' && output_guard::violates($followup, (string)$this->attempt->worktext)) {
            // A follow-up is optional: one that breaks the rules is simply not asked.
            $followup = '';
        }

        $transaction = $DB->start_delegated_transaction();
        if ($followup !== '') {
            $this->add_message('coach', 'followup', $followup);
            $this->set_phase(attempts::PHASE_FOLLOWUP);
        } else {
            $this->ask_for_decision();
        }
        $transaction->allow_commit();
    }

    /**
     * Adds the fixed message that asks for the decision.
     */
    protected function ask_for_decision(): void {
        $this->add_message('coach', 'decisionprompt', $this->str('decisionprompt'));
        $this->set_phase(attempts::PHASE_DECISION);
    }

    /**
     * After a decision: the coach reacts and asks the next question, or closes the conversation.
     */
    protected function advance(): void {
        global $DB;
        $number = (int)$this->attempt->currentquestion;
        $total = (int)$this->attempt->totalquestions;
        $decision = $DB->get_record(
            'criticalcoach_decisions',
            ['attemptid' => $this->attempt->id, 'questionnumber' => $number],
            '*',
            MUST_EXIST
        );
        $neednote = trim((string)$decision->note) === '';
        $nextblock = $number < $total ? $this->block_for($number + 1) : null;
        $query = $nextblock !== null
            ? $nextblock->focus . "\n" . $nextblock->guidance
            : $decision->focus . "\n" . $this->last_answer();
        $chunks = $this->knowledge($query);
        $again = $nextblock !== null && $this->used_before($number + 1);
        $task = prompts::task_advance($number, $decision->decision, $neednote, $nextblock, $total, $again);
        $work = (string)$this->attempt->worktext;

        $data = $this->call($task, $chunks, true)->json() ?? [];
        $reaction = output_guard::tidy(trim((string)($data['reaction'] ?? '')), 600);
        $question = output_guard::tidy(trim((string)($data['question'] ?? '')));
        $note = \core_text::substr(trim((string)($data['note'] ?? '')), 0, self::MAX_NOTE_CHARS);
        if ($reaction !== '' && output_guard::violates($reaction, $work)) {
            $reaction = '';
        }
        if ($note !== '' && output_guard::violates($note, $work)) {
            $note = '';
        }
        if ($nextblock !== null && ($question === '' || output_guard::violates($question, $work))) {
            // The question is not optional: ask for it on its own, with the fixed one as the last resort.
            $question = $this->coach_text(prompts::task_question($nextblock, $number + 1, $total, $again), $chunks);
            if ($question === '') {
                $question = $this->str('fallbackquestion', $nextblock->focus);
            }
        }

        $transaction = $DB->start_delegated_transaction();
        if ($neednote) {
            $DB->update_record('criticalcoach_decisions', (object)[
                'id' => $decision->id,
                'note' => $note !== '' ? $note : $this->str('note_none'),
                'noteauthor' => 'coach',
            ]);
        }
        if ($reaction !== '') {
            $this->add_message('coach', 'reaction', $reaction);
        }
        if ($nextblock !== null) {
            $this->attempt->currentquestion = $number + 1;
            $this->add_message('coach', 'question', $question);
            $this->set_phase(attempts::PHASE_ANSWER);
        } else {
            $this->close();
        }
        $transaction->allow_commit();

        if ($nextblock === null) {
            $this->after_close();
        }
    }

    /**
     * Writes the closing summary and makes the conversation read only.
     *
     * The summary is assembled here from the stored decisions, not written by
     * the AI: its shape is always the same and it cannot contain a rewrite of
     * the work.
     */
    protected function close(): void {
        global $DB;
        $decisions = $DB->get_records('criticalcoach_decisions', ['attemptid' => $this->attempt->id], 'questionnumber');
        $resolved = [];
        $unresolved = [];
        foreach ($decisions as $decision) {
            $line = '• ' . $this->str('summary_line', (object)[
                'focus' => $decision->focus,
                'decision' => $this->str('decision_' . $decision->decision),
                'note' => $decision->decision === 'reject' && trim((string)$decision->reason) !== ''
                    ? $this->str('decision_reasonline', $decision->reason)
                    : (string)$decision->note,
            ]);
            if ($decision->decision === 'unresolved') {
                $unresolved[] = $line;
            } else {
                $resolved[] = $line;
            }
        }
        $summary = $this->str('summary_intro');
        if ($resolved) {
            $summary .= "\n" . implode("\n", $resolved);
        }
        if ($unresolved) {
            $summary .= "\n\n" . $this->str('summary_unresolved') . "\n" . implode("\n", $unresolved);
        }
        $closing = trim((string)$this->instance->closingmessage);
        $summary .= "\n\n" . ($closing !== '' ? $closing : $this->str('summary_closing'));

        $this->add_message('coach', 'summary', $summary);
        $this->attempt->status = attempts::STATUS_FINISHED;
        $this->attempt->timefinished = time();
        $this->set_phase(attempts::PHASE_FINISHED);
    }

    /**
     * What follows a closed conversation: the event, completion and the grade.
     */
    protected function after_close(): void {
        global $CFG;
        require_once($CFG->libdir . '/completionlib.php');

        $event = \mod_criticalcoach\event\attempt_finished::create([
            'objectid' => $this->attempt->id,
            'context' => \context_module::instance($this->cm->id),
            'relateduserid' => $this->attempt->userid,
        ]);
        $event->trigger();

        $course = get_course($this->instance->course);
        $completion = new \completion_info($course);
        $cminfo = get_fast_modinfo($course, $this->attempt->userid)->get_cm($this->cm->id);
        if ($completion->is_enabled($cminfo) && !empty($this->instance->completionfinished)) {
            $completion->update_state($cminfo, COMPLETION_COMPLETE, $this->attempt->userid);
        }

        grading::on_finished($this->attempt, $this->instance);
    }

    /**
     * Decides which block each question draws on and stores it.
     *
     * In teacher order the blocks are taken as they are. In importance order
     * the AI ranks them for this work; if its answer cannot be used, the
     * teacher order applies.
     */
    protected function make_plan(): void {
        global $DB;
        $blocks = array_values($this->blocks());
        if (empty($blocks)) {
            throw new \moodle_exception('error_noblocks', 'mod_criticalcoach');
        }
        $total = (int)$this->attempt->totalquestions;
        $order = [];
        if ($this->instance->questionorder === 'importance' && count($blocks) > 1) {
            $query = implode("\n", array_map(static fn($block) => $block->focus . ' ' . $block->guidance, $blocks));
            $data = $this->call(prompts::task_plan($blocks, $total), $this->knowledge($query), true)->json();
            foreach ((array)($data['plan'] ?? []) as $number) {
                $index = (int)$number - 1;
                if (is_numeric($number) && isset($blocks[$index])) {
                    $order[] = $index;
                }
            }
            if (count($blocks) >= $total) {
                // Enough blocks for every question: none is asked twice.
                $order = array_values(array_unique($order));
            }
        }
        // Complete the plan in teacher order, going round the blocks again when there are fewer than questions.
        for ($i = 0; count($order) < $total && $i < $total * 2 + count($blocks); $i++) {
            $index = $i % count($blocks);
            if (count($blocks) < $total || !in_array($index, $order, true)) {
                $order[] = $index;
            }
        }
        $plan = [];
        foreach (array_slice($order, 0, $total) as $index) {
            $plan[] = (int)$blocks[$index]->id;
        }
        $this->attempt->plan = json_encode($plan);
        $DB->set_field('criticalcoach_attempts', 'plan', $this->attempt->plan, ['id' => $this->attempt->id]);
    }

    /**
     * The stored plan.
     *
     * @return int[] Block id of each question, in order.
     */
    protected function plan(): array {
        $plan = json_decode((string)$this->attempt->plan, true);
        return is_array($plan) ? array_map('intval', $plan) : [];
    }

    /**
     * Blocks of the activity, in the order of the teacher.
     *
     * @return \stdClass[] By id.
     */
    protected function blocks(): array {
        global $DB;
        if ($this->blocks === null) {
            $this->blocks = $DB->get_records('criticalcoach_blocks', ['criticalcoachid' => $this->instance->id], 'sortorder, id');
        }
        return $this->blocks;
    }

    /**
     * The block a question draws on.
     *
     * @param int $number Number of the question.
     * @return \stdClass Block; when it was deleted after the attempt started, a stand-in with the first block.
     */
    protected function block_for(int $number): \stdClass {
        $plan = $this->plan();
        $blocks = $this->blocks();
        $blockid = $plan[$number - 1] ?? 0;
        if (isset($blocks[$blockid])) {
            return $blocks[$blockid];
        }
        if (empty($blocks)) {
            throw new \moodle_exception('error_noblocks', 'mod_criticalcoach');
        }
        return reset($blocks);
    }

    /**
     * Tells whether the block of a question was already used by an earlier question.
     *
     * @param int $number Number of the question.
     * @return bool
     */
    protected function used_before(int $number): bool {
        $plan = $this->plan();
        return isset($plan[$number - 1]) && in_array($plan[$number - 1], array_slice($plan, 0, $number - 1), true);
    }

    /**
     * The knowledge base excerpts for a turn.
     *
     * The query joins what the turn is about with the last answer and the
     * start of the work. When the administrator allows it and the whole
     * knowledge base is small, all of it is sent instead.
     *
     * @param string $about Focus and guidance of the block, and the last answer when there is one.
     * @return \stdClass[]
     */
    protected function knowledge(string $about): array {
        $config = get_config('mod_criticalcoach');
        if (!empty($config->fullcontext)) {
            $all = retriever::everything((int)$this->instance->id, max(1000, (int)($config->fullcontextchars ?? 60000)));
            if ($all !== null) {
                return $all;
            }
        }
        $query = $about . "\n" . \core_text::substr((string)$this->attempt->worktext, 0, 2000);
        return retriever::retrieve((int)$this->instance->id, $query, max(1, (int)($config->retrievek ?? 6)));
    }

    /**
     * The last answer of the participant.
     *
     * @return string
     */
    protected function last_answer(): string {
        global $DB;
        $records = $DB->get_records(
            'criticalcoach_messages',
            ['attemptid' => $this->attempt->id, 'kind' => 'answer'],
            'id DESC',
            'id, content',
            0,
            1
        );
        return $records ? (string)reset($records)->content : '';
    }

    /**
     * Asks the AI for a text shown to the participant, and checks it.
     *
     * A text that breaks the rules is asked for once more with a reminder.
     *
     * @param string $task Task of the turn.
     * @param \stdClass[] $chunks Knowledge base excerpts.
     * @return string The text, or an empty string when both tries broke the rules.
     */
    protected function coach_text(string $task, array $chunks): string {
        $work = (string)$this->attempt->worktext;
        foreach ([$task, $task . "\n\n" . prompts::REMINDER] as $attempttask) {
            $text = output_guard::tidy($this->call($attempttask, $chunks, false)->text);
            if ($text !== '' && !output_guard::violates($text, $work)) {
                return $text;
            }
        }
        return '';
    }

    /**
     * Calls the AI with the whole context of the conversation.
     *
     * Every call carries the rules, the excerpts, the work and the transcript:
     * the model keeps no memory between calls.
     *
     * @param string $task Task of the turn.
     * @param \stdClass[] $chunks Knowledge base excerpts.
     * @param bool $json Whether the answer must be a JSON object.
     * @return result
     */
    protected function call(string $task, array $chunks, bool $json): result {
        global $DB;
        $maxwork = max(1000, (int)(get_config('mod_criticalcoach', 'maxworkchars') ?: 40000));
        $langname = $this->instance->langmode === 'fixed' ? self::language_name((string)$this->instance->fixedlang) : '';
        $messages = $DB->get_records('criticalcoach_messages', ['attemptid' => $this->attempt->id], 'id');
        $user = prompts::knowledge($chunks) . "\n\n"
            . prompts::work(\core_text::substr((string)$this->attempt->worktext, 0, $maxwork)) . "\n\n"
            . prompts::transcript($messages) . "\n\n"
            . $task;

        // The call can take many seconds: do not keep the session of the participant locked meanwhile.
        \core\session\manager::write_close();
        $result = factory::chat()->chat([
            ['role' => 'system', 'content' => prompts::system($this->instance, $langname)],
            ['role' => 'user', 'content' => $user],
        ], [
            'json' => $json,
            'max_tokens' => 1500,
            'model' => (string)($this->instance->model ?? ''),
        ], (int)$this->attempt->userid);

        $this->attempt->tokensin += $result->tokensin;
        $this->attempt->tokensout += $result->tokensout;
        $DB->update_record('criticalcoach_attempts', (object)[
            'id' => $this->attempt->id,
            'tokensin' => $this->attempt->tokensin,
            'tokensout' => $this->attempt->tokensout,
        ]);
        return $result;
    }

    /**
     * English name of a language, for the prompts.
     *
     * @param string $code Moodle language code.
     * @return string
     */
    public static function language_name(string $code): string {
        $base = strtolower(explode('_', $code)[0]);
        $names = get_string_manager()->get_list_of_languages('en');
        $name = $names[$base] ?? $code;
        return strtolower($code) === 'pt_br' ? 'Brazilian Portuguese' : $name;
    }

    /**
     * A string of the plugin in the language of this conversation.
     *
     * @param string $key String identifier.
     * @param mixed $a Placeholder values.
     * @return string
     */
    public function str(string $key, $a = null): string {
        return get_string_manager()->get_string($key, 'mod_criticalcoach', $a, (string)$this->attempt->lang);
    }

    /**
     * Adds a message to the conversation.
     *
     * @param string $role coach or participant.
     * @param string $kind Kind of message.
     * @param string $content Text.
     */
    protected function add_message(string $role, string $kind, string $content): void {
        global $DB;
        $DB->insert_record('criticalcoach_messages', (object)[
            'attemptid' => $this->attempt->id,
            'role' => $role,
            'kind' => $kind,
            'questionnumber' => $this->attempt->currentquestion,
            'content' => $content,
            'timecreated' => time(),
        ]);
    }

    /**
     * Stores the phase of the attempt, with its question number and status.
     *
     * @param string $phase One of the PHASE constants.
     */
    protected function set_phase(string $phase): void {
        global $DB;
        $this->attempt->phase = $phase;
        $this->attempt->timemodified = time();
        $DB->update_record('criticalcoach_attempts', (object)[
            'id' => $this->attempt->id,
            'phase' => $phase,
            'status' => $this->attempt->status,
            'currentquestion' => $this->attempt->currentquestion,
            'timefinished' => $this->attempt->timefinished,
            'timemodified' => $this->attempt->timemodified,
        ]);
    }

    /**
     * The conversation as the chat shows it.
     *
     * @return array See external\helper::state_structure().
     */
    public function state(): array {
        global $DB;
        $total = (int)$this->attempt->totalquestions;
        $focuses = [];
        $messages = [];
        foreach ($DB->get_records('criticalcoach_messages', ['attemptid' => $this->attempt->id], 'id') as $message) {
            $number = (int)$message->questionnumber;
            $label = '';
            if ($message->kind === 'question') {
                $focuses[$number] = $focuses[$number] ?? $this->block_for($number)->focus;
                $a = (object)['number' => $number, 'total' => $total, 'focus' => $focuses[$number]];
                $label = $this->str('questionlabel', $a);
            }
            $messages[] = [
                'id' => (int)$message->id,
                'role' => $message->role,
                'kind' => $message->kind,
                'questionnumber' => $number,
                'label' => $label,
                'content' => $message->content,
            ];
        }

        $awaiting = 'none';
        if ($this->is_pending()) {
            $awaiting = 'coach';
        } else if (in_array($this->attempt->phase, [attempts::PHASE_ANSWER, attempts::PHASE_FOLLOWUP], true)) {
            $awaiting = 'answer';
        } else if ($this->attempt->phase === attempts::PHASE_DECISION) {
            $awaiting = 'decision';
        }

        $nexturl = '';
        $nextname = '';
        if ($this->attempt->status === attempts::STATUS_FINISHED && !empty($this->instance->nextcmid)) {
            $modinfo = get_fast_modinfo($this->instance->course, $this->attempt->userid);
            $cms = $modinfo->get_cms();
            if (isset($cms[$this->instance->nextcmid]) && $cms[$this->instance->nextcmid]->uservisible) {
                $next = $cms[$this->instance->nextcmid];
                $nexturl = $next->url ? $next->url->out(false) : '';
                $nextname = $next->get_formatted_name();
            }
        }

        return [
            'attemptid' => (int)$this->attempt->id,
            'finished' => $this->attempt->status === attempts::STATUS_FINISHED,
            'awaiting' => $awaiting,
            'question' => (int)$this->attempt->currentquestion,
            'total' => $total,
            'progress' => $this->str('progress', (object)['number' => (int)$this->attempt->currentquestion, 'total' => $total]),
            'messages' => $messages,
            'nexturl' => $nexturl,
            'nextname' => $nextname,
            'error' => '',
        ];
    }
}
