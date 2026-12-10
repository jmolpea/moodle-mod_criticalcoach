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
 * Tests of the language packs shipped with the plugin.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach;

#[\PHPUnit\Framework\Attributes\CoversNothing]
/**
 * Tests of the language packs shipped with the plugin.
 *
 * @package    mod_criticalcoach
 * @category   test
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 * @coversNothing
 */
final class lang_test extends \advanced_testcase {
    /**
     * Strings of a language pack of the plugin.
     *
     * @param string $lang Language code.
     * @return string[] By key.
     */
    protected function strings(string $lang): array {
        global $CFG;
        $string = [];
        include($CFG->dirroot . '/mod/criticalcoach/lang/' . $lang . '/criticalcoach.php');
        return $string;
    }

    /**
     * Languages shipped besides English.
     *
     * @return array
     */
    public static function languages_provider(): array {
        return ['Spanish' => ['es'], 'Brazilian Portuguese' => ['pt_br']];
    }

    /**
     * Every English string is translated, with the same placeholders, and nothing else is defined.
     *
     * @dataProvider languages_provider
     * @param string $lang Language code.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('languages_provider')]
    public function test_pack_is_complete(string $lang): void {
        $english = $this->strings('en');
        $translated = $this->strings($lang);
        $this->assertSame([], array_values(array_diff(array_keys($english), array_keys($translated))), 'Missing strings');
        $this->assertSame([], array_values(array_diff(array_keys($translated), array_keys($english))), 'Unknown strings');
        foreach ($english as $key => $text) {
            preg_match_all('/\{\$a(?:->\w+)?\}/', $text, $expected);
            preg_match_all('/\{\$a(?:->\w+)?\}/', $translated[$key], $found);
            sort($expected[0]);
            sort($found[0]);
            $this->assertSame($expected[0], $found[0], "Placeholders of '$key'");
            $this->assertNotSame('', trim($translated[$key]), "Empty string '$key'");
        }
    }
}
