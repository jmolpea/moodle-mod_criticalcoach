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
 * Text extraction from PDF files in plain PHP.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from block_openaiagent)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

/**
 * Reads the text of a PDF without external programs or libraries.
 *
 * It follows the page tree, decodes the content streams of each page and maps
 * the character codes through the ToUnicode table of each font. It covers what
 * word processors and browsers export; scanned, encrypted or unusually encoded
 * files give no text, and the caller reports them as unreadable.
 */
class pdf_text {
    /** @var float Seconds a file may take. */
    protected const MAX_SECONDS = 25.0;

    /** @var int Largest decoded stream read, in bytes. */
    protected const MAX_STREAM = 8388608;

    /** @var int Most characters returned. */
    protected const MAX_TEXT = 2000000;

    /** @var array Objects of the file: number => ['dict' => string, 'stream' => string|null]. */
    protected array $objects = [];

    /** @var array Decoded ToUnicode tables by font object number. */
    protected array $cmaps = [];

    /** @var float Moment the work must stop. */
    protected float $deadline;

    /**
     * Extracts the text of a PDF.
     *
     * @param string $data Content of the file.
     * @return string Text with one blank line between pages, or an empty string.
     */
    public static function extract(string $data): string {
        if (strncmp(ltrim(substr($data, 0, 1024)), '%PDF', 4) !== 0 || preg_match('~/Encrypt\s+\d+\s+\d+\s+R~', $data)) {
            return '';
        }
        $reader = new self();
        $reader->deadline = microtime(true) + self::MAX_SECONDS;
        try {
            $reader->load_objects($data);
            $text = $reader->pages_text();
            if (trim($text) === '') {
                $text = $reader->all_streams_text();
            }
        } catch (\Throwable $e) {
            return '';
        }
        return \core_text::substr($text, 0, self::MAX_TEXT);
    }

    /**
     * Indexes every object of the file, including those packed in object streams.
     *
     * @param string $data Content of the file.
     */
    protected function load_objects(string $data): void {
        $length = strlen($data);
        $offset = 0;
        while (preg_match('~(\d+)\s+\d+\s+obj\b~', $data, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $number = (int)$match[1][0];
            $start = $match[0][1] + strlen($match[0][0]);
            $end = strpos($data, 'endobj', $start);
            $end = $end === false ? $length : $end;
            $streampos = $this->stream_start($data, $start, $end);
            $stream = null;
            if ($streampos !== null) {
                $dict = substr($data, $start, $streampos[0] - $start);
                $streamend = strpos($data, 'endstream', $streampos[1]);
                $streamend = $streamend === false ? $length : $streamend;
                $stream = substr($data, $streampos[1], $streamend - $streampos[1]);
                // The object ends after its stream: binary data may hold "endobj" by chance.
                $after = strpos($data, 'endobj', $streamend);
                $end = $after === false ? $streamend : $after;
            } else {
                $dict = substr($data, $start, $end - $start);
            }
            $this->objects[$number] = ['dict' => $dict, 'stream' => $stream];
            $offset = $end + 6;
            if ($offset >= $length || microtime(true) > $this->deadline) {
                break;
            }
        }

        // Objects packed inside object streams (PDF 1.5 and later).
        foreach ($this->objects as $object) {
            if ($object['stream'] === null || !preg_match('~/Type\s*/ObjStm~', $object['dict'])) {
                continue;
            }
            if (!preg_match('~/N\s+(\d+)~', $object['dict'], $n) || !preg_match('~/First\s+(\d+)~', $object['dict'], $first)) {
                continue;
            }
            $content = $this->decode_stream($object);
            if ($content === '') {
                continue;
            }
            $header = preg_split('/\s+/', trim(substr($content, 0, (int)$first[1]))) ?: [];
            $count = min((int)$n[1], intdiv(count($header), 2));
            for ($i = 0; $i < $count; $i++) {
                $from = (int)$first[1] + (int)$header[$i * 2 + 1];
                $to = $i + 1 < $count ? (int)$first[1] + (int)$header[($i + 1) * 2 + 1] : strlen($content);
                $number = (int)$header[$i * 2];
                if (!isset($this->objects[$number])) {
                    $this->objects[$number] = ['dict' => substr($content, $from, max(0, $to - $from)), 'stream' => null];
                }
            }
        }
    }

    /**
     * Finds where the stream of an object starts.
     *
     * @param string $data Content of the file.
     * @param int $start Start of the object body.
     * @param int $end End of the object body.
     * @return int[]|null [position of the keyword, position of the first byte], or null without a stream.
     */
    protected function stream_start(string $data, int $start, int $end): ?array {
        $pos = strpos($data, 'stream', $start);
        while ($pos !== false && $pos < $end) {
            $next = substr($data, $pos + 6, 2);
            // The keyword is "stream" followed by a line end, not the tail of "endstream".
            if (($next[0] ?? '') === "\n" || $next === "\r\n" || ($next[0] ?? '') === "\r") {
                if (substr($data, $pos - 3, 3) !== 'end') {
                    $skip = $next === "\r\n" ? 2 : 1;
                    return [$pos, $pos + 6 + $skip];
                }
            }
            $pos = strpos($data, 'stream', $pos + 6);
        }
        return null;
    }

    /**
     * Decodes the stream of an object with the filters of its dictionary.
     *
     * @param array $object Object.
     * @return string Decoded bytes, or an empty string when a filter is not supported.
     */
    protected function decode_stream(array $object): string {
        $data = (string)$object['stream'];
        $dict = $object['dict'];
        $filters = [];
        if (preg_match('~/Filter\s*(\[[^\]]*\]|/[A-Za-z0-9]+)~', $dict, $match)) {
            preg_match_all('~/([A-Za-z0-9]+)~', $match[1], $names);
            $filters = $names[1];
        }
        foreach ($filters as $filter) {
            if ($filter === 'FlateDecode' || $filter === 'Fl') {
                $out = @gzuncompress($data);
                if ($out === false) {
                    $out = @gzinflate($data);
                }
                if ($out === false) {
                    // A truncated or oddly terminated stream may still inflate without its header.
                    $out = @gzinflate(substr($data, 2));
                }
                if ($out === false || strlen($out) > self::MAX_STREAM) {
                    return '';
                }
                $data = $out;
                if (preg_match('~/Predictor\s+(\d+)~', $dict, $p) && (int)$p[1] >= 10) {
                    $columns = preg_match('~/Columns\s+(\d+)~', $dict, $c) ? (int)$c[1] : 1;
                    $data = $this->png_unpredict($data, $columns);
                }
            } else if ($filter === 'ASCIIHexDecode' || $filter === 'AHx') {
                $hex = rtrim(preg_replace('/\s+/', '', $data) ?? '', '>');
                $data = (string)@hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex);
            } else if ($filter === 'ASCII85Decode' || $filter === 'A85') {
                $data = $this->ascii85($data);
            } else {
                return '';
            }
        }
        return $data;
    }

    /**
     * Decodes ASCII85 data.
     *
     * @param string $data Encoded data.
     * @return string
     */
    protected function ascii85(string $data): string {
        $data = preg_replace('/\s+/', '', $data) ?? '';
        $data = preg_replace('/^<~|~>$/', '', $data) ?? '';
        $out = '';
        $group = [];
        $length = strlen($data);
        for ($i = 0; $i < $length; $i++) {
            $char = $data[$i];
            if ($char === 'z' && empty($group)) {
                $out .= "\0\0\0\0";
                continue;
            }
            if ($char < '!' || $char > 'u') {
                continue;
            }
            $group[] = ord($char) - 33;
            if (count($group) === 5) {
                $value = 0;
                foreach ($group as $digit) {
                    $value = $value * 85 + $digit;
                }
                $out .= pack('N', $value & 0xFFFFFFFF);
                $group = [];
            }
        }
        $count = count($group);
        if ($count > 1) {
            $group = array_pad($group, 5, 84);
            $value = 0;
            foreach ($group as $digit) {
                $value = $value * 85 + $digit;
            }
            $out .= substr(pack('N', $value & 0xFFFFFFFF), 0, $count - 1);
        }
        return $out;
    }

    /**
     * Undoes the PNG predictor applied before compression.
     *
     * @param string $data Predicted bytes.
     * @param int $columns Bytes per row.
     * @return string
     */
    protected function png_unpredict(string $data, int $columns): string {
        $out = '';
        $previous = array_fill(0, $columns, 0);
        $length = strlen($data);
        for ($pos = 0; $pos + $columns < $length; $pos += $columns + 1) {
            $filter = ord($data[$pos]);
            $row = array_values(unpack('C*', substr($data, $pos + 1, $columns)));
            for ($i = 0; $i < $columns; $i++) {
                $left = $i > 0 ? $row[$i - 1] : 0;
                $up = $previous[$i];
                $upleft = $i > 0 ? $previous[$i - 1] : 0;
                if ($filter === 1) {
                    $row[$i] = ($row[$i] + $left) & 0xFF;
                } else if ($filter === 2) {
                    $row[$i] = ($row[$i] + $up) & 0xFF;
                } else if ($filter === 3) {
                    $row[$i] = ($row[$i] + intdiv($left + $up, 2)) & 0xFF;
                } else if ($filter === 4) {
                    $estimate = $left + $up - $upleft;
                    $pa = abs($estimate - $left);
                    $pb = abs($estimate - $up);
                    $pc = abs($estimate - $upleft);
                    $paeth = ($pa <= $pb && $pa <= $pc) ? $left : ($pb <= $pc ? $up : $upleft);
                    $row[$i] = ($row[$i] + $paeth) & 0xFF;
                }
            }
            $out .= pack('C*', ...$row);
            $previous = $row;
        }
        return $out;
    }

    /**
     * Text of every page, following the page tree.
     *
     * @return string
     */
    protected function pages_text(): string {
        $root = null;
        foreach ($this->objects as $object) {
            $iscatalog = preg_match('~/Type\s*/Catalog\b~', $object['dict']);
            if ($iscatalog && preg_match('~/Pages\s+(\d+)\s+\d+\s+R~', $object['dict'], $m)) {
                $root = (int)$m[1];
                break;
            }
        }
        if ($root === null) {
            return '';
        }
        $pages = [];
        $this->collect_pages($root, [], $pages, 0);

        $texts = [];
        $total = 0;
        foreach ($pages as $page) {
            if (microtime(true) > $this->deadline || $total > self::MAX_TEXT) {
                break;
            }
            $fonts = $this->page_fonts($page);
            $text = '';
            foreach ($this->page_contents($page['dict']) as $number) {
                if (isset($this->objects[$number]) && $this->objects[$number]['stream'] !== null) {
                    $text .= $this->content_text($this->decode_stream($this->objects[$number]), $fonts) . "\n";
                }
            }
            $text = trim($text);
            if ($text !== '') {
                $texts[] = $text;
                $total += strlen($text);
            }
        }
        return implode("\n\n", $texts);
    }

    /**
     * Walks the page tree and lists the pages in reading order.
     *
     * @param int $number Object number of a page tree node.
     * @param int[] $ancestors Nodes above this one, nearest last.
     * @param array $pages Pages found so far: ['dict' => string, 'ancestors' => int[]].
     * @param int $depth Depth in the tree, to stop on malformed files.
     */
    protected function collect_pages(int $number, array $ancestors, array &$pages, int $depth): void {
        if (!isset($this->objects[$number]) || $depth > 40 || count($pages) > 5000) {
            return;
        }
        $dict = $this->objects[$number]['dict'];
        if (preg_match('~/Kids\s*\[([^\]]*)\]~', $dict, $kids)) {
            preg_match_all('~(\d+)\s+\d+\s+R~', $kids[1], $refs);
            foreach ($refs[1] as $kid) {
                if (!in_array((int)$kid, $ancestors, true) && (int)$kid !== $number) {
                    $this->collect_pages((int)$kid, array_merge($ancestors, [$number]), $pages, $depth + 1);
                }
            }
            return;
        }
        $pages[] = ['dict' => $dict, 'ancestors' => $ancestors];
    }

    /**
     * Object numbers of the content streams of a page.
     *
     * @param string $dict Page dictionary.
     * @return int[]
     */
    protected function page_contents(string $dict): array {
        if (preg_match('~/Contents\s*\[([^\]]*)\]~', $dict, $list)) {
            preg_match_all('~(\d+)\s+\d+\s+R~', $list[1], $refs);
            return array_map('intval', $refs[1]);
        }
        if (preg_match('~/Contents\s+(\d+)\s+\d+\s+R~', $dict, $single)) {
            $number = (int)$single[1];
            // The reference may point to an array of streams instead of one stream.
            if (isset($this->objects[$number]) && $this->objects[$number]['stream'] === null) {
                preg_match_all('~(\d+)\s+\d+\s+R~', $this->objects[$number]['dict'], $refs);
                return array_map('intval', $refs[1]);
            }
            return [$number];
        }
        return [];
    }

    /**
     * ToUnicode tables of the fonts a page uses, by resource name.
     *
     * The font list is in the page, in its resources object or inherited from
     * a node above it.
     *
     * @param array $page Page: ['dict' => string, 'ancestors' => int[]].
     * @return array Resource name => table (see parse_cmap), only for fonts that have one.
     */
    protected function page_fonts(array $page): array {
        $candidates = [$page['dict']];
        foreach (array_reverse($page['ancestors']) as $ancestor) {
            $candidates[] = $this->objects[$ancestor]['dict'] ?? '';
        }
        $fontdict = '';
        foreach ($candidates as $dict) {
            $fontdict = $this->font_dict($dict);
            if ($fontdict === '' && preg_match('~/Resources\s+(\d+)\s+\d+\s+R~', $dict, $ref)) {
                $fontdict = $this->font_dict($this->objects[(int)$ref[1]]['dict'] ?? '');
            }
            if ($fontdict !== '') {
                break;
            }
        }
        $fonts = [];
        preg_match_all('~/([^\s/<>\[\]()]+)\s+(\d+)\s+\d+\s+R~', $fontdict, $entries, PREG_SET_ORDER);
        foreach ($entries as $entry) {
            $cmap = $this->font_cmap((int)$entry[2]);
            if ($cmap !== null) {
                $fonts[$entry[1]] = $cmap;
            }
        }
        return $fonts;
    }

    /**
     * The content of the /Font entry of a resources dictionary.
     *
     * @param string $dict Dictionary text.
     * @return string Entries of the font dictionary, or an empty string.
     */
    protected function font_dict(string $dict): string {
        if (preg_match('~/Font\s*<<(.*?)>>~s', $dict, $inline)) {
            return $inline[1];
        }
        if (preg_match('~/Font\s+(\d+)\s+\d+\s+R~', $dict, $ref)) {
            return $this->objects[(int)$ref[1]]['dict'] ?? '';
        }
        return '';
    }

    /**
     * ToUnicode table of a font object.
     *
     * @param int $number Object number of the font.
     * @return array|null Table, or null when the font has none.
     */
    protected function font_cmap(int $number): ?array {
        if (array_key_exists($number, $this->cmaps)) {
            return $this->cmaps[$number];
        }
        $this->cmaps[$number] = null;
        $dict = $this->objects[$number]['dict'] ?? '';
        if (preg_match('~/ToUnicode\s+(\d+)\s+\d+\s+R~', $dict, $ref) && isset($this->objects[(int)$ref[1]])) {
            $object = $this->objects[(int)$ref[1]];
            if ($object['stream'] !== null) {
                $this->cmaps[$number] = $this->parse_cmap($this->decode_stream($object));
            }
        }
        return $this->cmaps[$number];
    }

    /**
     * Parses a ToUnicode CMap.
     *
     * @param string $cmap CMap program.
     * @return array|null ['bytes' => code length, 'map' => [code => UTF-8 text]], or null when empty.
     */
    protected function parse_cmap(string $cmap): ?array {
        $map = [];
        $bytes = 1;
        if (preg_match('~begincodespacerange\s*<([0-9A-Fa-f]+)>~', $cmap, $space)) {
            $bytes = max(1, intdiv(strlen($space[1]), 2));
        }
        preg_match_all('~beginbfchar(.*?)endbfchar~s', $cmap, $sections);
        foreach ($sections[1] as $section) {
            preg_match_all('~<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]*)>~', $section, $pairs, PREG_SET_ORDER);
            foreach ($pairs as $pair) {
                $map[hexdec($pair[1])] = $this->utf16_hex($pair[2]);
            }
        }
        preg_match_all('~beginbfrange(.*?)endbfrange~s', $cmap, $sections);
        foreach ($sections[1] as $section) {
            $pattern = '~<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(?:<([0-9A-Fa-f]*)>|\[([^\]]*)\])~';
            preg_match_all($pattern, $section, $ranges, PREG_SET_ORDER);
            foreach ($ranges as $range) {
                $low = hexdec($range[1]);
                $high = min(hexdec($range[2]), $low + 65535);
                if (isset($range[4]) && $range[4] !== '') {
                    preg_match_all('~<([0-9A-Fa-f]*)>~', $range[4], $items);
                    foreach ($items[1] as $index => $hex) {
                        if ($low + $index <= $high) {
                            $map[$low + $index] = $this->utf16_hex($hex);
                        }
                    }
                    continue;
                }
                $base = $range[3];
                $prefix = strlen($base) > 4 ? substr($base, 0, -4) : '';
                $last = hexdec(substr($base, -4));
                for ($code = $low; $code <= $high; $code++) {
                    $map[$code] = $this->utf16_hex($prefix . sprintf('%04X', ($last + $code - $low) & 0xFFFF));
                }
            }
        }
        return empty($map) ? null : ['bytes' => $bytes, 'map' => $map];
    }

    /**
     * Converts UTF-16BE text written in hexadecimal to UTF-8.
     *
     * @param string $hex Hexadecimal digits.
     * @return string
     */
    protected function utf16_hex(string $hex): string {
        if ($hex === '' || strlen($hex) % 2) {
            return '';
        }
        if (strlen($hex) === 2) {
            $hex = '00' . $hex;
        }
        return (string)@mb_convert_encoding((string)hex2bin($hex), 'UTF-8', 'UTF-16BE');
    }

    /**
     * Text of every stream that looks like page content, for files whose page
     * tree could not be followed.
     *
     * @return string
     */
    protected function all_streams_text(): string {
        $texts = [];
        foreach ($this->objects as $object) {
            if (microtime(true) > $this->deadline) {
                break;
            }
            if ($object['stream'] === null || preg_match('~/Subtype\s*/Image|/Type\s*/(ObjStm|XRef)|/Length1~', $object['dict'])) {
                continue;
            }
            $content = $this->decode_stream($object);
            if (strpos($content, 'BT') === false || strpos($content, 'begincmap') !== false) {
                continue;
            }
            $text = trim($this->content_text($content, []));
            if ($text !== '') {
                $texts[] = $text;
            }
        }
        return implode("\n\n", $texts);
    }

    /**
     * Reads the text a content stream shows.
     *
     * The stream is a list of operands followed by an operator. Only the text
     * operators matter: Tf chooses the font, Tj, TJ, ' and " show strings, and
     * the positioning operators tell where a line or a paragraph ends.
     *
     * @param string $content Decoded content stream.
     * @param array $fonts ToUnicode tables by font resource name.
     * @return string
     */
    protected function content_text(string $content, array $fonts): string {
        $out = '';
        $stack = [];
        $font = null;
        $size = 12.0;
        $length = strlen($content);
        $i = 0;
        $steps = 0;

        while ($i < $length) {
            if ((++$steps % 20000) === 0 && microtime(true) > $this->deadline) {
                break;
            }
            $char = $content[$i];
            if ($char === ' ' || $char === "\n" || $char === "\r" || $char === "\t" || $char === "\0" || $char === "\f") {
                $i++;
            } else if ($char === '%') {
                $i += strcspn($content, "\r\n", $i);
            } else if ($char === '(') {
                $stack[] = $this->read_literal($content, $i);
            } else if ($char === '<' && ($content[$i + 1] ?? '') === '<') {
                $close = strpos($content, '>>', $i);
                $i = $close === false ? $length : $close + 2;
            } else if ($char === '<') {
                $close = strpos($content, '>', $i);
                $close = $close === false ? $length : $close;
                $hex = preg_replace('/[^0-9A-Fa-f]/', '', substr($content, $i + 1, $close - $i - 1)) ?? '';
                $stack[] = (string)@hex2bin(strlen($hex) % 2 ? $hex . '0' : $hex);
                $i = $close + 1;
            } else if ($char === '[') {
                $stack[] = ['['];
                $i++;
            } else if ($char === ']') {
                $items = [];
                while (!empty($stack)) {
                    $item = array_pop($stack);
                    if ($item === ['[']) {
                        break;
                    }
                    array_unshift($items, $item);
                }
                $stack[] = ['items' => $items];
                $i++;
            } else if ($char === '/') {
                $span = strcspn($content, " \t\r\n\0\f/<>[]()%", $i + 1);
                $stack[] = ['name' => substr($content, $i + 1, $span)];
                $i += $span + 1;
            } else if (($char >= '0' && $char <= '9') || $char === '-' || $char === '+' || $char === '.') {
                $span = strspn($content, '0123456789+-.', $i);
                $stack[] = (float)substr($content, $i, $span);
                $i += $span;
            } else {
                $span = strcspn($content, " \t\r\n\0\f/<>[]()%", $i);
                $span = max(1, $span);
                $operator = substr($content, $i, $span);
                $i += $span;
                $count = count($stack);
                $last = $count ? $stack[$count - 1] : null;
                switch ($operator) {
                    case 'Tf':
                        if ($count >= 2 && is_array($stack[$count - 2]) && isset($stack[$count - 2]['name'])) {
                            $font = $fonts[$stack[$count - 2]['name']] ?? null;
                            $size = is_float($last) && $last > 0 ? $last : $size;
                        }
                        break;
                    case 'Tj':
                        $out .= is_string($last) ? $this->decode_string($last, $font) : '';
                        break;
                    case "'":
                    case '"':
                        $out .= "\n" . (is_string($last) ? $this->decode_string($last, $font) : '');
                        break;
                    case 'TJ':
                        foreach ((is_array($last) ? ($last['items'] ?? []) : []) as $item) {
                            if (is_string($item)) {
                                $out .= $this->decode_string($item, $font);
                            } else if (is_float($item) && $item < -200) {
                                // A wide gap between glyphs is how many producers write a space.
                                $out .= ' ';
                            }
                        }
                        break;
                    case 'Td':
                    case 'TD':
                        $dy = $count >= 2 && is_float($last) ? $last : 0.0;
                        if (abs($dy) > $size * 1.6) {
                            $out .= "\n\n";
                        } else if ($dy != 0.0) {
                            $out .= "\n";
                        } else {
                            $out .= ' ';
                        }
                        break;
                    case 'Tm':
                    case 'T*':
                    case 'ET':
                        $out .= "\n";
                        break;
                    case 'BI':
                        // Inline image: its binary data ends at the EI operator.
                        $close = strpos($content, 'EI', $i);
                        $i = $close === false ? $length : $close + 2;
                        break;
                }
                $stack = [];
            }
        }
        return $out;
    }

    /**
     * Reads a literal string, which starts at the given position, and moves the
     * position after it.
     *
     * @param string $content Content stream.
     * @param int $i Position of the opening parenthesis; moved past the closing one.
     * @return string Bytes of the string.
     */
    protected function read_literal(string $content, int &$i): string {
        $length = strlen($content);
        $depth = 0;
        $out = '';
        $escapes = ['n' => "\n", 'r' => "\r", 't' => "\t", 'b' => "\x08", 'f' => "\f"];
        for ($i++; $i < $length; $i++) {
            $char = $content[$i];
            if ($char === '\\') {
                $next = $content[++$i] ?? '';
                if (isset($escapes[$next])) {
                    $out .= $escapes[$next];
                } else if ($next >= '0' && $next <= '7') {
                    $span = min(3, strspn($content, '01234567', $i));
                    $out .= chr(octdec(substr($content, $i, $span)) & 0xFF);
                    $i += $span - 1;
                } else if ($next === "\r" || $next === "\n") {
                    // A backslash at the end of a line continues the string.
                    if ($next === "\r" && ($content[$i + 1] ?? '') === "\n") {
                        $i++;
                    }
                } else {
                    $out .= $next;
                }
            } else if ($char === '(') {
                $depth++;
                $out .= $char;
            } else if ($char === ')') {
                if ($depth === 0) {
                    $i++;
                    return $out;
                }
                $depth--;
                $out .= $char;
            } else {
                $out .= $char;
            }
        }
        return $out;
    }

    /**
     * Converts the bytes of a shown string to UTF-8.
     *
     * @param string $bytes Bytes of the string.
     * @param array|null $font ToUnicode table of the current font, or null.
     * @return string
     */
    protected function decode_string(string $bytes, ?array $font): string {
        if ($bytes === '') {
            return '';
        }
        if ($font !== null) {
            $out = '';
            $width = $font['bytes'];
            $length = strlen($bytes);
            for ($i = 0; $i + $width <= $length; $i += $width) {
                $code = 0;
                for ($j = 0; $j < $width; $j++) {
                    $code = ($code << 8) | ord($bytes[$i + $j]);
                }
                if (isset($font['map'][$code])) {
                    $out .= $font['map'][$code];
                } else if ($width === 1 && $code >= 32) {
                    $out .= (string)mb_convert_encoding(chr($code), 'UTF-8', 'Windows-1252');
                }
            }
            return $out;
        }
        if (strncmp($bytes, "\xFE\xFF", 2) === 0) {
            return (string)@mb_convert_encoding(substr($bytes, 2), 'UTF-8', 'UTF-16BE');
        }
        if (strpos($bytes, "\0") !== false) {
            // Two-byte codes without a table to translate them: nothing readable.
            return '';
        }
        return (string)mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
    }
}
