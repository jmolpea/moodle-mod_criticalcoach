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
 * Finds the fragments of a knowledge base that matter for a query.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from block_openaiagent)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

/**
 * Ranks the fragments of one activity against a query.
 *
 * With vectors, cosine similarity leads and a lexical score rewards fragments
 * that hold the literal terms of the query (acronyms and names, which
 * embeddings under-rank). Without vectors the ranking is lexical only.
 * A fragment of another activity can never be returned: every query filters by
 * the activity id.
 */
class retriever {
    /** @var float Weight of the lexical score next to the cosine. */
    protected const LEXICAL_WEIGHT = 0.25;

    /** @var float Lowest cosine a fragment needs to count as relevant. */
    protected const MIN_COSINE = 0.2;

    /**
     * @var string[] Words of four or more letters that say nothing about the topic, in English, Spanish and
     *               Portuguese, without accents. A fragment that only shares these with the query is not relevant.
     */
    protected const STOPWORDS = [
        'about', 'after', 'again', 'also', 'because', 'been', 'before', 'being', 'between', 'both', 'could', 'does',
        'doing', 'during', 'each', 'from', 'further', 'have', 'having', 'here', 'into', 'just', 'more', 'most', 'must',
        'only', 'other', 'over', 'same', 'shall', 'should', 'some', 'such', 'than', 'that', 'their', 'them', 'then',
        'there', 'these', 'they', 'this', 'those', 'through', 'under', 'until', 'very', 'were', 'what', 'when', 'where',
        'which', 'while', 'whom', 'will', 'with', 'within', 'without', 'would', 'your', 'yours',
        'algo', 'alguna', 'algunas', 'alguno', 'algunos', 'ante', 'antes', 'aquel', 'aquella', 'aqui', 'cada', 'como',
        'contra', 'cual', 'cuales', 'cuando', 'debe', 'deben', 'desde', 'donde', 'durante', 'ella', 'ellas', 'ellos',
        'entre', 'esas', 'esos', 'esta', 'estan', 'estas', 'este', 'esto', 'estos', 'hace', 'hacia', 'hasta', 'mucho',
        'muchos', 'nada', 'otra', 'otras', 'otro', 'otros', 'para', 'pero', 'poco', 'porque', 'puede', 'pueden',
        'segun', 'sido', 'siempre', 'sino', 'sobre', 'solo', 'tambien', 'tanto', 'tiene', 'tienen', 'toda', 'todas',
        'todo', 'todos', 'unas', 'unos',
        'ainda', 'alem', 'apenas', 'apos', 'aquela', 'aquele', 'aquilo', 'cada', 'cujo', 'dela', 'dele', 'deles',
        'depois', 'deve', 'devem', 'eles', 'elas', 'essa', 'essas', 'esse', 'esses', 'estao', 'isso', 'isto', 'mais',
        'mesmo', 'muito', 'muitos', 'nossa', 'nosso', 'numa', 'onde', 'outra', 'outras', 'outro', 'outros', 'pela',
        'pelas', 'pelo', 'pelos', 'pode', 'podem', 'porque', 'quais', 'qual', 'quando', 'seja', 'sejam', 'sempre',
        'seus', 'suas', 'tambem', 'tem', 'toda', 'todas', 'todo', 'todos', 'voce', 'voces',
    ];

    /**
     * The most relevant fragments of an activity for a query.
     *
     * @param int $instanceid Activity id.
     * @param string $query Text to search for.
     * @param int $limit Most fragments returned.
     * @return \stdClass[] Fragments (id, document, position, content, score), best first. Empty when
     *                     nothing in the knowledge base relates to the query.
     */
    public static function retrieve(int $instanceid, string $query, int $limit): array {
        global $DB;
        $limit = max(1, $limit);
        $rows = $DB->get_records(
            'criticalcoach_chunks',
            ['criticalcoachid' => $instanceid],
            'document, position',
            'id, document, position, content, embedding, embeddingmodel'
        );
        if (empty($rows) || trim($query) === '') {
            return [];
        }

        $lexical = self::lexical_scores($rows, $query);
        $semantic = self::semantic_scores($rows, $query);
        $scores = [];
        if ($semantic === null) {
            // Lexical only: a fragment with none of the terms is not relevant.
            foreach ($lexical as $id => $score) {
                if ($score > 0.0) {
                    $scores[$id] = $score;
                }
            }
        } else {
            $maxlexical = max(1.0E-9, max($lexical));
            foreach ($rows as $id => $row) {
                $lex = $lexical[$id] / $maxlexical;
                $cosine = $semantic[$id] ?? 0.0;
                if ($cosine >= self::MIN_COSINE || $lexical[$id] > 0.0) {
                    $scores[$id] = $cosine + self::LEXICAL_WEIGHT * $lex;
                }
            }
        }

        arsort($scores);
        $selected = [];
        foreach (array_slice(array_keys($scores), 0, $limit, true) as $id) {
            $row = $rows[$id];
            unset($row->embedding, $row->embeddingmodel);
            $row->score = $scores[$id];
            $selected[] = $row;
        }
        return $selected;
    }

    /**
     * The whole knowledge base of an activity, when it fits in the given size.
     *
     * @param int $instanceid Activity id.
     * @param int $maxchars Most characters accepted.
     * @return \stdClass[]|null Every fragment in document order, or null when it does not fit.
     */
    public static function everything(int $instanceid, int $maxchars): ?array {
        global $DB;
        $rows = $DB->get_records(
            'criticalcoach_chunks',
            ['criticalcoachid' => $instanceid],
            'document, position',
            'id, document, position, content'
        );
        $total = 0;
        foreach ($rows as $row) {
            $total += \core_text::strlen($row->content);
            if ($total > $maxchars) {
                return null;
            }
        }
        return array_values($rows);
    }

    /**
     * Cosine of every fragment with the query.
     *
     * @param \stdClass[] $rows Fragments by id.
     * @param string $query Query.
     * @return array|null Fragment id => cosine, or null when vectors cannot be used.
     */
    protected static function semantic_scores(array $rows, string $query): ?array {
        $embedder = embeddings::instance();
        if ($embedder === null) {
            return null;
        }
        $model = $embedder->model();
        $vectors = [];
        foreach ($rows as $id => $row) {
            if ((string)$row->embeddingmodel === $model && (string)$row->embedding !== '') {
                $vector = vector_codec::decode((string)$row->embedding);
                if ($vector !== null) {
                    $vectors[$id] = $vector;
                }
            }
        }
        if (empty($vectors)) {
            return null;
        }
        $result = $embedder->embed([$query]);
        if ($result === null || !isset($result[0])) {
            return null;
        }
        $scores = [];
        foreach ($vectors as $id => $vector) {
            $scores[$id] = self::cosine($result[0], $vector);
        }
        return $scores;
    }

    /**
     * Score of every fragment by the terms it shares with the query.
     *
     * @param \stdClass[] $rows Fragments by id.
     * @param string $query Query.
     * @return array Fragment id => score, zero when no term appears.
     */
    protected static function lexical_scores(array $rows, string $query): array {
        $terms = self::terms($query);
        $scores = [];
        foreach ($rows as $id => $row) {
            $content = self::fold($row->content);
            $score = 0.0;
            foreach ($terms as $term) {
                $count = preg_match_all('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '/u', $content);
                if ($count) {
                    // Each extra occurrence of the same term counts less.
                    $score += (1 + log((float)$count)) * \core_text::strlen($term);
                }
            }
            $scores[$id] = $score;
        }
        return $scores;
    }

    /**
     * The distinct terms of a query worth searching for.
     *
     * @param string $query Query.
     * @return string[] Lower-case terms of four or more characters, without accents or stop words; at most 60.
     */
    public static function terms(string $query): array {
        $terms = [];
        $stopwords = array_flip(self::STOPWORDS);
        foreach (preg_split('/[^\p{L}\p{N}]+/u', self::fold($query)) ?: [] as $part) {
            if (\core_text::strlen($part) >= 4 && !isset($terms[$part]) && !isset($stopwords[$part])) {
                $terms[$part] = true;
            }
        }
        // The longest terms tend to be the most specific ones.
        $terms = array_keys($terms);
        usort($terms, static fn(string $a, string $b): int => \core_text::strlen($b) <=> \core_text::strlen($a));
        return array_slice($terms, 0, 60);
    }

    /**
     * Lower-case text without accents, so "evaluación" matches "evaluacion".
     *
     * @param string $text Text.
     * @return string
     */
    protected static function fold(string $text): string {
        return \core_text::strtolower(\core_text::specialtoascii($text));
    }

    /**
     * Cosine similarity of two vectors.
     *
     * @param float[] $a First vector.
     * @param float[] $b Second vector.
     * @return float Between -1 and 1; 0 when the sizes differ.
     */
    public static function cosine(array $a, array $b): float {
        $count = count($a);
        if ($count === 0 || $count !== count($b)) {
            return 0.0;
        }
        $a = array_values($a);
        $b = array_values($b);
        $dot = 0.0;
        $norma = 0.0;
        $normb = 0.0;
        for ($i = 0; $i < $count; $i++) {
            $dot += $a[$i] * $b[$i];
            $norma += $a[$i] * $a[$i];
            $normb += $b[$i] * $b[$i];
        }
        if ($norma <= 0.0 || $normb <= 0.0) {
            return 0.0;
        }
        return $dot / (sqrt($norma) * sqrt($normb));
    }
}
