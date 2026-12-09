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
 * Template data of the chat and of the transcript.
 *
 * @package    mod_criticalcoach
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace mod_criticalcoach\local;

/**
 * Prepares what the chat templates show.
 */
class view {
    /**
     * URL of an avatar image of the activity.
     *
     * @param \context_module $context Module context.
     * @param string $area avataridle or avatartalking.
     * @return string URL, or an empty string when no image was uploaded.
     */
    public static function avatar_url(\context_module $context, string $area): string {
        $fs = get_file_storage();
        $files = $fs->get_area_files($context->id, 'mod_criticalcoach', $area, 0, 'filename', false);
        $file = reset($files);
        if (!$file) {
            return '';
        }
        return \moodle_url::make_pluginfile_url(
            $context->id,
            'mod_criticalcoach',
            $area,
            0,
            '/',
            $file->get_filename()
        )->out(false);
    }

    /**
     * The avatar of an activity.
     *
     * @param \stdClass $instance Activity record.
     * @param \context_module $context Module context.
     * @return array ['hasavatar' => bool, 'idleurl' => string, 'talkingurl' => string, 'avataralt' => string]
     */
    public static function avatar(\stdClass $instance, \context_module $context): array {
        $idle = self::avatar_url($context, 'avataridle');
        $talking = self::avatar_url($context, 'avatartalking');
        // With a single image, that one is used in both states.
        $idle = $idle !== '' ? $idle : $talking;
        $talking = $talking !== '' ? $talking : $idle;
        $alt = trim((string)$instance->avataralt);
        return [
            'hasavatar' => $idle !== '',
            'idleurl' => $idle,
            'talkingurl' => $talking,
            'avataralt' => $alt !== '' ? $alt : get_string('avataralt_default', 'mod_criticalcoach'),
        ];
    }

    /**
     * Messages of a conversation, ready for the message template.
     *
     * @param array $state Conversation, see conversation::state().
     * @param array $avatar Avatar, see avatar().
     * @param bool $canspeak Whether each coach message gets a button to listen to it.
     * @return array
     */
    public static function messages(array $state, array $avatar, bool $canspeak): array {
        $messages = [];
        foreach ($state['messages'] as $message) {
            $iscoach = $message['role'] === 'coach';
            $messages[] = $message + [
                'iscoach' => $iscoach,
                'issummary' => $message['kind'] === 'summary',
                'canspeak' => $canspeak && $iscoach,
                'hasavatar' => $avatar['hasavatar'] && $iscoach,
                'idleurl' => $avatar['idleurl'],
                'avataralt' => $avatar['avataralt'],
            ];
        }
        return $messages;
    }

    /**
     * The speech language tag for a Moodle language code, such as pt-BR for pt_br.
     *
     * @param string $lang Moodle language code.
     * @return string
     */
    public static function speech_lang(string $lang): string {
        $parts = explode('_', $lang);
        $tag = strtolower($parts[0]);
        if (isset($parts[1]) && strlen($parts[1]) === 2) {
            $tag .= '-' . strtoupper($parts[1]);
        }
        return $tag;
    }
}
