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
 * Grades of the attempts: AI proposal, tutor review and publication.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

use mod_criticalcoach\ai\factory;
use mod_criticalcoach\rag\retriever;

/**
 * Everything about the grade of an attempt.
 *
 * A grade reaches the gradebook only in the "approved" status. Until then the
 * participant sees nothing, in the activity or in the gradebook, because
 * nothing has been written there.
 */
class grading {
    /** @var string The AI grades and the grade is published at once. */
    public const MODE_AI = 'ai';

    /** @var string The AI proposes and a tutor approves. */
    public const MODE_AIREVIEW = 'aireview';

    /** @var string A tutor grades; the AI is not used. */
    public const MODE_MANUAL = 'manual';

    /** @var string Finishing the conversation gives the highest grade. */
    public const MODE_COMPLETION = 'completion';

    /** @var string Waiting for the AI to grade. */
    public const STATUS_PENDINGAI = 'pendingai';

    /** @var string The AI has proposed a grade and a tutor has to review it. */
    public const STATUS_PROPOSED = 'proposed';

    /** @var string A tutor has to grade by hand. */
    public const STATUS_MANUAL = 'manual';

    /** @var string The grade is final and published. */
    public const STATUS_APPROVED = 'approved';

    /** @var int Failed AI attempts after which the grade goes to manual review. */
    public const MAX_AI_ATTEMPTS = 3;

    /**
     * Tells whether the activity is graded.
     *
     * @param \stdClass $instance Activity record.
     * @return bool
     */
    public static function is_graded(\stdClass $instance): bool {
        return (int)$instance->grade !== 0;
    }

    /**
     * Highest grade of the activity: the points, or the number of items of the scale.
     *
     * @param \stdClass $instance Activity record.
     * @return float
     */
    public static function max_grade(\stdClass $instance): float {
        global $DB;
        $grade = (int)$instance->grade;
        if ($grade > 0) {
            return (float)$grade;
        }
        if ($grade < 0) {
            $scale = $DB->get_record('scale', ['id' => -$grade]);
            return $scale ? (float)count(explode(',', $scale->scale)) : 0.0;
        }
        return 0.0;
    }

    /**
     * Converts a percentage to the grade of the activity.
     *
     * @param \stdClass $instance Activity record.
     * @param float $percent From 0 to 100.
     * @return float Points, or the position of the scale item (from 1).
     */
    public static function from_percent(\stdClass $instance, float $percent): float {
        $percent = max(0.0, min(100.0, $percent));
        $max = self::max_grade($instance);
        if ((int)$instance->grade < 0) {
            return $max <= 1 ? $max : (float)(round($percent / 100 * ($max - 1)) + 1);
        }
        return round($percent / 100 * $max, 2);
    }

    /**
     * A grade as people read it.
     *
     * @param \stdClass $instance Activity record.
     * @param float|string|null $value Grade.
     * @return string
     */
    public static function display(\stdClass $instance, $value): string {
        global $DB;
        if ($value === null || $value === '') {
            return '';
        }
        if ((int)$instance->grade < 0) {
            $scale = $DB->get_record('scale', ['id' => -(int)$instance->grade]);
            $items = $scale ? array_map('trim', explode(',', $scale->scale)) : [];
            return format_string($items[(int)round((float)$value) - 1] ?? '');
        }
        return format_float((float)$value, 2, true, true) . ' / ' . format_float(self::max_grade($instance), 2, true, true);
    }

    /**
     * Starts the grading of an attempt that has just finished.
     *
     * @param \stdClass $attempt Attempt record.
     * @param \stdClass $instance Activity record.
     */
    public static function on_finished(\stdClass $attempt, \stdClass $instance): void {
        global $DB;
        if (!self::is_graded($instance) || $DB->record_exists('criticalcoach_grades', ['attemptid' => $attempt->id])) {
            return;
        }
        $now = time();
        $grade = (object)[
            'attemptid' => $attempt->id,
            'criticalcoachid' => $instance->id,
            'userid' => $attempt->userid,
            'status' => self::STATUS_PENDINGAI,
            'aiattempts' => 0,
            'timecreated' => $now,
            'timemodified' => $now,
        ];
        switch ($instance->grademode) {
            case self::MODE_COMPLETION:
                $grade->status = self::STATUS_APPROVED;
                $grade->finalgrade = self::max_grade($instance);
                break;
            case self::MODE_MANUAL:
                $grade->status = self::STATUS_MANUAL;
                break;
        }
        $grade->id = $DB->insert_record('criticalcoach_grades', $grade);

        if ($grade->status === self::STATUS_APPROVED) {
            self::log_published($grade, 'completion');
            self::publish($instance, (int)$attempt->userid);
        } else if ($grade->status === self::STATUS_PENDINGAI) {
            $task = new \mod_criticalcoach\task\grade_attempt();
            $task->set_custom_data(['gradeid' => $grade->id]);
            \core\task\manager::queue_adhoc_task($task, true);
        }
    }

    /**
     * Asks the AI to grade an attempt.
     *
     * A failure is counted; after MAX_AI_ATTEMPTS the grade goes to a tutor.
     *
     * @param int $gradeid Grade id.
     * @return bool True when the AI graded.
     */
    public static function run_ai(int $gradeid): bool {
        global $DB;
        $grade = $DB->get_record('criticalcoach_grades', ['id' => $gradeid]);
        if (!$grade || $grade->status !== self::STATUS_PENDINGAI) {
            return false;
        }
        $instance = $DB->get_record('criticalcoach', ['id' => $grade->criticalcoachid], '*', MUST_EXIST);
        $attempt = $DB->get_record('criticalcoach_attempts', ['id' => $grade->attemptid], '*', MUST_EXIST);

        try {
            $data = self::ask_ai($instance, $attempt);
        } catch (\Throwable $e) {
            log::error('AI grading of attempt ' . $attempt->id, $e);
            $data = null;
        }

        $now = time();
        if ($data === null) {
            $grade->aiattempts++;
            $grade->timemodified = $now;
            if ($grade->aiattempts >= self::MAX_AI_ATTEMPTS) {
                $grade->status = self::STATUS_MANUAL;
            }
            $DB->update_record('criticalcoach_grades', $grade);
            if ($grade->status === self::STATUS_MANUAL) {
                self::notify_tutors($instance, $attempt);
            }
            return false;
        }

        $grade->aigrade = self::from_percent($instance, $data['grade']);
        $grade->aifeedback = $data['feedback'];
        $grade->aicriteria = json_encode($data['criteria']);
        $grade->timeai = $now;
        $grade->timemodified = $now;
        if ($instance->grademode === self::MODE_AI) {
            $grade->status = self::STATUS_APPROVED;
            $grade->finalgrade = $grade->aigrade;
            $grade->finalfeedback = $grade->aifeedback;
        } else {
            $grade->status = self::STATUS_PROPOSED;
        }
        $DB->update_record('criticalcoach_grades', $grade);

        if ($grade->status === self::STATUS_APPROVED) {
            self::log_published($grade, 'ai');
            self::publish($instance, (int)$grade->userid);
        } else {
            self::notify_tutors($instance, $attempt);
        }
        return true;
    }

    /**
     * Calls the AI and validates its answer.
     *
     * Only a JSON object with a number in range is accepted: a grade is never
     * read out of free text.
     *
     * @param \stdClass $instance Activity record.
     * @param \stdClass $attempt Attempt record.
     * @return array|null ['grade' => float 0-100, 'feedback' => string, 'criteria' => array], or null when unusable.
     */
    protected static function ask_ai(\stdClass $instance, \stdClass $attempt): ?array {
        global $DB;
        $config = get_config('mod_criticalcoach');
        $criteria = trim((string)$instance->gradingcriteria);
        if ($criteria === '') {
            $criteria = get_string('gradingcriteria_default', 'mod_criticalcoach');
        }
        $chunks = retriever::retrieve((int)$instance->id, $criteria, max(1, (int)($config->retrievek ?? 6)));
        $messages = $DB->get_records('criticalcoach_messages', ['attemptid' => $attempt->id], 'id');
        $decisions = $DB->get_records('criticalcoach_decisions', ['attemptid' => $attempt->id], 'questionnumber');
        $maxwork = max(1000, (int)(($config->maxworkchars ?? 0) ?: 40000));

        $user = prompts::knowledge($chunks) . "\n\n"
            . prompts::work(\core_text::substr((string)$attempt->worktext, 0, $maxwork)) . "\n\n"
            . prompts::transcript($messages) . "\n\n"
            . prompts::task_grade($criteria, $decisions);
        $result = factory::chat()->chat([
            ['role' => 'system', 'content' => prompts::grading_system(conversation::language_name((string)$attempt->lang))],
            ['role' => 'user', 'content' => $user],
        ], [
            'json' => true,
            'max_tokens' => 2000,
            'background' => true,
            'model' => (string)($instance->model ?? ''),
        ]);

        $DB->update_record('criticalcoach_attempts', (object)[
            'id' => $attempt->id,
            'tokensin' => $attempt->tokensin + $result->tokensin,
            'tokensout' => $attempt->tokensout + $result->tokensout,
        ]);

        $data = $result->json();
        if ($data === null || !isset($data['grade']) || !is_numeric($data['grade'])) {
            return null;
        }
        $percent = (float)$data['grade'];
        if ($percent < 0 || $percent > 100) {
            return null;
        }
        $rows = [];
        foreach ((array)($data['criteria'] ?? []) as $row) {
            if (!is_array($row) || trim((string)($row['criterion'] ?? '')) === '') {
                continue;
            }
            $score = isset($row['score']) && is_numeric($row['score']) ? max(0.0, min(100.0, (float)$row['score'])) : null;
            $rows[] = [
                'criterion' => \core_text::substr(trim((string)$row['criterion']), 0, 255),
                'score' => $score,
                'justification' => \core_text::substr(trim((string)($row['justification'] ?? '')), 0, 2000),
            ];
        }
        return [
            'grade' => $percent,
            'feedback' => \core_text::substr(trim((string)($data['feedback'] ?? '')), 0, 4000),
            'criteria' => $rows,
        ];
    }

    /**
     * A tutor sets or approves the grade of an attempt.
     *
     * Every call is recorded: who, when, the grade of the AI and the grade before and after.
     *
     * @param int $gradeid Grade id.
     * @param int $reviewerid Tutor.
     * @param float|null $value Final grade; null to accept the proposal of the AI.
     * @param string|null $feedback Final comment; null to accept the comment of the AI.
     */
    public static function approve(int $gradeid, int $reviewerid, ?float $value = null, ?string $feedback = null): void {
        global $DB;
        $grade = $DB->get_record('criticalcoach_grades', ['id' => $gradeid], '*', MUST_EXIST);
        $instance = $DB->get_record('criticalcoach', ['id' => $grade->criticalcoachid], '*', MUST_EXIST);
        if ($value === null) {
            if ($grade->aigrade === null) {
                throw new \moodle_exception('error_nograde', 'mod_criticalcoach');
            }
            $value = (float)$grade->aigrade;
        }
        $value = max(0.0, min(self::max_grade($instance), $value));
        if ((int)$instance->grade < 0) {
            $value = max(1.0, round($value));
        }
        $old = $grade->finalgrade;
        $now = time();

        if ($grade->aigrade === null) {
            $action = 'manual';
        } else {
            $action = abs((float)$grade->aigrade - $value) < 0.00001 ? 'approve' : 'modify';
        }
        $grade->finalgrade = $value;
        $grade->finalfeedback = $feedback ?? $grade->aifeedback;
        $grade->status = self::STATUS_APPROVED;
        $grade->reviewerid = $reviewerid;
        $grade->timereviewed = $now;
        $grade->timemodified = $now;

        $transaction = $DB->start_delegated_transaction();
        $DB->update_record('criticalcoach_grades', $grade);
        $DB->insert_record('criticalcoach_grade_log', (object)[
            'gradeid' => $grade->id,
            'userid' => $reviewerid,
            'action' => $action,
            'aigrade' => $grade->aigrade,
            'oldgrade' => $old,
            'newgrade' => $value,
            'timecreated' => $now,
        ]);
        self::log_published($grade, $action);
        $transaction->allow_commit();

        self::publish($instance, (int)$grade->userid);
    }

    /**
     * Leaves a Moodle event for a grade that becomes final.
     *
     * @param \stdClass $grade Grade record.
     * @param string $action approve, modify or manual (a tutor), ai (automatic) or completion.
     */
    protected static function log_published(\stdClass $grade, string $action): void {
        $cm = get_coursemodule_from_instance('criticalcoach', $grade->criticalcoachid, 0, false, MUST_EXIST);
        \mod_criticalcoach\event\grade_published::create([
            'context' => \context_module::instance($cm->id),
            'objectid' => $grade->id,
            'relateduserid' => $grade->userid,
            'other' => ['attemptid' => (int)$grade->attemptid, 'action' => $action],
        ])->trigger();
    }

    /**
     * Writes the grade of a user to the gradebook.
     *
     * @param \stdClass $instance Activity record.
     * @param int $userid User id.
     */
    public static function publish(\stdClass $instance, int $userid): void {
        global $CFG;
        require_once($CFG->dirroot . '/mod/criticalcoach/lib.php');
        criticalcoach_update_grades($instance, $userid);
    }

    /**
     * Published grades of an activity, the best one of each user.
     *
     * @param int $instanceid Activity id.
     * @param int $userid One user, or 0 for all.
     * @return \stdClass[] By user id: userid, rawgrade, feedback, feedbackformat, usermodified, dategraded.
     */
    public static function published(int $instanceid, int $userid = 0): array {
        global $DB;
        $params = ['criticalcoachid' => $instanceid, 'status' => self::STATUS_APPROVED];
        if ($userid) {
            $params['userid'] = $userid;
        }
        $grades = [];
        foreach ($DB->get_records('criticalcoach_grades', $params, 'finalgrade ASC, id ASC') as $grade) {
            if ($grade->finalgrade === null) {
                continue;
            }
            // Ordered by grade: the last row of each user is the best one.
            $grades[$grade->userid] = (object)[
                'userid' => $grade->userid,
                'rawgrade' => (float)$grade->finalgrade,
                'feedback' => (string)$grade->finalfeedback,
                'feedbackformat' => FORMAT_PLAIN,
                'usermodified' => $grade->reviewerid ?: null,
                'dategraded' => $grade->timereviewed ?: $grade->timemodified,
            ];
        }
        return $grades;
    }

    /**
     * Tells the tutors that an attempt waits for their review.
     *
     * With separate groups only the tutors of the groups of the participant are told.
     *
     * @param \stdClass $instance Activity record.
     * @param \stdClass $attempt Attempt record.
     */
    public static function notify_tutors(\stdClass $instance, \stdClass $attempt): void {
        $cm = get_coursemodule_from_instance('criticalcoach', $instance->id, $instance->course);
        if (!$cm) {
            return;
        }
        $context = \context_module::instance($cm->id);
        $participant = \core_user::get_user($attempt->userid);
        if (!$participant) {
            return;
        }
        $separate = groups_get_activity_groupmode($cm) == SEPARATEGROUPS;
        $participantgroups = $separate ? groups_get_all_groups($instance->course, $attempt->userid, $cm->groupingid, 'g.id') : [];
        $url = new \moodle_url('/mod/criticalcoach/attempt.php', ['id' => $attempt->id]);

        foreach (get_enrolled_users($context, 'mod/criticalcoach:grade', 0, 'u.*', null, 0, 0, true) as $tutor) {
            if ($separate && !has_capability('moodle/site:accessallgroups', $context, $tutor)) {
                $tutorgroups = groups_get_all_groups($instance->course, $tutor->id, $cm->groupingid, 'g.id');
                if (!array_intersect_key($participantgroups, $tutorgroups)) {
                    continue;
                }
            }
            $a = (object)[
                'activity' => format_string($instance->name, true, ['context' => $context]),
                'participant' => fullname($participant, has_capability('moodle/site:viewfullnames', $context, $tutor)),
                'url' => $url->out(false),
            ];
            $manager = get_string_manager();
            $message = new \core\message\message();
            $message->component = 'mod_criticalcoach';
            $message->name = 'gradereview';
            $message->userfrom = \core_user::get_noreply_user();
            $message->userto = $tutor;
            $message->subject = $manager->get_string('message_review_subject', 'mod_criticalcoach', $a, $tutor->lang);
            $message->fullmessage = $manager->get_string('message_review_body', 'mod_criticalcoach', $a, $tutor->lang);
            $message->fullmessageformat = FORMAT_PLAIN;
            $message->fullmessagehtml = '';
            $message->smallmessage = $message->subject;
            $message->notification = 1;
            $message->contexturl = $url->out(false);
            $message->contexturlname = $a->activity;
            $message->courseid = $instance->course;
            message_send($message);
        }
    }
}
