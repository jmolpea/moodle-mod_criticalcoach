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
 * Upgrade steps of mod_criticalcoach.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Runs the upgrade steps needed to reach the installed code version.
 *
 * @param int $oldversion Version the site is upgrading from.
 * @return bool
 */
function xmldb_criticalcoach_upgrade($oldversion) {
    global $DB;
    $dbman = $DB->get_manager();

    if ($oldversion < 2026120900) {
        // First published version: the schema is created by install.xml.
        upgrade_mod_savepoint(true, 2026120900, 'criticalcoach');
    }

    if ($oldversion < 2026121000) {
        // Model chosen in each activity.
        $table = new xmldb_table('criticalcoach');
        $field = new xmldb_field('model', XMLDB_TYPE_CHAR, '100', null, null, null, null, 'rubrictext');
        if (!$dbman->field_exists($table, $field)) {
            $dbman->add_field($table, $field);
        }
        upgrade_mod_savepoint(true, 2026121000, 'criticalcoach');
    }

    return true;
}
