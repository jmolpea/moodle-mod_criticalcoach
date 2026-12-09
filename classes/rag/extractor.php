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
 * Text extraction from the documents the plugin accepts.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from block_openaiagent)
 * @copyright  2025 RSMAX Consulting (portions adapted from local_rsmaxtutor)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

/**
 * Turns a PDF, DOCX, TXT or MD file into plain text, in PHP and without
 * external programs or libraries.
 */
class extractor {
    /** @var string[] Extensions the plugin can read. */
    public const EXTENSIONS = ['pdf', 'docx', 'txt', 'md'];

    /** @var int Largest file read, in bytes. */
    public const MAX_BYTES = 26214400;

    /** @var int Largest document.xml read from a DOCX, in bytes. */
    protected const MAX_XML_BYTES = 52428800;

    /**
     * Extracts the text of a stored file.
     *
     * @param \stored_file $file File.
     * @return string Text, or an empty string when nothing readable was found.
     */
    public static function from_file(\stored_file $file): string {
        if ($file->get_filesize() > self::MAX_BYTES) {
            return '';
        }
        $extension = \core_text::strtolower(pathinfo($file->get_filename(), PATHINFO_EXTENSION));
        switch ($extension) {
            case 'pdf':
                return self::normalise(pdf_text::extract($file->get_content()));
            case 'docx':
                $path = $file->copy_content_to_temp('mod_criticalcoach');
                if ($path === false) {
                    return '';
                }
                try {
                    return self::normalise(self::docx($path));
                } finally {
                    @unlink($path);
                }
            case 'txt':
            case 'md':
                return self::normalise(self::plain($file->get_content()));
            default:
                return '';
        }
    }

    /**
     * Converts plain text to UTF-8.
     *
     * @param string $content File content.
     * @return string
     */
    public static function plain(string $content): string {
        if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
            $content = substr($content, 3);
        } else if (strncmp($content, "\xFF\xFE", 2) === 0) {
            return (string)mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16LE');
        } else if (strncmp($content, "\xFE\xFF", 2) === 0) {
            return (string)mb_convert_encoding(substr($content, 2), 'UTF-8', 'UTF-16BE');
        }
        if (!mb_check_encoding($content, 'UTF-8')) {
            $content = (string)mb_convert_encoding($content, 'UTF-8', 'Windows-1252');
        }
        return $content;
    }

    /**
     * Extracts the text of a DOCX file.
     *
     * A DOCX is a zip whose word/document.xml holds the paragraphs (w:p) and
     * their runs of text (w:t).
     *
     * @param string $path Path of the file.
     * @return string
     */
    public static function docx(string $path): string {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return '';
        }
        $stat = $zip->statName('word/document.xml');
        if ($stat === false || $stat['size'] > self::MAX_XML_BYTES) {
            $zip->close();
            return '';
        }
        $xml = (string)$zip->getFromName('word/document.xml');
        $zip->close();

        $paragraphs = [];
        foreach (preg_split('~</w:p>~', $xml) ?: [] as $paragraph) {
            // Tabs and line breaks are marked before the tags go, and restored afterwards.
            $paragraph = preg_replace('~<w:tab\b[^>]*/>~', "\x01", $paragraph) ?? '';
            $paragraph = preg_replace('~<w:(br|cr)\b[^>]*/>~', "\x02", $paragraph) ?? '';
            if (!preg_match_all('~<w:t(?:\s[^>]*)?>(.*?)</w:t>|([\x01\x02])~s', $paragraph, $matches, PREG_SET_ORDER)) {
                continue;
            }
            $text = '';
            foreach ($matches as $match) {
                $text .= isset($match[2]) && $match[2] !== '' ? $match[2] : $match[1];
            }
            $text = strtr(html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8'), ["\x01" => "\t", "\x02" => "\n"]);
            $text = trim($text);
            if ($text !== '') {
                $paragraphs[] = $text;
            }
        }
        return implode("\n\n", $paragraphs);
    }

    /**
     * Cleans extracted text: valid UTF-8, no control characters, tidy spaces.
     *
     * @param string $text Raw text.
     * @return string
     */
    public static function normalise(string $text): string {
        if ($text === '') {
            return '';
        }
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string)mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = preg_replace("/\r\n?/u", "\n", $text) ?? '';
        $text = str_replace("\xC2\xA0", ' ', $text);
        $text = preg_replace('/[\x{FEFF}\x{200B}-\x{200D}\x{2060}]/u', '', $text) ?? '';
        $ligatures = ["\u{FB00}" => 'ff', "\u{FB01}" => 'fi', "\u{FB02}" => 'fl', "\u{FB03}" => 'ffi', "\u{FB04}" => 'ffl'];
        $text = strtr($text, $ligatures);
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? '';
        $text = preg_replace('/[ \t]+/u', ' ', $text) ?? '';
        $text = preg_replace('/ ?\n ?/u', "\n", $text) ?? '';
        $text = preg_replace('/\n{3,}/u', "\n\n", $text) ?? '';
        return trim($text);
    }

    /**
     * Tells whether a text has too few letters and digits to be worth indexing.
     *
     * A scanned PDF, or one whose fonts cannot be decoded, gives next to nothing
     * or a run of symbols.
     *
     * @param string $text Extracted text.
     * @return bool
     */
    public static function is_unreadable(string $text): bool {
        $length = \core_text::strlen($text);
        if ($length < 20) {
            return true;
        }
        $letters = preg_match_all('/[\p{L}\p{N}]/u', $text);
        return $letters === false || $letters < 20 || ($letters / $length) < 0.5;
    }
}
