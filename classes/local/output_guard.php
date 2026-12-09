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
 * Checks what the AI writes before a participant sees it.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * Second line of defence for the rule that the coach never writes the work.
 *
 * The prompt tells the model what not to do; this class checks that it obeyed.
 * A turn that offers wording, a rewritten passage or a grade is discarded and
 * asked for again, and if the second try fails too a fixed question is used.
 */
class output_guard {
    /** @var int Words a quoted passage may have before it counts as proposed wording. */
    protected const MAX_NEW_QUOTE_WORDS = 8;

    /** @var string[] Phrases that introduce a rewrite or proposed wording, in English, Spanish and Portuguese. */
    protected const PATTERNS = [
        // English.
        '/\b(you (could|might|can|should) (write|say|phrase|word|rephrase|reword|put it)|try (writing|saying|rephrasing))\b/iu',
        '/\b(here(\'s| is) (a|an|my|the) (revised|rewritten|improved|corrected|suggested|better|possible|new) )/iu',
        '/\b(revised|rewritten|improved|corrected|suggested) (version|paragraph|sentence|text|wording|draft)\b/iu',
        '/\b(i (would|\'d) (write|rewrite|rephrase|suggest writing)|rewrite (it|this) as)\b/iu',
        '/\bconsider (writing|rephrasing|rewording)\b/iu',
        '/\b(for example,? you (could|might) (write|say)|something like:)/iu',
        // Spanish.
        '/\b(podr[ií]as|puedes|deber[ií]as|te sugiero|te propongo|prueba a) (escribir|redactar|poner|decir|reformular)\b/iu',
        '/\b(versi[oó]n|p[aá]rrafo|frase|texto|redacci[oó]n) (revisad|reescrit|mejorad|corregid|sugerid|propuest)[oa]\b/iu',
        '/\b(aqu[ií] (tienes|va)|te dejo) (una|un|la|el|mi) (versi[oó]n|propuesta|p[aá]rrafo|texto|redacci[oó]n)\b/iu',
        '/\b(yo (escribir[ií]a|pondr[ií]a|lo redactar[ií]a)|podr[ií]a quedar as[ií]|quedar[ií]a as[ií]:)/iu',
        // Portuguese.
        '/\b(voc[eê] (poderia|pode|deveria)|sugiro|proponho|tente) (escrever|redigir|colocar|dizer|reformular)\b/iu',
        '/\b(vers[aã]o|par[aá]grafo|frase|texto|reda[cç][aã]o) (revisad|reescrit|melhorad|corrigid|sugerid|propost)[oa]\b/iu',
        '/\b(aqui (est[aá]|vai)|segue) (uma|um|a|o|minha) (vers[aã]o|proposta|par[aá]grafo|texto|reda[cç][aã]o)\b/iu',
    ];

    /** @var string[] Words that reveal talk about grades during the conversation. */
    protected const GRADE_PATTERNS = [
        '/\b(your (grade|mark|score)|will be graded|points? (for|on) this|out of (10|100)\b)/iu',
        '/\b(tu (nota|calificaci[oó]n|puntuaci[oó]n)|ser[aá] (calificad|evaluad)[oa] con)\b/iu',
        '/\b(sua (nota|pontua[cç][aã]o)|ser[aá] avaliad[oa] com)\b/iu',
    ];

    /**
     * Tells whether a coach turn breaks the rules.
     *
     * @param string $text Text the AI wrote for the participant.
     * @param string $work Work of the participant.
     * @return bool True when the text must not be shown.
     */
    public static function violates(string $text, string $work): bool {
        foreach (array_merge(self::PATTERNS, self::GRADE_PATTERNS) as $pattern) {
            if (preg_match($pattern, $text)) {
                return true;
            }
        }
        return self::quotes_new_text($text, $work);
    }

    /**
     * Tells whether the text quotes a passage that is not in the work.
     *
     * Quoting the work to point at a claim is what a reviewer does. A long
     * quotation that the participant never wrote is proposed wording.
     *
     * @param string $text Text the AI wrote.
     * @param string $work Work of the participant.
     * @return bool
     */
    protected static function quotes_new_text(string $text, string $work): bool {
        if (!preg_match_all('/["“«]([^"”»]{20,})["”»]/u', $text, $matches)) {
            return false;
        }
        $haystack = self::squash($work);
        foreach ($matches[1] as $quote) {
            $words = preg_split('/\s+/u', trim($quote)) ?: [];
            if (count($words) <= self::MAX_NEW_QUOTE_WORDS) {
                continue;
            }
            if (strpos($haystack, self::squash($quote)) === false) {
                return true;
            }
        }
        return false;
    }

    /**
     * Lower-case text with single spaces and no punctuation at the ends, to compare quotations.
     *
     * @param string $text Text.
     * @return string
     */
    protected static function squash(string $text): string {
        $text = \core_text::strtolower(preg_replace('/\s+/u', ' ', $text) ?? '');
        return trim($text, " \t\n.,;:…");
    }

    /**
     * Trims a turn to a sensible length for a question or a reaction.
     *
     * @param string $text Text the AI wrote.
     * @param int $maxchars Most characters kept.
     * @return string
     */
    public static function tidy(string $text, int $maxchars = 1200): string {
        $text = trim(preg_replace('/\n{3,}/u', "\n\n", $text) ?? '');
        // Models sometimes repeat the heading the interface already shows.
        $text = preg_replace('/^(question|pregunta|pergunta)\s+\d+\s*(of|de)\s*\d+\s*[,.:\-–—]?\s*/iu', '', $text) ?? $text;
        if (\core_text::strlen($text) > $maxchars) {
            $text = rtrim(\core_text::substr($text, 0, $maxchars)) . '…';
        }
        return $text;
    }
}
