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
 * Privacy API of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\privacy;

use core_privacy\local\metadata\collection;
use core_privacy\local\request\approved_contextlist;
use core_privacy\local\request\approved_userlist;
use core_privacy\local\request\contextlist;
use core_privacy\local\request\helper;
use core_privacy\local\request\transform;
use core_privacy\local\request\userlist;
use core_privacy\local\request\writer;
use mod_criticalcoach\local\attempts;

/**
 * Declares, exports and deletes the personal data the plugin stores or sends.
 */
class provider implements
    \core_privacy\local\metadata\provider,
    \core_privacy\local\request\core_userlist_provider,
    \core_privacy\local\request\plugin\provider,
    \core_privacy\local\request\user_preference_provider {
    #[\Override]
    public static function get_metadata(collection $collection): collection {
        $collection->add_database_table('criticalcoach_attempts', [
            'userid' => 'privacy:metadata:attempts:userid',
            'worktext' => 'privacy:metadata:attempts:worktext',
            'worksource' => 'privacy:metadata:attempts:worksource',
            'lang' => 'privacy:metadata:attempts:lang',
            'plan' => 'privacy:metadata:attempts:plan',
            'tokensin' => 'privacy:metadata:attempts:tokens',
            'tokensout' => 'privacy:metadata:attempts:tokens',
            'status' => 'privacy:metadata:attempts:status',
            'timestarted' => 'privacy:metadata:attempts:timestarted',
            'timefinished' => 'privacy:metadata:attempts:timefinished',
        ], 'privacy:metadata:attempts');
        $collection->add_database_table('criticalcoach_messages', [
            'role' => 'privacy:metadata:messages:role',
            'kind' => 'privacy:metadata:messages:kind',
            'content' => 'privacy:metadata:messages:content',
            'timecreated' => 'privacy:metadata:messages:timecreated',
        ], 'privacy:metadata:messages');
        $collection->add_database_table('criticalcoach_decisions', [
            'focus' => 'privacy:metadata:decisions:focus',
            'decision' => 'privacy:metadata:decisions:decision',
            'reason' => 'privacy:metadata:decisions:reason',
            'note' => 'privacy:metadata:decisions:note',
            'noteauthor' => 'privacy:metadata:decisions:noteauthor',
            'timecreated' => 'privacy:metadata:decisions:timecreated',
        ], 'privacy:metadata:decisions');
        $collection->add_database_table('criticalcoach_grades', [
            'userid' => 'privacy:metadata:grades:userid',
            'status' => 'privacy:metadata:grades:status',
            'aigrade' => 'privacy:metadata:grades:aigrade',
            'aifeedback' => 'privacy:metadata:grades:aifeedback',
            'aicriteria' => 'privacy:metadata:grades:aicriteria',
            'timeai' => 'privacy:metadata:grades:timeai',
            'finalgrade' => 'privacy:metadata:grades:finalgrade',
            'finalfeedback' => 'privacy:metadata:grades:finalfeedback',
            'reviewerid' => 'privacy:metadata:grades:reviewerid',
            'timereviewed' => 'privacy:metadata:grades:timereviewed',
        ], 'privacy:metadata:grades');
        $collection->add_database_table('criticalcoach_grade_log', [
            'userid' => 'privacy:metadata:gradelog:userid',
            'action' => 'privacy:metadata:gradelog:action',
            'aigrade' => 'privacy:metadata:gradelog:aigrade',
            'oldgrade' => 'privacy:metadata:gradelog:oldgrade',
            'newgrade' => 'privacy:metadata:gradelog:newgrade',
            'timecreated' => 'privacy:metadata:gradelog:timecreated',
        ], 'privacy:metadata:gradelog');
        $collection->add_subsystem_link('core_files', [], 'privacy:metadata:files');
        $collection->add_user_preference('mod_criticalcoach_autoread', 'privacy:metadata:preference:autoread');
        $collection->add_external_location_link('aiprovider', [
            'worktext' => 'privacy:metadata:aiprovider:worktext',
            'messages' => 'privacy:metadata:aiprovider:messages',
        ], 'privacy:metadata:aiprovider');
        $collection->add_external_location_link('browserspeech', [
            'audio' => 'privacy:metadata:browserspeech:audio',
        ], 'privacy:metadata:browserspeech');
        $collection->add_external_location_link('speechprovider', [
            'messages' => 'privacy:metadata:speechprovider:messages',
        ], 'privacy:metadata:speechprovider');
        return $collection;
    }

    #[\Override]
    public static function export_user_preferences(int $userid) {
        $value = get_user_preferences('mod_criticalcoach_autoread', null, $userid);
        if ($value !== null) {
            writer::export_user_preference(
                'mod_criticalcoach',
                'mod_criticalcoach_autoread',
                transform::yesno($value),
                get_string('privacy:metadata:preference:autoread', 'mod_criticalcoach')
            );
        }
    }

    #[\Override]
    public static function get_contexts_for_userid(int $userid): contextlist {
        $contextlist = new contextlist();
        $base = "SELECT ctx.id
                   FROM {context} ctx
                   JOIN {course_modules} cm ON cm.id = ctx.instanceid AND ctx.contextlevel = :level
                   JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                   JOIN {criticalcoach} c ON c.id = cm.instance ";
        $params = ['level' => CONTEXT_MODULE, 'modname' => 'criticalcoach', 'userid' => $userid];

        // As a participant.
        $contextlist->add_from_sql(
            $base . "JOIN {criticalcoach_attempts} a ON a.criticalcoachid = c.id WHERE a.userid = :userid",
            $params
        );
        // As the tutor who reviewed a grade.
        $contextlist->add_from_sql(
            $base . "JOIN {criticalcoach_grades} g ON g.criticalcoachid = c.id WHERE g.reviewerid = :userid",
            $params
        );
        $contextlist->add_from_sql(
            $base . "JOIN {criticalcoach_grades} g ON g.criticalcoachid = c.id
                     JOIN {criticalcoach_grade_log} l ON l.gradeid = g.id
                    WHERE l.userid = :userid",
            $params
        );
        return $contextlist;
    }

    #[\Override]
    public static function get_users_in_context(userlist $userlist) {
        $context = $userlist->get_context();
        if (!$context instanceof \context_module) {
            return;
        }
        $params = ['cmid' => $context->instanceid, 'modname' => 'criticalcoach'];
        $base = "FROM {course_modules} cm
                 JOIN {modules} m ON m.id = cm.module AND m.name = :modname
                 JOIN {criticalcoach} c ON c.id = cm.instance ";
        $userlist->add_from_sql(
            'userid',
            "SELECT a.userid $base JOIN {criticalcoach_attempts} a ON a.criticalcoachid = c.id WHERE cm.id = :cmid",
            $params
        );
        $userlist->add_from_sql(
            'reviewerid',
            "SELECT g.reviewerid $base JOIN {criticalcoach_grades} g ON g.criticalcoachid = c.id
              WHERE cm.id = :cmid AND g.reviewerid IS NOT NULL",
            $params
        );
        $userlist->add_from_sql(
            'userid',
            "SELECT l.userid $base JOIN {criticalcoach_grades} g ON g.criticalcoachid = c.id
               JOIN {criticalcoach_grade_log} l ON l.gradeid = g.id
              WHERE cm.id = :cmid",
            $params
        );
    }

    #[\Override]
    public static function export_user_data(approved_contextlist $contextlist) {
        global $DB;
        $user = $contextlist->get_user();
        foreach ($contextlist->get_contexts() as $context) {
            if (!$context instanceof \context_module) {
                continue;
            }
            $cm = get_coursemodule_from_id('criticalcoach', $context->instanceid);
            if (!$cm) {
                continue;
            }
            $data = helper::get_context_data($context, $user);
            writer::with_context($context)->export_data([], $data);
            helper::export_context_files($context, $user);

            $attemptrecords = $DB->get_records(
                'criticalcoach_attempts',
                ['criticalcoachid' => $cm->instance, 'userid' => $user->id],
                'attempt'
            );
            foreach ($attemptrecords as $attempt) {
                $path = [get_string('privacy:path:attempt', 'mod_criticalcoach', $attempt->attempt)];
                $messages = [];
                foreach ($DB->get_records('criticalcoach_messages', ['attemptid' => $attempt->id], 'id') as $message) {
                    $messages[] = [
                        'role' => $message->role,
                        'kind' => $message->kind,
                        'question' => $message->questionnumber,
                        'content' => $message->content,
                        'time' => transform::datetime($message->timecreated),
                    ];
                }
                $decisions = [];
                $records = $DB->get_records('criticalcoach_decisions', ['attemptid' => $attempt->id], 'questionnumber');
                foreach ($records as $decision) {
                    $decisions[] = [
                        'question' => $decision->questionnumber,
                        'focus' => $decision->focus,
                        'decision' => $decision->decision,
                        'reason' => $decision->reason,
                        'note' => $decision->note,
                        'time' => transform::datetime($decision->timecreated),
                    ];
                }
                $export = [
                    'status' => $attempt->status,
                    'work' => $attempt->worktext,
                    'started' => transform::datetime($attempt->timestarted),
                    'finished' => $attempt->timefinished ? transform::datetime($attempt->timefinished) : null,
                    'messages' => $messages,
                    'decisions' => $decisions,
                ];
                // A participant only gets what has been published: a proposal that waits for a tutor is not theirs yet.
                $grade = $DB->get_record('criticalcoach_grades', ['attemptid' => $attempt->id, 'status' => 'approved']);
                if ($grade) {
                    $export['grade'] = ['grade' => $grade->finalgrade, 'comment' => $grade->finalfeedback];
                }
                writer::with_context($context)->export_data($path, (object)$export);
                writer::with_context($context)->export_area_files($path, 'mod_criticalcoach', 'work', $attempt->id);
            }

            // What the user did as a tutor.
            $reviews = $DB->get_records_sql(
                "SELECT l.id, l.action, l.aigrade, l.oldgrade, l.newgrade, l.timecreated
                   FROM {criticalcoach_grade_log} l
                   JOIN {criticalcoach_grades} g ON g.id = l.gradeid
                  WHERE g.criticalcoachid = :instanceid AND l.userid = :userid
               ORDER BY l.id",
                ['instanceid' => $cm->instance, 'userid' => $user->id]
            );
            if ($reviews) {
                $rows = [];
                foreach ($reviews as $review) {
                    $rows[] = [
                        'action' => $review->action,
                        'aigrade' => $review->aigrade,
                        'previousgrade' => $review->oldgrade,
                        'newgrade' => $review->newgrade,
                        'time' => transform::datetime($review->timecreated),
                    ];
                }
                $path = [get_string('gradelog', 'mod_criticalcoach')];
                writer::with_context($context)->export_data($path, (object)['reviews' => $rows]);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_all_users_in_context(\context $context) {
        global $DB;
        if (!$context instanceof \context_module) {
            return;
        }
        $cm = get_coursemodule_from_id('criticalcoach', $context->instanceid);
        if (!$cm) {
            return;
        }
        $attemptids = $DB->get_fieldset_select('criticalcoach_attempts', 'id', 'criticalcoachid = ?', [$cm->instance]);
        attempts::delete($attemptids, $context);
    }

    #[\Override]
    public static function delete_data_for_user(approved_contextlist $contextlist) {
        foreach ($contextlist->get_contexts() as $context) {
            if ($context instanceof \context_module) {
                self::delete_users($context, [(int)$contextlist->get_user()->id]);
            }
        }
    }

    #[\Override]
    public static function delete_data_for_users(approved_userlist $userlist) {
        $context = $userlist->get_context();
        if ($context instanceof \context_module) {
            self::delete_users($context, array_map('intval', $userlist->get_userids()));
        }
    }

    /**
     * Deletes the data of some users in an activity.
     *
     * Their attempts go away with everything in them. Where they acted as
     * tutors, the grades of other people stay and only the reference to the
     * tutor is removed.
     *
     * @param \context_module $context Module context.
     * @param int[] $userids Users.
     */
    protected static function delete_users(\context_module $context, array $userids): void {
        global $CFG, $DB;
        $cm = get_coursemodule_from_id('criticalcoach', $context->instanceid);
        if (!$cm || empty($userids)) {
            return;
        }
        [$insql, $params] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED);
        $params['instanceid'] = $cm->instance;

        $attemptids = $DB->get_fieldset_select(
            'criticalcoach_attempts',
            'id',
            "criticalcoachid = :instanceid AND userid $insql",
            $params
        );
        attempts::delete($attemptids, $context);

        $select = "criticalcoachid = :instanceid AND reviewerid $insql";
        $DB->set_field_select('criticalcoach_grades', 'reviewerid', null, $select, $params);
        $gradeids = $DB->get_fieldset_select('criticalcoach_grades', 'id', 'criticalcoachid = ?', [$cm->instance]);
        if ($gradeids) {
            [$gradesql, $gradeparams] = $DB->get_in_or_equal($gradeids, SQL_PARAMS_NAMED, 'g');
            [$usersql, $userparams] = $DB->get_in_or_equal($userids, SQL_PARAMS_NAMED, 'u');
            $DB->delete_records_select(
                'criticalcoach_grade_log',
                "gradeid $gradesql AND userid $usersql",
                $gradeparams + $userparams
            );
        }

        require_once($CFG->dirroot . '/mod/criticalcoach/lib.php');
        $instance = $DB->get_record('criticalcoach', ['id' => $cm->instance]);
        if ($instance) {
            foreach ($userids as $userid) {
                criticalcoach_update_grades($instance, $userid);
            }
        }
    }
}
