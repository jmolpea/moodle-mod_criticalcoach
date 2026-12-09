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
 * Splits a document into overlapping fragments.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from block_openaiagent)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

/**
 * Cuts text on paragraph boundaries into fragments of a bounded size. Each
 * fragment starts with the tail of the previous one, so a sentence cut at the
 * boundary can still be retrieved.
 */
class chunker {
    /** @var int Default size of a fragment, in characters. */
    public const DEFAULT_SIZE = 1500;

    /** @var int Default overlap between fragments, in characters. */
    public const DEFAULT_OVERLAP = 200;

    /**
     * Splits a text.
     *
     * @param string $text Document text.
     * @param int $size Maximum characters per fragment.
     * @param int $overlap Characters repeated from the previous fragment.
     * @return string[] Fragments in document order.
     */
    public static function chunk(string $text, int $size = self::DEFAULT_SIZE, int $overlap = self::DEFAULT_OVERLAP): array {
        $size = max(200, $size);
        $overlap = max(0, min($overlap, (int)floor($size / 2)));
        $text = trim(preg_replace("/\r\n?/", "\n", $text) ?? '');
        if ($text === '') {
            return [];
        }

        $chunks = [];
        $current = '';
        foreach (preg_split("/\n{2,}/u", $text) ?: [] as $paragraph) {
            $paragraph = trim($paragraph);
            if ($paragraph === '') {
                continue;
            }
            // A paragraph longer than a fragment is cut on its own.
            while (\core_text::strlen($paragraph) > $size) {
                if ($current !== '') {
                    $chunks[] = $current;
                    $current = '';
                }
                $chunks[] = \core_text::substr($paragraph, 0, $size);
                $paragraph = \core_text::substr($paragraph, $size - $overlap);
            }
            $candidate = $current === '' ? $paragraph : $current . "\n\n" . $paragraph;
            if (\core_text::strlen($candidate) > $size) {
                $chunks[] = $current;
                $tail = $overlap > 0 ? \core_text::substr($current, -$overlap) : '';
                $current = trim($tail . "\n\n" . $paragraph);
                if (\core_text::strlen($current) > $size) {
                    $current = $paragraph;
                }
            } else {
                $current = $candidate;
            }
        }
        if (trim($current) !== '') {
            $chunks[] = $current;
        }
        return array_values(array_map('trim', $chunks));
    }
}
