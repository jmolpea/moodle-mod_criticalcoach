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
 * The chat between the coach and a participant.
 *
 * @module     mod_criticalcoach/chat
 * @copyright  2026 Inter-American Development Bank (IDB)
 * @license    http://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

import Ajax from 'core/ajax';
import Notification from 'core/notification';
import Templates from 'core/templates';
import {getStrings} from 'core/str';
import {setUserPreference} from 'core_user/repository';
import * as Voice from 'mod_criticalcoach/voice';

/** @var {Object} Settings of the chat, from the page. */
let config = {};

/** @var {HTMLElement} Root element of the chat. */
let root = null;

/** @var {Set} Ids of the messages already on screen. */
const shown = new Set();

/** @var {Object} Strings used by the script. */
const strings = {};

/** @var {boolean} Whether a request to the server is in flight. */
let waiting = false;

/** @var {boolean} Whether the voice is reading a message. */
let speaking = false;

/** @var {HTMLAudioElement|null} Audio of the site that is playing. */
let player = null;

/** @var {number} Counter of readings: a reading that is not the last one stops. */
let reading = 0;

/** @var {boolean} Whether new questions are read aloud on their own. */
let autoread = false;

/** @var {Object|null} Dictation session. */
let listener = null;

/** @var {Object|null} Request to repeat after a failure. */
let lastRequest = null;

/**
 * Finds an element of the chat by its region.
 *
 * @param {string} name Name of the region.
 * @returns {HTMLElement|null}
 */
const region = (name) => root.querySelector(`[data-region="${name}"]`);

/**
 * Shows or hides an element.
 *
 * @param {HTMLElement|null} element Element.
 * @param {boolean} visible Whether it must be visible.
 */
const toggle = (element, visible) => {
    if (element) {
        element.hidden = !visible;
    }
};

/**
 * Shows the talking image of the avatar while the coach writes or speaks,
 * and the idle image otherwise. People who ask for reduced motion always get
 * the idle image.
 */
const updateAvatar = () => {
    const avatar = region('avatar');
    if (!avatar || !config.hasavatar) {
        return;
    }
    const reduced = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const talking = (waiting || speaking) && !reduced;
    const wanted = talking ? config.talkingurl : config.idleurl;
    if (avatar.getAttribute('src') !== wanted) {
        avatar.setAttribute('src', wanted);
    }
    avatar.classList.toggle('is-talking', talking);
};

/**
 * Marks the chat as waiting for the server, or not.
 *
 * @param {boolean} state Whether a request is in flight.
 */
const setWaiting = (state) => {
    waiting = state;
    toggle(region('typing'), state);
    root.querySelectorAll('form button, form textarea, form input').forEach((control) => {
        control.disabled = state;
    });
    updateAvatar();
};

/**
 * The text of a message as it is read aloud: its heading and its content.
 *
 * @param {HTMLElement} message Message element.
 * @returns {string}
 */
const spokenText = (message) => {
    const label = message.querySelector('[data-region="label"]');
    const text = message.querySelector('[data-region="text"]');
    return [label ? label.textContent : '', text ? text.textContent : ''].join(' ').trim();
};

/**
 * Whether messages can be read aloud, by the site or by the browser.
 *
 * @returns {boolean}
 */
const canSpeak = () => !!config.servervoice || Voice.canSpeak();

/**
 * Marks whether the coach is speaking.
 *
 * @param {boolean} state Whether a message is being read.
 */
const setSpeaking = (state) => {
    speaking = state;
    updateAvatar();
};

/**
 * Stops any reading in progress, of the site or of the browser.
 */
const stopSpeaking = () => {
    reading++;
    if (player) {
        player.pause();
        player = null;
    }
    Voice.stopSpeaking();
    setSpeaking(false);
};

/**
 * Asks the site for the audio of a message.
 *
 * @param {HTMLElement} message Message element.
 * @returns {Promise<string>} Address of the audio, empty when the browser must read the message.
 */
const fetchSpeech = async(message) => {
    if (!config.servervoice) {
        return '';
    }
    try {
        const answer = await Ajax.call([{
            methodname: 'mod_criticalcoach_get_speech',
            args: {attemptid: config.attemptid, messageid: Number(message.dataset.messageid)},
        }])[0];
        return answer.url || '';
    } catch (error) {
        return '';
    }
};

/**
 * Plays an audio to its end.
 *
 * @param {string} url Address of the audio.
 * @returns {Promise} Rejected when the browser cannot play it.
 */
const playAudio = (url) => new Promise((resolve, reject) => {
    player = new Audio(url);
    player.addEventListener('ended', resolve);
    player.addEventListener('error', reject);
    player.play().catch(reject);
});

/**
 * Reads a text with the voice of the browser, to its end.
 *
 * @param {string} text Text to read.
 * @returns {Promise}
 */
const browserSpeak = (text) => new Promise((resolve) => {
    if (!Voice.canSpeak() || !text) {
        resolve();
        return;
    }
    Voice.speak(text, config.lang, (state) => {
        setSpeaking(state);
        if (!state) {
            resolve();
        }
    });
});

/**
 * Reads messages aloud, one after another: with the voice of the site when it
 * has one, and with the voice of the browser otherwise.
 *
 * @param {HTMLElement[]} messages Message elements.
 */
const speak = async(messages) => {
    stopSpeaking();
    const turn = reading;
    for (const message of messages) {
        const url = await fetchSpeech(message);
        if (turn !== reading) {
            return;
        }
        let played = false;
        if (url) {
            setSpeaking(true);
            try {
                await playAudio(url);
                played = true;
            } catch (error) {
                played = false;
            }
            if (turn !== reading) {
                return;
            }
            player = null;
            setSpeaking(false);
        }
        if (!played) {
            await browserSpeak(spokenText(message));
            if (turn !== reading) {
                return;
            }
        }
    }
};

/**
 * Shows the listen buttons when the browser can read aloud.
 */
const showSpeakButtons = () => {
    if (config.readaloud && canSpeak()) {
        root.querySelectorAll('[data-action="speak"]').forEach((button) => {
            button.hidden = false;
        });
    }
};

/**
 * Adds the messages that are not on screen yet.
 *
 * @param {Array} messages Messages of the conversation.
 * @returns {Promise<Array>} The elements of the new coach messages.
 */
const addMessages = async(messages) => {
    const list = region('messages');
    const added = [];
    for (const message of messages) {
        if (shown.has(message.id)) {
            continue;
        }
        shown.add(message.id);
        const iscoach = message.role === 'coach';
        const context = Object.assign({}, message, {
            iscoach: iscoach,
            issummary: message.kind === 'summary',
            canspeak: config.readaloud && iscoach,
            hasavatar: config.hasavatar && iscoach,
            idleurl: config.idleurl,
            avataralt: config.avataralt,
        });
        // Messages are added one at a time so they keep their order.
        const {html, js} = await Templates.renderForPromise('mod_criticalcoach/message', context);
        Templates.appendNodeContents(list, html, js);
        const element = list.querySelector(`[data-messageid="${message.id}"]`);
        if (element && iscoach) {
            added.push(element);
        }
    }
    showSpeakButtons();
    return added;
};

/**
 * Shows a failure with the button to try again.
 *
 * @param {string} message Message for the participant.
 */
const showError = (message) => {
    region('error-text').textContent = message;
    toggle(region('error'), true);
    toggle(region('composer'), false);
    toggle(region('decision'), false);
};

/**
 * Puts the conversation on screen and asks for the coach turn when one is pending.
 *
 * @param {Object} state Conversation, as the web services return it.
 * @param {boolean} announce Whether new coach messages may be read aloud.
 */
const applyState = async(state, announce) => {
    const added = await addMessages(state.messages);
    region('progress').textContent = state.progress;
    toggle(region('error'), false);

    if (state.error) {
        lastRequest = {methodname: 'mod_criticalcoach_next_turn', args: {attemptid: config.attemptid}};
        showError(state.error);
        return;
    }

    toggle(region('composer'), state.awaiting === 'answer');
    toggle(region('decision'), state.awaiting === 'decision');
    toggle(region('closing'), state.finished);
    if (state.finished && state.nexturl) {
        const link = region('next-link');
        link.setAttribute('href', state.nexturl);
        region('next-name').textContent = state.nextname;
        toggle(link, true);
    }

    if (announce && autoread && added.length) {
        speak(added);
    }
    const last = region('messages').lastElementChild;
    if (last && added.length) {
        last.scrollIntoView({block: 'nearest'});
    }
    if (announce && state.awaiting === 'answer') {
        region('answer').focus();
    }

    if (state.awaiting === 'coach') {
        await request('mod_criticalcoach_next_turn', {attemptid: config.attemptid});
    }
};

/**
 * Calls a web service of the chat and shows its result.
 *
 * A failure never leaves the chat blocked: the participant gets a message and
 * a button that repeats the same call.
 *
 * @param {string} methodname Name of the web service.
 * @param {Object} args Arguments.
 * @returns {Promise<boolean>} Whether the call worked.
 */
const request = async(methodname, args) => {
    if (waiting) {
        return false;
    }
    lastRequest = {methodname, args};
    setWaiting(true);
    let state = null;
    try {
        state = await Ajax.call([{methodname, args}])[0];
    } catch (error) {
        setWaiting(false);
        showError(error && error.message ? error.message : strings.error);
        return false;
    }
    setWaiting(false);
    await applyState(state, true);
    return true;
};

/**
 * Sends the answer written in the box.
 *
 * @param {Event} event Submit event.
 */
const sendAnswer = async(event) => {
    event.preventDefault();
    const box = region('answer');
    const text = box.value.trim();
    if (!text || waiting) {
        box.focus();
        return;
    }
    if (listener && listener.isActive()) {
        listener.stop();
    }
    stopSpeaking();
    const done = await request('mod_criticalcoach_submit_answer', {attemptid: config.attemptid, text: text});
    if (done) {
        box.value = '';
    }
};

/**
 * Sends the decision chosen in the form. Rejecting needs a reason.
 *
 * @param {Event} event Submit event.
 */
const sendDecision = async(event) => {
    event.preventDefault();
    const form = region('decision');
    const chosen = form.querySelector('input[name="decision"]:checked');
    const reason = region('reason').value.trim();
    const error = region('decision-error');
    toggle(error, false);
    if (!chosen) {
        error.textContent = strings.choose;
        toggle(error, true);
        return;
    }
    if (chosen.value === 'reject' && !reason) {
        error.textContent = strings.reasonrequired;
        toggle(error, true);
        region('reason').focus();
        return;
    }
    stopSpeaking();
    const done = await request('mod_criticalcoach_submit_decision', {
        attemptid: config.attemptid,
        decision: chosen.value,
        reason: reason,
        note: region('note').value.trim(),
    });
    if (done) {
        form.reset();
        toggle(region('reason-group'), false);
    }
};

/**
 * Reflects whether questions are read aloud on their own.
 */
const showAutoread = () => {
    const button = root.querySelector('[data-action="toggle-autoread"]');
    if (button) {
        button.setAttribute('aria-pressed', autoread ? 'true' : 'false');
        region('autoread-label').textContent = autoread ? strings.autoreadon : strings.autoreadoff;
    }
};

/**
 * Prepares dictation and reading aloud, hiding what the browser cannot do.
 */
const setupVoice = () => {
    const autoreadbutton = root.querySelector('[data-action="toggle-autoread"]');
    if (autoreadbutton && canSpeak()) {
        autoreadbutton.hidden = false;
        showAutoread();
        autoreadbutton.addEventListener('click', () => {
            autoread = !autoread;
            if (!autoread) {
                stopSpeaking();
            }
            showAutoread();
            setUserPreference('mod_criticalcoach_autoread', autoread ? 1 : 0).catch(Notification.exception);
        });
    } else {
        autoread = false;
    }
    showSpeakButtons();

    const mic = root.querySelector('[data-action="mic"]');
    if (!mic) {
        return;
    }
    if (!Voice.canListen()) {
        // Browsers without speech recognition keep working by text.
        toggle(region('mic-unsupported'), true);
        return;
    }
    const box = region('answer');
    listener = Voice.createListener(config.lang, (text) => {
        // The transcript lands in the box for the participant to review and edit.
        box.value = (box.value ? box.value.trimEnd() + ' ' : '') + text;
        box.dispatchEvent(new Event('input', {bubbles: true}));
    }, (active) => {
        mic.setAttribute('aria-pressed', active ? 'true' : 'false');
        mic.classList.toggle('is-listening', active);
        region('mic-label').textContent = active ? strings.micstop : strings.micstart;
    });
    mic.hidden = false;
    mic.addEventListener('click', () => {
        if (listener.isActive()) {
            listener.stop();
        } else {
            stopSpeaking();
            listener.start();
        }
    });
};

/**
 * Starts the chat.
 *
 * @param {Object} settings Settings from the page.
 */
export const init = async(settings) => {
    config = settings;
    root = document.querySelector('[data-region="criticalcoach-chat"]');
    if (!root) {
        return;
    }
    autoread = !!config.autoread;
    root.querySelectorAll('[data-region="message"]').forEach((message) => {
        shown.add(Number(message.dataset.messageid));
    });

    const keys = [
        'error_ai', 'error_choosedecision', 'error_reasonrequired', 'autoread_on', 'autoread_off', 'mic_start', 'mic_stop',
    ];
    const values = await getStrings(keys.map((key) => ({key, component: 'mod_criticalcoach'})));
    [strings.error, strings.choose, strings.reasonrequired, strings.autoreadon, strings.autoreadoff,
        strings.micstart, strings.micstop] = values;

    setupVoice();

    root.addEventListener('click', (event) => {
        const speakbutton = event.target.closest('[data-action="speak"]');
        if (speakbutton) {
            speak([speakbutton.closest('[data-region="message"]')]);
            return;
        }
        if (event.target.closest('[data-action="retry"]') && lastRequest) {
            toggle(region('error'), false);
            request(lastRequest.methodname, lastRequest.args);
        }
    });

    const composer = region('composer');
    if (composer) {
        composer.addEventListener('submit', sendAnswer);
    }
    const decision = region('decision');
    if (decision) {
        decision.addEventListener('submit', sendDecision);
        decision.addEventListener('change', (event) => {
            if (event.target.name === 'decision') {
                toggle(region('reason-group'), event.target.value === 'reject');
            }
        });
    }
    window.addEventListener('pagehide', stopSpeaking);

    lastRequest = {methodname: 'mod_criticalcoach_get_state', args: {attemptid: config.attemptid}};
    setWaiting(true);
    try {
        const state = await Ajax.call([lastRequest])[0];
        setWaiting(false);
        // Messages already on the page are not read aloud again when it loads.
        await applyState(state, false);
    } catch (error) {
        setWaiting(false);
        showError(error && error.message ? error.message : strings.error);
    }
};
