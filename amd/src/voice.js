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

/** @type {function|null} Ends the reading in progress, if any. */
let endReading = null;

/**
 * Stops any reading in progress.
 */
export const stopSpeaking = () => {
    if (canSpeak()) {
        window.speechSynthesis.cancel();
    }
    if (endReading) {
        endReading();
    }
};

/**
 * Marks of the voices that sound natural, best first, with the points each one adds.
 *
 * Browsers name their neural voices in these ways: "Microsoft Elvira Online (Natural)" in Edge,
 * "Google español" in Chrome, "(Enhanced)" or "(Premium)" in Safari.
 */
const QUALITY = [
    [/natural|neural/i, 40],
    [/online|premium|enhanced/i, 30],
    [/google/i, 20],
];

/**
 * Chooses the most natural voice the browser has for a language.
 *
 * The language comes first: a voice of the exact language beats one of the same base language, and a
 * voice of another language is never used. Among those, the voices the browser marks as natural win
 * over the basic ones of the operating system.
 *
 * @param {SpeechSynthesisVoice[]} voices Voices of the browser.
 * @param {string} lang Language tag, such as es or pt-BR.
 * @return {SpeechSynthesisVoice|null} The voice, or null to leave the choice to the browser.
 */
export const pickVoice = (voices, lang) => {
    const wanted = lang.toLowerCase().replace('_', '-');
    const base = wanted.split('-')[0];
    let best = null;
    let bestscore = 0;
    voices.forEach((voice) => {
        const voicelang = String(voice.lang || '').toLowerCase().replace('_', '-');
        let score = 0;
        if (voicelang === wanted) {
            score = 100;
        } else if (voicelang.split('-')[0] === base) {
            score = 50;
        } else {
            return;
        }
        const quality = QUALITY.find(([pattern]) => pattern.test(voice.name || ''));
        score += quality ? quality[1] : 0;
        if (/compact|espeak/i.test(voice.name || '')) {
            score -= 20;
        }
        if (score > bestscore) {
            best = voice;
            bestscore = score;
        }
    });
    return best;
};

/**
 * Splits a text into sentences short enough to be read one after another.
 *
 * The online voices of some browsers stop without warning in the middle of a long text; read sentence
 * by sentence they do not, and the pauses fall in the right places.
 *
 * @param {string} text Text to read.
 * @return {string[]} Pieces, in order.
 */
export const splitForSpeech = (text) => {
    const pieces = [];
    String(text).split(/\n+/).forEach((line) => {
        (line.match(/[^.!?…]+[.!?…]*\s*/g) || []).forEach((sentence) => {
            let rest = sentence.trim();
            while (rest.length > 220) {
                let cut = rest.lastIndexOf(' ', 220);
                cut = cut > 80 ? cut : 220;
                pieces.push(rest.slice(0, cut).trim());
                rest = rest.slice(cut).trim();
            }
            if (rest) {
                pieces.push(rest);
            }
        });
    });
    return pieces;
};

// Browsers load their voices in the background: asking early makes them ready for the first reading.
if (canSpeak()) {
    window.speechSynthesis.getVoices();
}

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
    const pieces = splitForSpeech(text);
    if (!pieces.length) {
        return;
    }
    const voice = pickVoice(window.speechSynthesis.getVoices(), lang);
    let finished = false;
    // Events of a reading that was stopped can arrive late: once finished, they change nothing.
    const finish = () => {
        if (!finished) {
            finished = true;
            endReading = null;
            onState(false);
        }
    };
    endReading = finish;
    pieces.forEach((piece, index) => {
        const utterance = new window.SpeechSynthesisUtterance(piece);
        utterance.lang = voice ? voice.lang : lang;
        if (voice) {
            utterance.voice = voice;
        }
        if (index === 0) {
            utterance.onstart = () => {
                if (!finished) {
                    onState(true);
                }
            };
        }
        if (index === pieces.length - 1) {
            utterance.onend = finish;
        }
        utterance.onerror = finish;
        window.speechSynthesis.speak(utterance);
    });
};
