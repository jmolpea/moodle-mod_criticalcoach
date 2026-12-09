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
 * Contract of the services that turn texts into vectors.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\rag;

/**
 * Something able to embed texts.
 */
interface embedder {
    /**
     * Identifier of the model, stored with each vector so vectors of another
     * model are never compared with the query.
     *
     * @return string
     */
    public function model(): string;

    /**
     * Embeds a list of texts.
     *
     * @param string[] $texts Texts.
     * @return array|null One vector per text in the same order, or null on failure.
     */
    public function embed(array $texts): ?array;
}
