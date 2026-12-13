/**
 * One OpenEMR window per login.
 *
 * Patients are opened as patient tabs inside one window, never side by side
 * in two. A second main window of the same login (a duplicated browser tab, a
 * pasted link) finds the first over a BroadcastChannel and shows a lock screen
 * offering to move OpenEMR there; moving it locks the other window.
 *
 * The server keeps which window is in use (library/ajax/set_pt.php, mode
 * patient_tabs, action claim_window). Every request names its window (request-tagging.js),
 * and the server refuses requests from any other window, so a locked window
 * cannot change anything even if the lock screen is removed.
 *
 * Loaded as a module by the tabs page (tabs_template.html.twig), which holds
 * the lock screen's markup and text. The window's ID and state are on window
 * (oeWindowId, oeWindowState) for request-tagging.js and reload-guard.js in
 * every frame.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** How long a new window waits for another one to answer before taking over. */
export const ANSWER_WAIT_MS = 400;

/**
 * The handshake between windows of one login. States: 'pending' (just
 * loaded, asking whether another window is in use), 'active' (the window in
 * use) and 'locked'.
 *
 * @param {object} options
 * @param {string} options.id this window's ID
 * @param {function(object): void} options.post send a message to the other windows
 * @param {function(): Promise} options.claim tell the server this window is the one in use
 * @param {function(string): void} options.lock show the lock screen: 'already-open' or 'taken-over'
 * @param {function(string): void} options.onState called with each new state
 */
export function createWindowLock({ id, post, claim, lock, onState }) {
    let state = 'pending';
    let otherWindowAnswered = false;
    const setState = (next) => {
        state = next;
        onState(next);
    };

    const handshake = {
        get state() {
            return state;
        },

        /** A message from another window. */
        receive(message) {
            if (!message || message.from === id) {
                return;
            }
            if (message.type === 'hello' && state === 'active') {
                post({ type: 'here', from: id });
            } else if (message.type === 'here' && state === 'pending') {
                otherWindowAnswered = true;
                setState('locked');
                lock('already-open');
            } else if (message.type === 'took_over' && state === 'active') {
                setState('locked');
                lock('taken-over');
            }
        },

        /** Ask whether another window is in use; take over when none answers in time. */
        start(wait) {
            post({ type: 'hello', from: id });
            wait(() => {
                if (!otherWindowAnswered && state === 'pending') {
                    handshake.claimHere();
                }
            });
        },

        /** Make this window the one in use. */
        claimHere() {
            return claim().then(() => setState('active'));
        },

        /** The user moved OpenEMR to this locked window: claim it and lock the other. */
        takeOver() {
            return handshake.claimHere().then(() => post({ type: 'took_over', from: id }));
        },
    };
    return handshake;
}

function claimOnServer(windowId) {
    return new Promise(function (resolve) {
        window.$.ajax({
            type: 'POST',
            url: window.webroot_url + '/library/ajax/set_pt.php?csrf_token_form=' + encodeURIComponent(window.csrf_token_js),
            headers: { 'X-OpenEMR-Window-Claim': '1' },
            data: { mode: 'patient_tabs', action: 'claim_window', window: windowId },
        }).always(resolve);
    });
}

function showLockScreen(reason, takeOver) {
    let screen = document.getElementById('oe-window-lock');
    if (!screen) {
        screen = document.getElementById('oe-window-lock-template').content.firstElementChild.cloneNode(true);
        screen.querySelector('button').addEventListener('click', takeOver);
        document.body.appendChild(screen);
    }
    const message = screen.querySelector('.oe-window-lock-message');
    message.textContent = reason === 'taken-over' ? message.dataset.takenOver : message.dataset.alreadyOpen;
}

function start() {
    const id = window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : String(Date.now()) + Math.random();
    window.oeWindowId = id;
    window.oeWindowState = 'pending';
    const onState = (state) => {
        window.oeWindowState = state;
    };
    if (typeof BroadcastChannel !== 'function') {
        // No way to find other windows: just take over.
        claimOnServer(id).then(() => onState('active'));
        return;
    }
    const channel = new BroadcastChannel('openemr-main-window-' + window.site_id_js);
    const handshake = createWindowLock({
        id,
        post: (message) => channel.postMessage(message),
        claim: () => claimOnServer(id),
        lock: (reason) => showLockScreen(reason, function () {
            // Pages of this window are out of date: reload it as the window in use.
            handshake.takeOver().then(() => window.location.reload());
        }),
        onState,
    });
    channel.onmessage = (event) => handshake.receive(event.data);
    handshake.start((then) => setTimeout(then, ANSWER_WAIT_MS));
}

// The tabs page (main.php) defines site_id_js; anywhere else (tests) this only exports.
if (typeof window !== 'undefined' && typeof window.site_id_js !== 'undefined') {
    start();
}
