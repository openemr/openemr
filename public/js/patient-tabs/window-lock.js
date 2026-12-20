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
 * @param {function(): Promise<boolean>} options.claim tell the server this window is the one in use;
 *        resolves false when the server could not be told
 * @param {function(string): void} options.lock show the lock screen: 'already-open', 'taken-over',
 *        'taken-over-not-saved' or 'claim-failed'
 * @param {function(string): void} options.onState called with each new state
 * @param {string} [options.login] this login's own value (the page's CSRF token, made anew at
 *        each login): windows of an earlier login of the same browser are no window of this one
 */
export function createWindowLock({ id, post, claim, lock, onState, login }) {
    let state = 'pending';
    let otherWindowAnswered = false;
    // A claim sent and not answered yet: a late answer from another window no longer locks.
    let claiming = false;
    const setState = (next) => {
        state = next;
        onState(next);
    };
    const send = (message) => post(login === undefined ? message : { ...message, login });

    const handshake = {
        get state() {
            return state;
        },

        /** A message from another window. */
        receive(message) {
            if (!message || message.from === id || message.login !== login) {
                return;
            }
            if (message.type === 'hello' && state === 'active') {
                send({ type: 'here', from: id });
            } else if (message.type === 'here' && state === 'pending' && !claiming) {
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
            send({ type: 'hello', from: id });
            wait(() => {
                if (!otherWindowAnswered && state === 'pending') {
                    handshake.claimHere();
                }
            });
        },

        /**
         * Make this window the one in use. When the server could not be told, the window
         * locks with a retry rather than carrying on unclaimed. Resolves whether it worked.
         */
        claimHere() {
            claiming = true;
            return claim().then((claimed) => {
                claiming = false;
                if (claimed) {
                    setState('active');
                } else {
                    setState('locked');
                    lock('claim-failed');
                }
                return claimed;
            });
        },

        /** The user moved OpenEMR to this locked window: claim it and lock the other. Resolves whether it worked. */
        takeOver() {
            return handshake.claimHere().then((claimed) => {
                if (claimed) {
                    send({ type: 'took_over', from: id });
                }
                return claimed;
            });
        },

        /**
         * The server refused a request because another window is the one in use (one
         * that took over, or claimed the login at the same moment as this one).
         * $notSaved: the refused request was a form, so the lock screen says it wasn't saved.
         */
        notInUse(notSaved = false) {
            if (state !== 'locked' || notSaved) {
                setState('locked');
                lock(notSaved ? 'taken-over-not-saved' : 'taken-over');
            }
        },
    };
    return handshake;
}

// Resolves true once the server knows this window is the one in use, false when it could not be told.
function claimOnServer(windowId) {
    return new Promise(function (resolve) {
        window.$.ajax({
            type: 'POST',
            url: window.webroot_url + '/library/ajax/set_pt.php?csrf_token_form=' + encodeURIComponent(window.csrf_token_js),
            headers: { 'X-OpenEMR-Window-Claim': '1' },
            data: { mode: 'patient_tabs', action: 'claim_window', window: windowId },
        }).done(() => resolve(true)).fail(() => resolve(false));
    });
}

/**
 * Show the lock screen over the page. The page behind it is made inert, so neither the
 * pointer nor the keyboard reaches it, and the screen's button takes focus.
 */
export function showLockScreen(reason, takeOver, doc = document) {
    let screen = doc.getElementById('oe-window-lock');
    if (!screen) {
        screen = doc.getElementById('oe-window-lock-template').content.firstElementChild.cloneNode(true);
        screen.querySelector('button').addEventListener('click', takeOver);
        doc.body.appendChild(screen);
    }
    for (const element of doc.body.children) {
        element.inert = element !== screen;
    }
    const message = screen.querySelector('.oe-window-lock-message');
    message.textContent = message.dataset[{ 'taken-over': 'takenOver', 'taken-over-not-saved': 'takenOverNotSaved', 'claim-failed': 'claimFailed' }[reason] || 'alreadyOpen'];
    screen.querySelector('button').focus();
}

function start() {
    const id = window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : String(Date.now()) + Math.random();
    window.oeWindowId = id;
    window.oeWindowState = 'pending';
    // Resolves once this window is the one in use; patient changes wait for it (patient-tabs.js).
    let claimed;
    window.oeWindowClaimed = new Promise((resolve) => {
        claimed = resolve;
    });
    const onState = (state) => {
        window.oeWindowState = state;
        if (state === 'active') {
            claimed();
        }
    };
    // No way to find other windows: talk to nobody, and just take over.
    const channel = typeof BroadcastChannel === 'function' ? new BroadcastChannel('openemr-main-window-' + window.site_id_js) : null;
    const handshake = createWindowLock({
        id,
        post: (message) => channel && channel.postMessage(message),
        claim: () => claimOnServer(id),
        lock: (reason) => showLockScreen(reason, function () {
            // Pages of this window are out of date: reload it as the window in use.
            handshake.takeOver().then((claimed) => {
                if (claimed) {
                    window.location.reload();
                }
            });
        }),
        onState,
        login: window.csrf_token_js,
    });
    // request-tagging.js calls this when the server says another window is the one in use.
    window.oeWindowNotInUse = (notSaved = false) => handshake.notInUse(notSaved === true);
    if (channel) {
        channel.onmessage = (event) => handshake.receive(event.data);
    }
    handshake.start((then) => setTimeout(then, channel ? ANSWER_WAIT_MS : 0));
}

// The tabs page (main.php) defines site_id_js; anywhere else (tests) this only exports.
if (typeof window !== 'undefined' && typeof window.site_id_js !== 'undefined') {
    start();
}
