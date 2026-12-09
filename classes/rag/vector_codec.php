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
 * Compact text encoding for embedding vectors.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @copyright  2025 RSMAX Consulting (portions adapted from block_openaiagent)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

/**
 * Stores a vector as "f32:" followed by the base64 of its little-endian float32 values.
 *
 * It takes under six characters per dimension, against about twenty for JSON,
 * and float32 keeps far more precision than cosine ranking needs.
 */
class vector_codec {
    /** @var string Prefix of the encoding. */
    public const PREFIX = 'f32:';

    /**
     * Encodes a vector.
     *
     * @param float[] $vector Vector.
     * @return string
     */
    public static function encode(array $vector): string {
        if (empty($vector)) {
            return '';
        }
        return self::PREFIX . base64_encode(pack('g*', ...array_map('floatval', array_values($vector))));
    }

    /**
     * Decodes a stored vector.
     *
     * @param string $stored Stored value.
     * @return float[]|null The vector, or null when empty or unreadable.
     */
    public static function decode(string $stored): ?array {
        if (strncmp($stored, self::PREFIX, strlen(self::PREFIX)) !== 0) {
            return null;
        }
        $bytes = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) % 4 !== 0) {
            return null;
        }
        return array_values(unpack('g*', $bytes));
    }
}
