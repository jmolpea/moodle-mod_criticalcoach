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
 * Audio of the coach messages read by the speech service of the site.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

use mod_criticalcoach\ai\provider\openai_speech;

/**
 * Audio of the coach messages read by the speech service of the site.
 *
 * The audio of a message is made the first time someone listens to it and kept
 * with the attempt, so listening again costs nothing.
 */
class speech {
    /** @var string File area; the item is the attempt. */
    public const FILEAREA = 'speech';

    /**
     * The address of the audio of a coach message, making the audio when it does not exist yet.
     *
     * @param conversation $conversation Conversation of the attempt.
     * @param int $messageid Message to read.
     * @return string Address of the audio, or an empty string when the browser must read the message itself.
     */
    public static function url(conversation $conversation, int $messageid): string {
        if (empty($conversation->instance()->readaloud) || !openai_speech::enabled()) {
            return '';
        }
        $text = self::text($conversation, $messageid);
        if ($text === '' || \core_text::strlen($text) > openai_speech::MAX_CHARS) {
            return '';
        }

        $attempt = $conversation->attempt();
        $context = \context_module::instance($conversation->cm()->id);
        $provider = new openai_speech();
        $hash = substr(sha1($provider->signature() . '|' . $text), 0, 12);
        $filename = $messageid . '-' . $hash . '.' . openai_speech::FORMAT;
        $fs = get_file_storage();

        if (!$fs->file_exists($context->id, 'mod_criticalcoach', self::FILEAREA, $attempt->id, '/', $filename)) {
            // A message whose audio failed is not tried again for a day: every try is paid.
            $failed = \cache::make('mod_criticalcoach', 'speechfailed');
            $failkey = 'm' . $messageid . '_' . $hash;
            if ($failed->get($failkey)) {
                return '';
            }
            try {
                $audio = $provider->synthesise($text, (int)$attempt->userid);
            } catch (\moodle_exception $e) {
                log::error('speech of message ' . $messageid, $e);
                if ($e->errorcode !== 'error_ratelimit') {
                    $failed->set($failkey, 1);
                }
                return '';
            }
            $fs->create_file_from_string([
                'contextid' => $context->id,
                'component' => 'mod_criticalcoach',
                'filearea' => self::FILEAREA,
                'itemid' => $attempt->id,
                'filepath' => '/',
                'filename' => $filename,
                'userid' => $attempt->userid,
            ], $audio);
        }

        return \moodle_url::make_pluginfile_url(
            $context->id,
            'mod_criticalcoach',
            self::FILEAREA,
            $attempt->id,
            '/',
            $filename
        )->out(false);
    }

    /**
     * The text of a coach message as it is read: its heading and its content.
     *
     * @param conversation $conversation Conversation of the attempt.
     * @param int $messageid Message.
     * @return string Empty when the attempt has no such coach message.
     */
    public static function text(conversation $conversation, int $messageid): string {
        foreach ($conversation->state()['messages'] as $message) {
            if ((int)$message['id'] === $messageid && $message['role'] === 'coach') {
                $label = trim((string)$message['label']);
                $label = $label !== '' ? rtrim($label, '.:') . '. ' : '';
                return trim($label . trim((string)$message['content']));
            }
        }
        return '';
    }
}
