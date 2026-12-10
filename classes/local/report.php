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
 * Data of the teacher report.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * Lists the participants of an activity with the state of their latest attempt,
 * and decides which participants a tutor may see.
 */
class report {
    /**
     * Tells whether the current user may see the data of a participant.
     *
     * With separate groups, a tutor without access to all groups only sees the
     * members of their own groups. Every page and file of the report asks here.
     *
     * @param \stdClass|\cm_info $cm Course module.
     * @param \context_module $context Module context.
     * @param int $userid Participant.
     * @return bool
     */
    public static function can_see_user($cm, \context_module $context, int $userid): bool {
        global $USER;
        if (groups_get_activity_groupmode($cm) != SEPARATEGROUPS || has_capability('moodle/site:accessallgroups', $context)) {
            return true;
        }
        $mine = groups_get_all_groups($cm->course, $USER->id, $cm->groupingid, 'g.id');
        $theirs = groups_get_all_groups($cm->course, $userid, $cm->groupingid, 'g.id');
        return !empty(array_intersect_key($mine, $theirs));
    }

    /**
     * Rows of the report: one for each attempt, and one for each participant who has not started.
     *
     * @param \stdClass $instance Activity record.
     * @param \stdClass|\cm_info $cm Course module.
     * @param \context_module $context Module context.
     * @param int $groupid Group to show, 0 for all the groups the user may see.
     * @param bool $pendingonly Only attempts whose grade waits for a tutor.
     * @return array Rows for the report template.
     */
    public static function rows(\stdClass $instance, $cm, \context_module $context, int $groupid, bool $pendingonly): array {
        global $DB;
        $userfields = \core_user\fields::for_name()->get_sql('u', false, '', '', false)->selects;
        $fields = 'u.id, ' . $userfields;
        $users = get_enrolled_users($context, 'mod/criticalcoach:submit', $groupid, $fields, 'u.lastname, u.firstname');
        if (empty($users)) {
            return [];
        }
        $viewfullnames = has_capability('moodle/site:viewfullnames', $context);
        $cangrade = has_capability('mod/criticalcoach:grade', $context);

        [$insql, $params] = $DB->get_in_or_equal(array_keys($users), SQL_PARAMS_NAMED);
        $params['instanceid'] = $instance->id;
        $byuser = [];
        $attempts = $DB->get_records_select(
            'criticalcoach_attempts',
            "criticalcoachid = :instanceid AND userid $insql",
            $params,
            'attempt ASC'
        );
        foreach ($attempts as $attempt) {
            $byuser[$attempt->userid][] = $attempt;
        }
        $grades = [];
        foreach ($DB->get_records('criticalcoach_grades', ['criticalcoachid' => $instance->id]) as $grade) {
            $grades[$grade->attemptid] = $grade;
        }
        $answered = $DB->get_records_sql_menu(
            "SELECT d.attemptid, COUNT(d.id)
               FROM {criticalcoach_decisions} d
               JOIN {criticalcoach_attempts} a ON a.id = d.attemptid
              WHERE a.criticalcoachid = ?
           GROUP BY d.attemptid",
            [$instance->id]
        );

        $rows = [];
        foreach ($users as $user) {
            if (!self::can_see_user($cm, $context, (int)$user->id)) {
                continue;
            }
            // Every attempt has its row; a participant without attempts has one too.
            $several = count($byuser[$user->id] ?? []) > 1;
            foreach ($byuser[$user->id] ?? [null] as $attempt) {
                $grade = $attempt ? ($grades[$attempt->id] ?? null) : null;
                $pending = $grade && in_array($grade->status, [grading::STATUS_PROPOSED, grading::STATUS_MANUAL], true);
                if ($pendingonly && !$pending) {
                    continue;
                }
                $status = $attempt ? $attempt->status : 'notstarted';
                $gradetext = '';
                if ($grade) {
                    if ($grade->status === grading::STATUS_APPROVED) {
                        $gradetext = grading::display($instance, $grade->finalgrade);
                    } else if ($grade->status === grading::STATUS_PROPOSED) {
                        $proposal = grading::display($instance, $grade->aigrade);
                        $gradetext = get_string('grade_proposed', 'mod_criticalcoach', $proposal);
                    } else {
                        $gradetext = get_string('gradestatus_' . $grade->status, 'mod_criticalcoach');
                    }
                }
                $date = '';
                if ($attempt) {
                    $date = userdate($attempt->timefinished ?: $attempt->timemodified, get_string('strftimedatetimeshort'));
                }
                $rows[] = [
                    'fullname' => fullname($user, $viewfullnames),
                    'attempt' => $attempt ? (int)$attempt->attempt : '',
                    'attemptlabel' => $several ? get_string('attemptnumber', 'mod_criticalcoach', (int)$attempt->attempt) : '',
                    'status' => get_string('status_' . $status, 'mod_criticalcoach'),
                    'questions' => $attempt
                        ? get_string('questionsdone', 'mod_criticalcoach', (object)[
                            'done' => (int)($answered[$attempt->id] ?? 0),
                            'total' => (int)$attempt->totalquestions,
                        ])
                        : '',
                    'date' => $date,
                    'grade' => $gradetext,
                    'attempturl' => $attempt
                        ? (new \moodle_url('/mod/criticalcoach/attempt.php', ['id' => $attempt->id]))->out(false)
                        : '',
                    'canapprove' => $cangrade && $grade && $grade->status === grading::STATUS_PROPOSED,
                    'gradeid' => $grade->id ?? 0,
                ];
            }
        }
        return $rows;
    }
}
