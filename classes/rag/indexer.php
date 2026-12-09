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
 * Builds the knowledge base of an activity.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

/**
 * Reads the documents of an activity, splits them and stores the fragments
 * with their vectors. Every fragment belongs to exactly one activity.
 */
class indexer {
    /** @var string Indexing has been requested and has not finished. */
    public const STATUS_PENDING = 'pending';

    /** @var string The knowledge base is ready. */
    public const STATUS_READY = 'ready';

    /** @var string Indexing failed; indexerror says why. */
    public const STATUS_ERROR = 'error';

    /** @var string Name given to the rubric pasted in the settings. */
    public const RUBRIC_DOCUMENT = 'rubric';

    /**
     * Knowledge base files of an activity.
     *
     * @param int $contextid Module context id.
     * @return \stored_file[]
     */
    public static function files(int $contextid): array {
        $fs = get_file_storage();
        return array_values($fs->get_area_files($contextid, 'mod_criticalcoach', 'knowledge', 0, 'filename', false));
    }

    /**
     * Hash of everything that is indexed, to know when it changes.
     *
     * @param \stdClass $instance Activity record.
     * @param int $contextid Module context id.
     * @return string
     */
    public static function source_hash(\stdClass $instance, int $contextid): string {
        $parts = [(string)($instance->rubrictext ?? '')];
        foreach (self::files($contextid) as $file) {
            $parts[] = $file->get_filename() . ':' . $file->get_contenthash();
        }
        return sha1(implode('|', $parts));
    }

    /**
     * Marks the knowledge base as pending and queues the task that builds it.
     *
     * @param int $instanceid Activity id.
     */
    public static function queue(int $instanceid): void {
        global $DB;
        $DB->update_record('criticalcoach', (object)[
            'id' => $instanceid,
            'indexstatus' => self::STATUS_PENDING,
            'indexerror' => null,
        ]);
        $task = new \mod_criticalcoach\task\index_knowledge();
        $task->set_custom_data(['instanceid' => $instanceid]);
        \core\task\manager::queue_adhoc_task($task, true);
    }

    /**
     * Queues the indexing when the documents or the rubric have changed.
     *
     * @param \stdClass $instance Activity record, as stored.
     * @param int $contextid Module context id.
     */
    public static function queue_if_changed(\stdClass $instance, int $contextid): void {
        if (self::source_hash($instance, $contextid) !== (string)($instance->indexhash ?? '')) {
            self::queue((int)$instance->id);
        }
    }

    /**
     * Builds the knowledge base of an activity, replacing the previous one.
     *
     * @param int $instanceid Activity id.
     * @return bool True when the knowledge base is ready.
     */
    public static function index(int $instanceid): bool {
        global $DB;
        $instance = $DB->get_record('criticalcoach', ['id' => $instanceid]);
        if (!$instance) {
            return false;
        }
        $cm = get_coursemodule_from_instance('criticalcoach', $instanceid);
        if (!$cm) {
            return false;
        }
        $context = \context_module::instance($cm->id);
        $hash = self::source_hash($instance, $context->id);
        $config = get_config('mod_criticalcoach');
        $size = (int)($config->chunksize ?? chunker::DEFAULT_SIZE);
        $overlap = (int)($config->chunkoverlap ?? chunker::DEFAULT_OVERLAP);

        $rows = [];
        $unreadable = [];
        foreach (self::files($context->id) as $file) {
            $text = extractor::from_file($file);
            if (extractor::is_unreadable($text)) {
                $unreadable[] = $file->get_filename();
                continue;
            }
            foreach (chunker::chunk($text, $size, $overlap) as $position => $chunk) {
                $rows[] = ['document' => $file->get_filename(), 'position' => $position, 'content' => $chunk];
            }
        }
        $rubric = trim((string)$instance->rubrictext);
        if ($rubric !== '') {
            foreach (chunker::chunk($rubric, $size, $overlap) as $position => $chunk) {
                $rows[] = ['document' => self::RUBRIC_DOCUMENT, 'position' => $position, 'content' => $chunk];
            }
        }

        if (empty($rows)) {
            $error = empty($unreadable)
                ? get_string('index_nodocuments', 'mod_criticalcoach')
                : get_string('index_unreadable', 'mod_criticalcoach', implode(', ', $unreadable));
            self::finish($instanceid, self::STATUS_ERROR, $error, $hash);
            $DB->delete_records('criticalcoach_chunks', ['criticalcoachid' => $instanceid]);
            return false;
        }

        // Vectors are optional: without an embeddings provider retrieval is lexical.
        $vectors = null;
        $model = '';
        $embedder = embeddings::instance();
        if ($embedder !== null) {
            $vectors = $embedder->embed(array_column($rows, 'content'));
            if ($vectors === null) {
                self::finish($instanceid, self::STATUS_ERROR, get_string('index_embedfailed', 'mod_criticalcoach'), null);
                return false;
            }
            $model = $embedder->model();
        }

        $now = time();
        $records = [];
        foreach ($rows as $index => $row) {
            $records[] = (object)[
                'criticalcoachid' => $instanceid,
                'document' => \core_text::substr($row['document'], 0, 255),
                'position' => $row['position'],
                'content' => $row['content'],
                'embedding' => $vectors !== null ? vector_codec::encode($vectors[$index]) : null,
                'embeddingmodel' => $vectors !== null ? $model : null,
                'timecreated' => $now,
            ];
        }
        $transaction = $DB->start_delegated_transaction();
        $DB->delete_records('criticalcoach_chunks', ['criticalcoachid' => $instanceid]);
        $DB->insert_records('criticalcoach_chunks', $records);
        $transaction->allow_commit();

        // Files that could not be read do not stop the rest, but the teacher is told.
        $warning = empty($unreadable) ? null : get_string('index_unreadable', 'mod_criticalcoach', implode(', ', $unreadable));
        self::finish($instanceid, self::STATUS_READY, $warning, $hash);
        return true;
    }

    /**
     * Stores the result of an indexing run.
     *
     * @param int $instanceid Activity id.
     * @param string $status One of the STATUS constants.
     * @param string|null $message Error or warning for the teacher.
     * @param string|null $hash Hash of the indexed sources, or null to keep the stored one.
     */
    protected static function finish(int $instanceid, string $status, ?string $message, ?string $hash): void {
        global $DB;
        $record = (object)[
            'id' => $instanceid,
            'indexstatus' => $status,
            'indexerror' => $message,
            'timeindexed' => time(),
        ];
        if ($hash !== null) {
            $record->indexhash = $hash;
        }
        $DB->update_record('criticalcoach', $record);
    }

    /**
     * Deletes the knowledge base of an activity.
     *
     * @param int $instanceid Activity id.
     */
    public static function delete(int $instanceid): void {
        global $DB;
        $DB->delete_records('criticalcoach_chunks', ['criticalcoachid' => $instanceid]);
    }
}
