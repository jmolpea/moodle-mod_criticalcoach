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
 * Voice of the chat: dictation and reading aloud.
 *
 * @module     mod_criticalcoach/voice
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

/**
 * Everything the chat knows about voice lives in this module, behind four
 * functions. Version 1 uses the speech APIs of the browser, which need no
 * server and cost nothing. A server provider can replace them later by
 * rewriting this module only: the chat does not touch the browser APIs.
 */

const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;

/**
 * Tells whether the browser can turn speech into text.
 *
 * @returns {boolean}
 */
export const canListen = () => !!Recognition;

/**
 * Tells whether the browser can read text aloud.
 *
 * @returns {boolean}
 */
export const canSpeak = () => 'speechSynthesis' in window && 'SpeechSynthesisUtterance' in window;

/**
 * Creates a dictation session.
 *
 * The text is handed to the caller, which puts it in the answer box for the
 * participant to review. Nothing is ever sent on its own.
 *
 * @param {string} lang Language tag, such as es or pt-BR.
 * @param {function(string)} onText Receives each recognised phrase.
 * @param {function(boolean)} onState Receives true when listening starts and false when it stops.
 * @returns {{start: function, stop: function, isActive: function}|null} Null when the browser cannot listen.
 */
export const createListener = (lang, onText, onState) => {
    if (!Recognition) {
        return null;
    }
    const recognition = new Recognition();
    let active = false;
    recognition.lang = lang;
    recognition.continuous = true;
    recognition.interimResults = false;

    recognition.onresult = (event) => {
        for (let i = event.resultIndex; i < event.results.length; i++) {
            if (event.results[i].isFinal) {
                onText(event.results[i][0].transcript.trim());
            }
        }
    };
    const stopped = () => {
        if (active) {
            active = false;
            onState(false);
        }
    };
    recognition.onend = stopped;
    recognition.onerror = stopped;

    return {
        start: () => {
            if (active) {
                return;
            }
            try {
                recognition.start();
                active = true;
                onState(true);
            } catch (error) {
                stopped();
            }
        },
        stop: () => {
            if (active) {
                recognition.stop();
            }
        },
        isActive: () => active,
    };
};

/**
 * Stops any reading in progress.
 */
export const stopSpeaking = () => {
    if (canSpeak()) {
        window.speechSynthesis.cancel();
    }
};

/**
 * Reads a text aloud.
 *
 * @param {string} text Text to read.
 * @param {string} lang Language tag, such as es or pt-BR.
 * @param {function(boolean)} onState Receives true when the voice starts and false when it ends.
 */
export const speak = (text, lang, onState) => {
    if (!canSpeak() || !text) {
        return;
    }
    stopSpeaking();
    const utterance = new window.SpeechSynthesisUtterance(text);
    utterance.lang = lang;
    // Prefer a voice of the exact language, then one of the same base language.
    const voices = window.speechSynthesis.getVoices();
    const base = lang.split('-')[0].toLowerCase();
    const voice = voices.find((v) => v.lang.toLowerCase() === lang.toLowerCase())
        || voices.find((v) => v.lang.toLowerCase().split('-')[0] === base);
    if (voice) {
        utterance.voice = voice;
    }
    utterance.onstart = () => onState(true);
    utterance.onend = () => onState(false);
    utterance.onerror = () => onState(false);
    window.speechSynthesis.speak(utterance);
};
