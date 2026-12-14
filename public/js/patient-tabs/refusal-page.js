/**
 * The short pages the server sends instead of a page a patient tab asked for
 * (templates/patient_tabs/): "too many patients open" (limit_reached) and
 * "not saved" (not_saved). Each tells the main window, and its Go Back button
 * steps back.
 *
 * The page's body says which it is: data-patient-tab-refusal is "limit",
 * "not-saved" (a not-saved page names its patient tab in data-patient-tab), or
 * "window" (a form from a window no longer in use: that window locks).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Whether a refused page should step back on its own: when a page in this
 * same frame linked here, so the frame (and its tab) is as it was. A frame
 * opened from the main window has no page of its own to go back to.
 *
 * @param {object} page
 * @param {string} page.referrer document.referrer
 * @param {string} page.origin this page's origin
 * @param {number} page.historyLength window.history.length
 * @returns {boolean}
 */
export function shouldStepBack({ referrer, origin, historyLength }) {
    let from;
    try {
        from = new URL(referrer);
    } catch (e) {
        return false;
    }
    return from.origin === origin && !from.pathname.endsWith('/interface/main/tabs/main.php') && historyLength > 1;
}

/**
 * The main window's function by name, or null (none, or another origin's).
 *
 * @param {Window} win
 * @param {string} name
 * @returns {?Function}
 */
function mainWindowFunction(win, name) {
    try {
        return typeof win.top[name] === 'function' ? win.top[name] : null;
    } catch (e) {
        return null;
    }
}

/**
 * @param {Window} win
 */
export function startRefusalPage(win) {
    const body = win.document.body;
    const back = win.document.querySelector('[data-patient-tab-back]');
    if (back) {
        back.addEventListener('click', () => win.history.back());
    }
    if (body.dataset.patientTabRefusal === 'limit') {
        const show = mainWindowFunction(win, 'showPatientLimit');
        if (show) {
            show();
        }
        if (shouldStepBack({ referrer: win.document.referrer, origin: win.location.origin, historyLength: win.history.length })) {
            win.history.back();
        }
    } else if (body.dataset.patientTabRefusal === 'window') {
        // The lock screen covers this page, so it says itself that this wasn't saved.
        const lock = mainWindowFunction(win, 'oeWindowNotInUse');
        if (lock) {
            lock(true);
        }
    } else if (body.dataset.patientTabRefusal === 'not-saved') {
        const note = mainWindowFunction(win, 'notePatientTabRefusal');
        if (note) {
            note(body.dataset.patientTab);
        }
    }
}

if (typeof window !== 'undefined' && window.document.body && window.document.body.dataset.patientTabRefusal) {
    startRefusalPage(window);
}
