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
 * Data generator of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Creates activities, with their blocks and an indexed knowledge base, and attempts.
 */
class mod_criticalcoach_generator extends testing_module_generator {
    /**
     * Creates an activity.
     *
     * Besides the fields of the activity, the record accepts:
     *  - blocks: list of focus names, or one string with the names separated by semicolons;
     *  - knowledge: text of a document of the knowledge base, indexed at once. Pass an empty
     *    string to leave the knowledge base empty.
     *
     * @param array|stdClass|null $record Fields of the activity.
     * @param array|null $options Options of the course module.
     * @return stdClass Activity record, with cmid.
     */
    public function create_instance($record = null, ?array $options = null) {
        global $DB;
        $record = (array)$record + [
            'coachinstructions' => '',
            'questionorder' => 'teacher',
            'maxquestions' => 2,
            'rubrictext' => '',
            'langmode' => 'fixed',
            'fixedlang' => 'en',
            'disclaimer' => 'This is an AI assistant. You are responsible for every fact and decision in your work.',
            'worksource' => 'both',
            'importcmid' => 0,
            'closingmessage' => '',
            'nextcmid' => 0,
            'allowmic' => 1,
            'readaloud' => 1,
            'autoplay' => 0,
            'avataralt' => '',
            'maxattempts' => 0,
            'grade' => 0,
            'grademode' => 'aireview',
            'gradingcriteria' => '',
            'completionfinished' => 0,
            'blocks' => ['Evidence', 'Scope'],
            'knowledge' => 'The programme requires a baseline figure for every indicator. '
                . 'The government signs the commitments before the first disbursement.',
        ];
        $blocks = $record['blocks'];
        $knowledge = (string)$record['knowledge'];
        unset($record['blocks'], $record['knowledge']);
        if (is_string($blocks)) {
            $blocks = array_filter(array_map('trim', explode(';', $blocks)), 'strlen');
        }
        $record['blockfocus'] = array_values($blocks);
        $record['blockguidance'] = array_map(
            static fn($focus) => 'Challenge the ' . $focus . ' of the work.',
            $record['blockfocus']
        );

        $instance = parent::create_instance($record, (array)$options);

        if ($knowledge !== '') {
            $context = context_module::instance($instance->cmid);
            get_file_storage()->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'mod_criticalcoach',
                'filearea' => 'knowledge',
                'itemid' => 0,
                'filepath' => '/',
                'filename' => 'knowledge.txt',
            ], $knowledge);
            \mod_criticalcoach\rag\indexer::index((int)$instance->id);
        }
        $cmid = $instance->cmid;
        $instance = $DB->get_record('criticalcoach', ['id' => $instance->id], '*', MUST_EXIST);
        $instance->cmid = $cmid;
        return $instance;
    }

    /**
     * Starts an attempt.
     *
     * @param array $record criticalcoachid and userid; optionally worktext.
     * @return stdClass Attempt record.
     */
    public function create_attempt(array $record): stdClass {
        global $DB;
        $instance = $DB->get_record('criticalcoach', ['id' => $record['criticalcoachid']], '*', MUST_EXIST);
        $cm = get_coursemodule_from_instance('criticalcoach', $instance->id, $instance->course, false, MUST_EXIST);
        $work = $record['worktext'] ?? 'Our programme will reduce waiting times by 20 % in the first quarter.';
        return \mod_criticalcoach\local\attempts::start($instance, $cm, (int)$record['userid'], $work, 'text');
    }
}
