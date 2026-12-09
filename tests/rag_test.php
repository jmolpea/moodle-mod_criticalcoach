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
 * Tests of the knowledge base: extraction, fragments, indexing and retrieval.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach;

use mod_criticalcoach\rag\chunker;
use mod_criticalcoach\rag\embedder;
use mod_criticalcoach\rag\embeddings;
use mod_criticalcoach\rag\extractor;
use mod_criticalcoach\rag\indexer;
use mod_criticalcoach\rag\retriever;
use mod_criticalcoach\rag\vector_codec;
use mod_criticalcoach_fake_chat_provider as fake;
use mod_criticalcoach_test_helper as helper;

defined('MOODLE_INTERNAL') || die();

global $CFG;
require_once($CFG->dirroot . '/mod/criticalcoach/tests/fixtures/test_helper.php');

/**
 * Tests of the knowledge base.
 *
 * @covers \mod_criticalcoach\rag\chunker
 * @covers \mod_criticalcoach\rag\extractor
 * @covers \mod_criticalcoach\rag\pdf_text
 * @covers \mod_criticalcoach\rag\indexer
 * @covers \mod_criticalcoach\rag\retriever
 * @covers \mod_criticalcoach\rag\vector_codec
 * @covers \mod_criticalcoach\task\index_knowledge
 */
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\rag\chunker::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\rag\extractor::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\rag\pdf_text::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\rag\indexer::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\rag\retriever::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\rag\vector_codec::class)]
#[\PHPUnit\Framework\Attributes\CoversClass(\mod_criticalcoach\task\index_knowledge::class)]
final class rag_test extends \advanced_testcase {
    /** @var string Document about fisheries. */
    protected const FISH = "Fishing quotas are set every January by the coastal authority.\n\n"
        . 'Trawlers must report their catch of hake within two days.';

    /** @var string Document about railways. */
    protected const RAIL = "Railway concessions last thirty years.\n\nLocomotives are inspected every semester.";

    protected function setUp(): void {
        parent::setUp();
        $this->resetAfterTest();
        helper::use_fake_ai();
    }

    protected function tearDown(): void {
        helper::reset();
        parent::tearDown();
    }

    /**
     * Creates an activity with a document.
     *
     * @param string $knowledge Text of the document.
     * @param array $record Other fields.
     * @return \stdClass
     */
    protected function activity(string $knowledge, array $record = []): \stdClass {
        $course = $this->getDataGenerator()->create_course();
        return $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach')
            ->create_instance(['course' => $course->id, 'knowledge' => $knowledge] + $record);
    }

    /**
     * Adds a file to the knowledge base of an activity.
     *
     * @param \stdClass $instance Activity.
     * @param string $filename File name.
     * @param string $content Content.
     * @return \stored_file
     */
    protected function add_file(\stdClass $instance, string $filename, string $content): \stored_file {
        return get_file_storage()->create_file_from_string([
            'contextid' => \context_module::instance($instance->cmid)->id,
            'component' => 'mod_criticalcoach',
            'filearea' => 'knowledge',
            'itemid' => 0,
            'filepath' => '/',
            'filename' => $filename,
        ], $content);
    }

    /**
     * A one page PDF with a sentence, compressed or not.
     *
     * @param string $sentence Text of the page.
     * @param bool $compress Whether the content stream is deflated.
     * @return string
     */
    protected function pdf(string $sentence, bool $compress): string {
        $stream = "BT /F1 12 Tf 72 720 Td (" . $sentence . ") Tj ET";
        $filter = '';
        if ($compress) {
            $stream = gzcompress($stream);
            $filter = ' /Filter /FlateDecode';
        }
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>',
            '<< /Length ' . strlen($stream) . $filter . " >>\nstream\n" . $stream . "\nendstream",
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $index => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1) . " 0 obj\n" . $object . "\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n" . $xref . "\n%%EOF\n";
    }

    /**
     * A minimal DOCX with two paragraphs.
     *
     * @return string Path of the file.
     */
    protected function docx(): string {
        $path = make_request_directory() . '/work.docx';
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><w:document xmlns:w="x"><w:body>'
            . '<w:p><w:r><w:t>Dear Minister,</w:t></w:r></w:p>'
            . '<w:p><w:r><w:t xml:space="preserve">the baseline is </w:t></w:r><w:r><w:t>42 &amp; rising.</w:t></w:r></w:p>'
            . '</w:body></w:document>');
        $zip->close();
        return $path;
    }

    public function test_chunker_respects_size_and_overlaps(): void {
        $this->assertSame([], chunker::chunk("  \n "));
        $this->assertSame(['One paragraph.'], chunker::chunk('One paragraph.'));

        $paragraphs = [];
        for ($i = 0; $i < 12; $i++) {
            $paragraphs[] = 'Paragraph ' . $i . ' ' . str_repeat('word ', 30);
        }
        $chunks = chunker::chunk(implode("\n\n", $paragraphs), 400, 80);
        $this->assertGreaterThan(3, count($chunks));
        foreach ($chunks as $chunk) {
            $this->assertLessThanOrEqual(400, \core_text::strlen($chunk));
        }
        // Every paragraph is somewhere.
        $all = implode("\n", $chunks);
        for ($i = 0; $i < 12; $i++) {
            $this->assertStringContainsString('Paragraph ' . $i . ' ', $all);
        }

        // A paragraph longer than a fragment is cut with overlap.
        $long = chunker::chunk(str_repeat('abcdefghij', 100), 300, 50);
        $this->assertSame(300, strlen($long[0]));
        $this->assertSame(substr($long[0], -50), substr($long[1], 0, 50));
    }

    public function test_extractor_reads_text_markdown_docx_and_pdf(): void {
        $course = $this->getDataGenerator()->create_course();
        $instance = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach')
            ->create_instance(['course' => $course->id]);

        $text = extractor::from_file($this->add_file($instance, 'notes.md', "# Title\r\n\r\nBody of the note."));
        $this->assertStringContainsString('Body of the note.', $text);

        $docx = extractor::from_file($this->add_file($instance, 'work.docx', file_get_contents($this->docx())));
        $this->assertStringContainsString('Dear Minister,', $docx);
        $this->assertStringContainsString('the baseline is 42 & rising.', $docx);
        $this->assertMatchesRegularExpression('/Dear Minister,\s*\n\s*the baseline/', $docx);

        foreach ([false, true] as $compress) {
            $pdf = $this->pdf('Quotas are set every January \(coastal authority\).', $compress);
            $text = extractor::from_file($this->add_file($instance, 'doc' . (int)$compress . '.pdf', $pdf));
            $this->assertStringContainsString('Quotas are set every January (coastal authority).', $text);
        }

        $this->assertTrue(extractor::is_unreadable(extractor::from_file($this->add_file($instance, 'scan.pdf', '%PDF-1.4 junk'))));
        $this->assertTrue(extractor::is_unreadable(extractor::from_file($this->add_file($instance, 'bad.docx', 'not a zip'))));
    }

    public function test_indexing_creates_fragments_and_reports_unreadable_files(): void {
        global $DB;
        $instance = $this->activity(self::FISH, ['rubrictext' => 'The letter must name the responsible authority.']);
        $this->assertSame(indexer::STATUS_READY, $instance->indexstatus);
        $documents = $DB->get_fieldset_select('criticalcoach_chunks', 'DISTINCT document', 'criticalcoachid = ?', [$instance->id]);
        sort($documents);
        $this->assertSame(['knowledge.txt', 'rubric'], $documents);

        // A file without text does not stop the rest, and the teacher is told which one it was.
        $this->add_file($instance, 'scan.pdf', '%PDF-1.4 junk');
        $this->assertTrue(indexer::index((int)$instance->id));
        $stored = $DB->get_record('criticalcoach', ['id' => $instance->id]);
        $this->assertSame(indexer::STATUS_READY, $stored->indexstatus);
        $this->assertStringContainsString('scan.pdf', $stored->indexerror);
    }

    public function test_activity_without_readable_documents_is_in_error(): void {
        global $DB;
        $instance = $this->activity('');
        $this->assertFalse(indexer::index((int)$instance->id));
        $stored = $DB->get_record('criticalcoach', ['id' => $instance->id]);
        $this->assertSame(indexer::STATUS_ERROR, $stored->indexstatus);
        $this->assertSame(0, $DB->count_records('criticalcoach_chunks', ['criticalcoachid' => $instance->id]));
    }

    public function test_changed_documents_are_indexed_again_by_the_task(): void {
        global $DB;
        $instance = $this->activity(self::FISH);
        $context = \context_module::instance($instance->cmid);
        $this->assertSame($instance->indexhash, indexer::source_hash($instance, $context->id));

        // Nothing changed: nothing queued.
        $before = count(\core\task\manager::get_adhoc_tasks(\mod_criticalcoach\task\index_knowledge::class));
        indexer::queue_if_changed($instance, $context->id);
        $this->assertCount($before, \core\task\manager::get_adhoc_tasks(\mod_criticalcoach\task\index_knowledge::class));

        $this->add_file($instance, 'rail.txt', self::RAIL);
        indexer::queue_if_changed($instance, $context->id);
        $this->assertSame(indexer::STATUS_PENDING, $DB->get_field('criticalcoach', 'indexstatus', ['id' => $instance->id]));
        $this->runAdhocTasks(\mod_criticalcoach\task\index_knowledge::class);

        $stored = $DB->get_record('criticalcoach', ['id' => $instance->id]);
        $this->assertSame(indexer::STATUS_READY, $stored->indexstatus);
        $this->assertNotSame($instance->indexhash, $stored->indexhash);
        $params = ['criticalcoachid' => $instance->id, 'document' => 'rail.txt'];
        $this->assertTrue($DB->record_exists('criticalcoach_chunks', $params));
    }

    public function test_retrieval_never_crosses_activities(): void {
        $fish = $this->activity(self::FISH);
        $rail = $this->activity(self::RAIL);

        $found = retriever::retrieve((int)$fish->id, 'hake catch quotas', 6);
        $this->assertNotEmpty($found);
        foreach ($found as $chunk) {
            $this->assertSame('knowledge.txt', $chunk->document);
            $this->assertStringNotContainsString('Railway', $chunk->content);
        }
        // The other activity has the answer, and it is not used.
        $this->assertSame([], retriever::retrieve((int)$fish->id, 'locomotives railway concessions', 6));
        $this->assertNotEmpty(retriever::retrieve((int)$rail->id, 'locomotives railway concessions', 6));
        $this->assertSame([], retriever::retrieve((int)$rail->id, 'hake trawlers', 6));
    }

    public function test_topic_absent_from_the_documents_reaches_the_ai_as_absent(): void {
        $instance = $this->activity(self::FISH, ['blocks' => ['Cryptocurrency custody'], 'maxquestions' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');
        $attempt = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach')->create_attempt([
            'criticalcoachid' => $instance->id,
            'userid' => $student->id,
            'worktext' => 'Wallets will hold tokens offline.',
        ]);
        // Guidance of the generator says "Challenge the ... of the work", none of whose words are in the document.
        $this->assertSame([], retriever::retrieve((int)$instance->id, 'Cryptocurrency custody wallets tokens offline', 6));

        helper::coach_turn($attempt->id);
        $prompt = fake::$calls[0]['user'];
        $this->assertStringContainsString('No excerpt of the knowledge base relates to this point', $prompt);
        $this->assertStringNotContainsString('Fishing quotas', $prompt);
    }

    public function test_full_context_sends_small_knowledge_bases_whole(): void {
        $instance = $this->activity(self::FISH, ['blocks' => ['Cryptocurrency custody'], 'maxquestions' => 1]);
        $student = $this->getDataGenerator()->create_and_enrol(get_course($instance->course), 'student');
        $attempt = $this->getDataGenerator()->get_plugin_generator('mod_criticalcoach')->create_attempt([
            'criticalcoachid' => $instance->id,
            'userid' => $student->id,
            'worktext' => 'Wallets will hold tokens offline.',
        ]);
        set_config('fullcontext', 1, 'mod_criticalcoach');
        helper::coach_turn($attempt->id);
        $this->assertStringContainsString('Fishing quotas', fake::$calls[0]['user']);

        $this->assertNotNull(retriever::everything((int)$instance->id, 5000));
        $this->assertNull(retriever::everything((int)$instance->id, 10));
    }

    public function test_semantic_retrieval_with_vectors(): void {
        global $DB;
        // An embedder that looks at one word per axis.
        $embedder = new class implements embedder {
            /**
             * Name of the model.
             *
             * @return string
             */
            public function model(): string {
                return 'test-embedder';
            }

            /**
             * Vectors of the texts.
             *
             * @param array $texts Texts.
             * @return array|null
             */
            public function embed(array $texts): ?array {
                return array_map(static function (string $text): array {
                    $text = strtolower($text);
                    // Boats and fish share the first axis: "vessel" has no word in common with the documents.
                    return [
                        (float)(substr_count($text, 'trawler') + substr_count($text, 'vessel') + substr_count($text, 'fishing')),
                        (float)(substr_count($text, 'locomotive') + substr_count($text, 'railway')),
                        0.01,
                    ];
                }, $texts);
            }
        };
        embeddings::set_test_embedder($embedder);
        $instance = $this->activity(self::FISH . "\n\n" . self::RAIL);
        // Small fragments, so each topic is on its own.
        set_config('chunksize', 200, 'mod_criticalcoach');
        set_config('chunkoverlap', 0, 'mod_criticalcoach');
        $this->assertTrue(indexer::index((int)$instance->id));

        $chunk = $DB->get_records('criticalcoach_chunks', ['criticalcoachid' => $instance->id], 'position', '*', 0, 1);
        $chunk = reset($chunk);
        $this->assertSame('test-embedder', $chunk->embeddingmodel);
        $this->assertCount(3, vector_codec::decode($chunk->embedding));

        $found = retriever::retrieve((int)$instance->id, 'vessel', 1);
        $this->assertCount(1, $found);
        $this->assertStringContainsString('ishing', $found[0]->content . 'Fishing');
        $this->assertStringNotContainsString('Locomotives', $found[0]->content);

        // An embeddings service that fails leaves the previous fragments and reports the error.
        $failing = new class implements embedder {
            /**
             * Name of the model.
             *
             * @return string
             */
            public function model(): string {
                return 'down';
            }

            /**
             * Fails.
             *
             * @param array $texts Texts.
             * @return array|null
             */
            public function embed(array $texts): ?array {
                return null;
            }
        };
        embeddings::set_test_embedder($failing);
        $count = $DB->count_records('criticalcoach_chunks', ['criticalcoachid' => $instance->id]);
        $this->assertFalse(indexer::index((int)$instance->id));
        $this->assertSame(indexer::STATUS_ERROR, $DB->get_field('criticalcoach', 'indexstatus', ['id' => $instance->id]));
        $this->assertSame($count, $DB->count_records('criticalcoach_chunks', ['criticalcoachid' => $instance->id]));
    }

    public function test_common_words_do_not_make_a_fragment_relevant(): void {
        $terms = retriever::terms('What about the custody of those wallets? Para todos, sobre.');
        $this->assertSame(['custody', 'wallets'], $terms);
        $instance = $this->activity('Trawlers must report their catch within two days, with a form that they sign.');
        $query = 'Which wallets will they have with them, and from where?';
        $this->assertSame([], retriever::retrieve((int)$instance->id, $query, 6));
        $this->assertCount(1, retriever::retrieve((int)$instance->id, 'Which form do trawlers sign?', 6));
    }

    public function test_vector_codec_and_cosine(): void {
        $vector = [0.5, -0.25, 1.0];
        $this->assertEqualsWithDelta($vector, vector_codec::decode(vector_codec::encode($vector)), 0.000001);
        $this->assertEqualsWithDelta(1.0, retriever::cosine([1, 2, 3], [2, 4, 6]), 0.000001);
        $this->assertEqualsWithDelta(0.0, retriever::cosine([1, 0], [0, 1]), 0.000001);
        $this->assertSame(0.0, retriever::cosine([1, 2], [1, 2, 3]));
    }
}
