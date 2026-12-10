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
 * Life cycle of the attempts of a participant.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * Creates and looks up attempts, and says what a participant may do next.
 */
class attempts {
    /** @var string The conversation is open. */
    public const STATUS_INPROGRESS = 'inprogress';

    /** @var string The conversation is closed and read only. */
    public const STATUS_FINISHED = 'finished';

    /** @var string The coach owes a question. */
    public const PHASE_PENDINGQUESTION = 'pendingquestion';

    /** @var string The participant has to answer the question. */
    public const PHASE_ANSWER = 'answer';

    /** @var string The coach has to decide whether to ask the single follow-up. */
    public const PHASE_PENDINGFOLLOWUP = 'pendingfollowup';

    /** @var string The participant has to answer the follow-up. */
    public const PHASE_FOLLOWUP = 'followup';

    /** @var string The participant has to choose a decision. */
    public const PHASE_DECISION = 'decision';

    /** @var string The coach owes its reaction and the next question, or the closing. */
    public const PHASE_PENDINGADVANCE = 'pendingadvance';

    /** @var string Nothing else can happen. */
    public const PHASE_FINISHED = 'finished';

    /** @var string[] The four decisions a participant can take. */
    public const DECISIONS = ['accept', 'adapt', 'reject', 'unresolved'];

    /**
     * The latest attempt of a user in an activity.
     *
     * @param int $instanceid Activity id.
     * @param int $userid User id.
     * @return \stdClass|null
     */
    public static function latest(int $instanceid, int $userid): ?\stdClass {
        global $DB;
        $records = $DB->get_records(
            'criticalcoach_attempts',
            ['criticalcoachid' => $instanceid, 'userid' => $userid],
            'attempt DESC',
            '*',
            0,
            1
        );
        return $records ? reset($records) : null;
    }

    /**
     * Tells whether a user may start a new attempt.
     *
     * @param \stdClass $instance Activity record.
     * @param int $userid User id.
     * @return bool
     */
    public static function can_start(\stdClass $instance, int $userid): bool {
        global $DB;
        $params = ['criticalcoachid' => $instance->id, 'userid' => $userid];
        if ($DB->record_exists('criticalcoach_attempts', $params + ['status' => self::STATUS_INPROGRESS])) {
            return false;
        }
        if ((int)$instance->maxattempts === 0) {
            return true;
        }
        return $DB->count_records('criticalcoach_attempts', $params) < (int)$instance->maxattempts;
    }

    /**
     * Language of the fixed texts of a new conversation.
     *
     * @param \stdClass $instance Activity record.
     * @return string Language code.
     */
    public static function lang_for(\stdClass $instance): string {
        return $instance->langmode === 'fixed' ? (string)$instance->fixedlang : current_language();
    }

    /**
     * Starts an attempt with the work of the participant.
     *
     * @param \stdClass $instance Activity record.
     * @param \stdClass $cm Course module.
     * @param int $userid User id.
     * @param string $worktext Text of the work.
     * @param string $source Where the work came from: text, file or the name of an import source.
     * @return \stdClass The new attempt.
     */
    public static function start(\stdClass $instance, \stdClass $cm, int $userid, string $worktext, string $source): \stdClass {
        global $DB;
        if (!self::can_start($instance, $userid)) {
            throw new \moodle_exception('error_noattemptsleft', 'mod_criticalcoach');
        }
        $previous = self::latest((int)$instance->id, $userid);
        $now = time();
        $attempt = (object)[
            'criticalcoachid' => $instance->id,
            'userid' => $userid,
            'attempt' => $previous ? $previous->attempt + 1 : 1,
            'status' => self::STATUS_INPROGRESS,
            'phase' => self::PHASE_PENDINGQUESTION,
            'currentquestion' => 1,
            'totalquestions' => max(1, (int)$instance->maxquestions),
            'plan' => null,
            'worktext' => $worktext,
            'worksource' => $source,
            'lang' => self::lang_for($instance),
            'tokensin' => 0,
            'tokensout' => 0,
            'timestarted' => $now,
            'timefinished' => 0,
            'timemodified' => $now,
        ];
        $attempt->id = $DB->insert_record('criticalcoach_attempts', $attempt);

        $event = \mod_criticalcoach\event\attempt_started::create([
            'objectid' => $attempt->id,
            'context' => \context_module::instance($cm->id),
            'relateduserid' => $userid,
        ]);
        $event->trigger();
        return $attempt;
    }

    /**
     * Deletes attempts with everything that hangs from them.
     *
     * @param int[] $attemptids Attempt ids.
     * @param \context_module|null $context Module context, to delete the work files too.
     */
    public static function delete(array $attemptids, ?\context_module $context = null): void {
        global $DB;
        if (empty($attemptids)) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($attemptids, SQL_PARAMS_NAMED);
        $gradeids = $DB->get_fieldset_select('criticalcoach_grades', 'id', "attemptid $insql", $params);
        if ($gradeids) {
            [$gradesql, $gradeparams] = $DB->get_in_or_equal($gradeids, SQL_PARAMS_NAMED);
            $DB->delete_records_select('criticalcoach_grade_log', "gradeid $gradesql", $gradeparams);
        }
        $DB->delete_records_select('criticalcoach_grades', "attemptid $insql", $params);
        $DB->delete_records_select('criticalcoach_decisions', "attemptid $insql", $params);
        $DB->delete_records_select('criticalcoach_messages', "attemptid $insql", $params);
        $DB->delete_records_select('criticalcoach_attempts', "id $insql", $params);
        if ($context !== null) {
            $fs = get_file_storage();
            foreach ($attemptids as $attemptid) {
                $fs->delete_area_files($context->id, 'mod_criticalcoach', 'work', $attemptid);
                $fs->delete_area_files($context->id, 'mod_criticalcoach', speech::FILEAREA, $attemptid);
            }
        }
    }
}
