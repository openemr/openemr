/**
 * The task list (templates/tasks/task_list.html.twig): a task's history loaded when its panel is
 * first opened, patient names that open the chart, the patient chooser on the new task form, and
 * filters that apply as soon as they change. Settings come from #task-list's data- attributes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * The URL of a task's history fragment, relative to the task list.
 *
 * @param {string} uuid the task's uuid
 * @returns {string}
 */
export function historyUrl(uuid) {
    return 'tasks.php?' + new URLSearchParams({ view: 'history', uuid: uuid }).toString();
}

/**
 * The path, under interface/, that opens a patient's dashboard. Switching patients from a link
 * needs the CSRF token (PatientSessionUtil::requireCsrfForLinkSwitch).
 *
 * @param {string} pid the patient's pid
 * @param {string} csrf the session's CSRF token
 * @returns {string}
 */
export function chartPath(pid, csrf) {
    return 'patient_file/summary/demographics.php?' + new URLSearchParams({ set_pid: pid, csrf_token_form: csrf }).toString();
}

/**
 * Keeps the session alive across a navigation, as every page in the tabbed layout does.
 *
 * @param {Window} win the page's window
 */
function restoreSession(win) {
    if (win.top && typeof win.top.restoreSession === 'function') {
        win.top.restoreSession();
    }
}

/**
 * Loads a task's history into its panel, once.
 *
 * @param {HTMLElement} body the panel's history element
 * @param {string} uuid the task's uuid
 * @param {Window} win the page's window
 * @returns {Promise<void>}
 */
export async function loadHistory(body, uuid, win) {
    if (body.dataset.loaded === '1') {
        return;
    }
    body.dataset.loaded = '1';
    restoreSession(win);
    try {
        const response = await win.fetch(historyUrl(uuid), { credentials: 'same-origin' });
        if (!response.ok) {
            throw new Error('history ' + response.status);
        }
        // The fragment is rendered and escaped by the server (task_history.html.twig). Parsed, not
        // assigned as HTML: DOMParser runs no scripts and builds the nodes off the page.
        const parsed = new win.DOMParser().parseFromString(await response.text(), 'text/html');
        body.replaceChildren(...parsed.body.childNodes);
    } catch {
        body.dataset.loaded = '';
        body.textContent = body.dataset.error || 'The history could not be loaded.';
    }
}

/**
 * Opens a patient's dashboard: in the tabbed layout's patient tab, or in this window without one.
 *
 * @param {string} pid the patient's pid
 * @param {string} csrf the session's CSRF token
 * @param {string} webroot OpenEMR's web root
 * @param {Window} win the page's window
 */
export function openChart(pid, csrf, webroot, win) {
    restoreSession(win);
    const path = chartPath(pid, csrf);
    const nav = win.top && win.top.left_nav;
    if (nav && typeof nav.loadFrame === 'function') {
        nav.loadFrame('pat2', 'pat', path);
    } else {
        win.location.href = webroot + '/interface/' + path;
    }
}

/**
 * A day some days after the one given, as a date field takes it (YYYY-MM-DD), in local time.
 *
 * @param {Date} from the day to count from
 * @param {number} days how many days on
 * @returns {string}
 */
export function dayAfter(from, days) {
    const day = new Date(from.getFullYear(), from.getMonth(), from.getDate() + days);
    const pad = (n) => String(n).padStart(2, '0');
    return day.getFullYear() + '-' + pad(day.getMonth() + 1) + '-' + pad(day.getDate());
}

/**
 * Wires up the task list in this document.
 *
 * @param {Document} doc the page
 * @param {Window} win its window
 */
export function initTaskList(doc, win) {
    const root = doc.getElementById('task-list');
    if (!root) {
        return;
    }
    const webroot = root.dataset.webroot || '';
    const csrf = root.dataset.csrf || '';

    root.querySelectorAll('form').forEach((form) => {
        form.addEventListener('submit', () => restoreSession(win));
    });
    root.querySelectorAll('[data-task-nav]').forEach((link) => {
        link.addEventListener('click', () => restoreSession(win));
    });

    root.querySelectorAll('[data-task-history]').forEach((button) => {
        button.addEventListener('click', () => {
            const uuid = button.dataset.taskHistory;
            const body = root.querySelector('[data-task-history-body="' + uuid + '"]');
            if (body) {
                loadHistory(body, uuid, win);
            }
            // Opening it is seeing it: the server marks it read as it sends the history.
            const row = root.querySelector('[data-task-row="' + uuid + '"]');
            if (row && row.hasAttribute('data-task-new')) {
                row.classList.remove('font-weight-bold');
                row.removeAttribute('data-task-new');
                row.querySelector('[data-task-new-badge]')?.remove();
            }
        });
    });

    root.querySelectorAll('[data-task-patient]').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            openChart(link.dataset.taskPatient, csrf, webroot, win);
        });
    });

    const filters = root.querySelector('[data-task-filters]');
    if (filters) {
        filters.querySelectorAll('select').forEach((select) => {
            select.addEventListener('change', () => {
                restoreSession(win);
                filters.submit();
            });
        });
    }

    // Snooze shortcuts fill the date for the person to confirm.
    root.querySelectorAll('[data-task-snooze-days]').forEach((button) => {
        button.addEventListener('click', () => {
            const input = button.closest('form')?.querySelector('input[name="until"]');
            if (input) {
                input.value = dayAfter(new Date(), Number(button.dataset.taskSnoozeDays));
            }
        });
    });

    const pid = doc.getElementById('task-pid');
    const name = doc.getElementById('task-patient-name');
    const choose = root.querySelector('[data-task-choose-patient]');
    if (choose && pid && name) {
        // find_patient_popup.php hands the patient chosen to its opener's setpatient().
        win.setpatient = (chosenPid, lname, fname) => {
            pid.value = chosenPid;
            name.value = lname + ', ' + fname;
        };
        choose.addEventListener('click', () => {
            if (typeof win.dlgopen === 'function') {
                // pflag=0: choose a patient only; the popup's "add a new patient" needs a form this page doesn't have.
                win.dlgopen(webroot + '/interface/main/calendar/find_patient_popup.php?pflag=0', '_blank', 650, 400);
            }
        });
    }
    const clear = root.querySelector('[data-task-clear-patient]');
    if (clear && pid && name) {
        clear.addEventListener('click', () => {
            pid.value = '';
            name.value = '';
        });
    }
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initTaskList(document, window);
}
