/**
 * The task list (templates/tasks/task_list.html.twig): a task's history loaded when its panel is
 * first opened, patient names that open the chart, the patient chooser on the new task form,
 * filters that apply as soon as they change, changes saved without leaving the page, bulk changes
 * to the checked tasks, searchable assignee lists, the last view remembered, and a list that
 * refreshes itself while no one is typing. Settings come from #task-list's data- attributes.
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
    await loadFragment(body, historyUrl(uuid), win, 'The history could not be loaded.');
}

/**
 * The URL of the panel under a task, posting back to the view the list shows.
 *
 * @param {string} uuid the task's uuid
 * @param {string} search the list's query string
 * @returns {string}
 */
export function detailUrl(uuid, search) {
    const params = new URLSearchParams(viewQuery(search));
    params.set('view', 'detail');
    params.set('uuid', uuid);
    return 'tasks.php?' + params.toString();
}

/**
 * Loads the panel under a task (its history and the forms that change it), once.
 *
 * @param {HTMLElement} body the panel's element
 * @param {string} uuid the task's uuid
 * @param {Window} win the page's window
 * @param {boolean} [quiet] for a refresh nobody asked for: the request doesn't count as activity
 *   that keeps the session from timing out
 * @returns {Promise<boolean>} whether the panel is in place, now or from before
 */
export async function loadDetail(body, uuid, win, quiet = false) {
    const url = detailUrl(uuid, win.location?.search || '') + (quiet ? '&' + QUIET + '=1' : '');
    return loadFragment(body, url, win, 'This task could not be loaded.');
}

/**
 * Takes the New mark off a task's row, once its panel has loaded: the server marked it read as it
 * sent the panel.
 *
 * @param {HTMLElement} root #task-list
 * @param {string} uuid the task's uuid
 */
function clearNew(root, uuid) {
    const row = root.querySelector('[data-task-row="' + uuid + '"]');
    if (row && row.hasAttribute('data-task-new')) {
        row.classList.remove('font-weight-bold');
        row.removeAttribute('data-task-new');
        row.querySelector('[data-task-new-badge]')?.remove();
    }
}

/**
 * What has been typed, chosen or checked and not sent, in every form but the one being sent, so
 * a redraw can put it back. A form is known by its action and task; a field by its name.
 *
 * @param {HTMLElement} root #task-list
 * @param {HTMLFormElement|null} sent the form being sent, whose fields start over
 * @returns {{fields: Array<{form: string, name: string, value: string}>, checked: string[]}}
 */
export function draftsOf(root, sent) {
    const fields = [];
    root.querySelectorAll('form').forEach((form) => {
        if (form === sent) {
            return;
        }
        const key = formKey(form);
        form.querySelectorAll('input[type="text"], input[type="search"], input[type="date"], input[type="number"], textarea, select').forEach((field) => {
            if (field.name && field.type !== 'hidden' && changed(field)) {
                fields.push({ form: key, name: field.name, value: field.value });
            }
        });
    });
    // A checked task is known by its uuid: its version may have moved with the change being sent.
    const checked = [...root.querySelectorAll('[data-task-check]:checked')].map((box) => String(box.value).split(':')[0]);
    return { fields, checked };
}

/**
 * Puts drafts back into the forms and checkboxes within an element that a redraw just filled.
 *
 * @param {HTMLElement} container the element filled
 * @param {{fields: Array<{form: string, name: string, value: string}>, checked: string[]}} drafts
 */
export function applyDrafts(container, drafts) {
    container.querySelectorAll('form').forEach((form) => {
        const key = formKey(form);
        drafts.fields.filter((draft) => draft.form === key).forEach((draft) => {
            const field = [...form.elements].find((element) => element.name === draft.name);
            if (field) {
                field.value = draft.value;
            }
        });
    });
    container.querySelectorAll('[data-task-check]').forEach((box) => {
        if (drafts.checked.includes(String(box.value).split(':')[0])) {
            box.checked = true;
        }
    });
}

/**
 * A form's identity across redraws: what it does and to which task.
 *
 * @param {HTMLFormElement} form
 * @returns {string}
 */
function formKey(form) {
    const value = (name) => form.querySelector('input[type="hidden"][name="' + name + '"]')?.value || '';
    return value('action') + '|' + value('uuid');
}

/**
 * Whether a field holds something other than what the page gave it.
 *
 * @param {HTMLInputElement|HTMLTextAreaElement|HTMLSelectElement} field
 * @returns {boolean}
 */
function changed(field) {
    if (field.tagName !== 'SELECT') {
        return field.value !== field.defaultValue;
    }
    const options = [...field.options];
    const start = options.find((option) => option.defaultSelected) || options[0];
    return start !== undefined && field.value !== start.value;
}

/** The fragment requests under way, by the element each fills. */
const pendingFragments = new WeakMap();

/**
 * Fetches a fragment the server rendered into an element, once.
 *
 * @param {HTMLElement} body where it goes
 * @param {string} url where it comes from
 * @param {Window} win the page's window
 * @param {string} fallback what to say if it can't be loaded and the element names nothing better
 * @returns {Promise<boolean>} whether the fragment is in place, now or from before
 */
function loadFragment(body, url, win, fallback) {
    if (body.dataset.loaded === '1') {
        return Promise.resolve(true);
    }
    // A second click while it loads waits for the same request rather than starting another.
    if (!pendingFragments.has(body)) {
        pendingFragments.set(body, fetchFragment(body, url, win, fallback).finally(() => pendingFragments.delete(body)));
    }
    return pendingFragments.get(body);
}


/**
 * Fetches a fragment into its element, and marks it loaded only once it is in.
 *
 * @param {HTMLElement} body where it goes
 * @param {string} url where it comes from
 * @param {Window} win the page's window
 * @param {string} fallback what to say if it can't be loaded and the element names nothing better
 * @returns {Promise<boolean>} whether it loaded
 */
async function fetchFragment(body, url, win, fallback) {
    restoreSession(win);
    try {
        const response = await win.fetch(url, { credentials: 'same-origin' });
        if (!response.ok) {
            throw new Error('fragment ' + response.status);
        }
        // The fragment is rendered and escaped by the server (task_history.html.twig,
        // task_detail.html.twig). Parsed, not assigned as HTML: DOMParser runs no scripts and
        // builds the nodes off the page.
        const parsed = new win.DOMParser().parseFromString(await response.text(), 'text/html');
        body.replaceChildren(...parsed.body.childNodes);
        body.dataset.loaded = '1';
        return true;
    } catch {
        body.textContent = body.dataset.error || fallback;
        return false;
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

/** Where the last view of the list is kept in this browser, as its query string. */
export const VIEW_KEY = 'openemr.tasks.view';

/** How often the list refreshes itself while left alone. */
export const REFRESH_MS = 120000;

/** The parameter that keeps a background request from counting as activity for the session timeout. */
const QUIET = 'skip_timeout_reset';

/**
 * Query parameters that describe one moment, not a view: a notice and the counts that go with it,
 * and a background refresh's opt-out of the session timeout.
 */
const MOMENTARY = ['notice', 'done', 'skipped', 'new', QUIET];

/**
 * The query string of a view without its momentary parameters, so it can be kept and reloaded.
 *
 * @param {string} search a location's search, with or without its leading ?
 * @returns {string} the view's query string with a leading ?, or '' for the default view
 */
export function viewQuery(search) {
    const params = new URLSearchParams(search);
    MOMENTARY.forEach((key) => params.delete(key));
    const query = params.toString();
    return query === '' ? '' : '?' + query;
}

/**
 * Reads the kept view, or '' when there is none or the browser keeps nothing (storage can throw).
 *
 * @param {Storage|undefined} storage
 * @returns {string}
 */
export function savedView(storage) {
    try {
        return storage?.getItem(VIEW_KEY) || '';
    } catch {
        return '';
    }
}

/**
 * Keeps the view for next time, without its patient or search; a browser that keeps nothing is left alone.
 *
 * @param {Storage|undefined} storage
 * @param {string} search the view's query string
 */
export function keepView(storage, search) {
    // A patient or a search is for this visit; the view is which tasks, filtered and ordered how.
    const params = new URLSearchParams(viewQuery(search));
    params.delete('pid');
    params.delete('q');
    const view = params.toString();
    try {
        storage?.setItem(VIEW_KEY, view === '' ? '' : '?' + view);
    } catch {
        // Nothing kept: the list opens on the inbox next time.
    }
}

/**
 * Whether the person is in the middle of something the refresh would throw away: typing in a
 * field, a value typed but not saved, or tasks checked for a bulk change.
 *
 * @param {HTMLElement} root #task-list
 * @param {Document} doc the page
 * @returns {boolean}
 */
export function isBusy(root, doc) {
    const active = doc.activeElement;
    if (active && root.contains(active) && ['INPUT', 'TEXTAREA', 'SELECT'].includes(active.tagName)) {
        return true;
    }
    if (root.querySelector('[data-task-check]:checked')) {
        return true;
    }
    const typed = [...root.querySelectorAll('input[type="text"], input[type="search"], input[type="date"], input[type="number"], textarea')]
        .some((field) => field.value !== field.defaultValue);
    const ticked = [...root.querySelectorAll('input[type="checkbox"]:not([data-task-check]):not([data-task-check-all])')]
        .some((box) => box.checked !== box.defaultChecked);
    // A list with no option marked selected starts on its first one.
    const chosen = [...root.querySelectorAll('select')].some((select) => {
        const options = [...select.options];
        if (select.multiple) {
            return options.some((option) => option.selected !== option.defaultSelected);
        }
        const start = options.find((option) => option.defaultSelected) || options[0];
        return start !== undefined && select.value !== start.value;
    });
    return typed || ticked || chosen;
}

/**
 * Puts a freshly rendered list in place of the one on the page, keeping the panels that were
 * open and the scroll position. The HTML is the server's own page (task_list.html.twig, escaped
 * there), parsed off the page by DOMParser, which runs no scripts.
 *
 * @param {HTMLElement} root #task-list
 * @param {string} html the whole page the server sent
 * @param {Window} win the page's window
 * @param {string[]} [closing] panels to leave closed, as for a task just marked as new: opening it would see it again
 * @param {{quiet?: boolean, sent?: HTMLFormElement|null}} [options] quiet: a refresh nobody asked
 *   for, so the panels it reopens don't count as activity for the session timeout; sent: the form
 *   whose change this is, the one form whose unsent typing isn't put back
 * @returns {boolean} whether the page had a list to put in
 */
export function swapIn(root, html, win, closing = [], options = {}) {
    const parsed = new win.DOMParser().parseFromString(html, 'text/html');
    const fresh = parsed.getElementById('task-list');
    if (!fresh) {
        return false;
    }
    const open = [...root.querySelectorAll('[data-task-detail].show')]
        .map((row) => row.dataset.taskDetail)
        .filter((uuid) => !closing.includes(uuid));
    // Typing in other forms, including any done while the change was being sent, survives the redraw.
    const drafts = draftsOf(root, options.sent || null);
    const scroll = win.scrollY || 0;
    root.dataset.csrf = fresh.dataset.csrf || root.dataset.csrf;
    root.replaceChildren(...fresh.childNodes);
    applyDrafts(root, drafts);
    open.forEach((uuid) => {
        const detail = root.querySelector('[data-task-detail="' + uuid + '"]');
        if (detail) {
            detail.classList.add('show');
            const body = root.querySelector('[data-task-detail-body="' + uuid + '"]');
            if (body) {
                loadDetail(body, uuid, win, options.quiet === true).then((loaded) => {
                    if (loaded) {
                        applyDrafts(body, drafts);
                        clearNew(root, uuid);
                    }
                    enhanceSelects(body, win);
                });
            }
        }
    });
    if (typeof win.scrollTo === 'function') {
        win.scrollTo(0, scroll);
    }
    return true;
}

/**
 * Shows the bulk form's fields for the change chosen, and how many tasks are checked.
 *
 * @param {HTMLElement} root #task-list
 */
export function updateBulk(root) {
    const form = root.querySelector('[data-task-bulk]');
    if (!form) {
        return;
    }
    const count = root.querySelectorAll('[data-task-check]:checked').length;
    const counter = form.querySelector('[data-task-bulk-count]');
    if (counter) {
        counter.textContent = String(count);
    }
    const op = form.querySelector('select[name="op"]')?.value || '';
    form.querySelectorAll('[data-task-bulk-for]').forEach((field) => {
        const shown = field.dataset.taskBulkFor.split(' ').includes(op);
        field.hidden = !shown;
        // Disabled too: a hidden field left with a stale value would still be validated and sent.
        field.disabled = !shown;
        // A select2-enhanced list hides its select and shows its own box next to it.
        const box = field.nextElementSibling;
        if (box && box.classList && box.classList.contains('select2')) {
            box.hidden = !shown;
        }
    });
}

/**
 * Fills the new task form from the template chosen: what it asks for, priority, queue, due date
 * (that many days from today) and repeat. A blank choice leaves the form as it is.
 *
 * @param {HTMLSelectElement} picker the template list
 * @param {Document} doc the page
 */
export function applyTemplate(picker, doc) {
    const chosen = picker.selectedOptions && picker.selectedOptions[0];
    if (!chosen || chosen.value === '') {
        return;
    }
    const set = (id, value) => {
        const field = doc.getElementById(id);
        if (field) {
            field.value = value;
        }
    };
    set('task-description', chosen.dataset.description || '');
    set('task-priority', chosen.dataset.priority || 'routine');
    set('task-queue', chosen.dataset.queue || '');
    set('task-recurrence', chosen.dataset.recurrence || '');
    const days = chosen.dataset.dueDays;
    set('task-due', days === undefined || days === '' ? '' : dayAfter(new Date(), Number(days)));
}

/**
 * Makes the assignee lists searchable with select2, where the page loaded it.
 *
 * @param {HTMLElement} root #task-list, or a panel just loaded into it
 * @param {Window} win the page's window
 */
function enhanceSelects(root, win) {
    const $ = win.jQuery;
    if (typeof $ !== 'function' || !$.fn || typeof $.fn.select2 !== 'function') {
        return;
    }
    $(root).find('select.task-select').each(function () {
        if (!$(this).data('select2')) {
            $(this).select2({ theme: 'bootstrap4', width: 'style', dropdownAutoWidth: true });
        }
    });
}

/**
 * Fetches a list page and puts it in place, or goes there the ordinary way if that fails.
 *
 * @param {HTMLElement} root #task-list
 * @param {Window} win the page's window
 * @param {string} url the page to fetch
 * @param {RequestInit} init how to fetch it
 * @param {{closing?: string[], unlessBusy?: Document, stale?: function(): boolean, sent?: HTMLFormElement}} [options]
 *   panels to leave closed; for a refresh nobody asked for, the page to check again before putting
 *   the list in, so a draft begun meanwhile is kept (it also goes quietly, not counting as activity
 *   for the session timeout); whether a newer request has started since, so this older answer is
 *   dropped; and the form whose change this is
 * @returns {Promise<boolean>} whether the list was put in place
 */
async function refreshFrom(root, win, url, init, options = {}) {
    restoreSession(win);
    const response = await win.fetch(url, Object.assign({ credentials: 'same-origin' }, init));
    if (!response.ok) {
        throw new Error('task list ' + response.status);
    }
    const html = await response.text();
    if (options.stale && options.stale()) {
        return false;
    }
    if (options.unlessBusy && isBusy(root, options.unlessBusy)) {
        return false;
    }
    if (!swapIn(root, html, win, options.closing || [], { quiet: options.unlessBusy !== undefined, sent: options.sent || null })) {
        throw new Error('task list missing');
    }
    // The address shows the view, not the notice, so reloading doesn't repeat it.
    if (response.url && win.history && typeof win.history.replaceState === 'function') {
        const at = new URL(response.url, win.location.href);
        win.history.replaceState(null, '', at.pathname + viewQuery(at.search));
    }
    enhanceSelects(root, win);
    updateBulk(root);
    return true;
}

/**
 * Wires up the task list in this document. Handlers sit on #task-list itself, so they keep
 * working when a refresh puts a new list inside it.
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

    // Opened with no view named, the list reopens the last one this browser used.
    const storage = (() => {
        try {
            return win.localStorage;
        } catch {
            return undefined;
        }
    })();
    const search = win.location.search || '';
    if (search === '' && savedView(storage) !== '' && typeof win.location.replace === 'function') {
        win.location.replace('tasks.php' + savedView(storage));
        return;
    }
    keepView(storage, search);

    // Each change sent takes the next number. An answer from before the latest change is dropped,
    // so a slow refresh can't put back the list as it was before a save; no refresh starts while a
    // change is on its way.
    let latest = 0;
    let sending = 0;
    const since = () => {
        const mine = latest;
        return () => mine !== latest;
    };

    // Changes post in the background and the list redraws in place; without fetch, the form posts as usual.
    root.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form || form.tagName !== 'FORM') {
            return;
        }
        // Read from the attributes: the forms carry an input named action, which hides form.action.
        if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post' || typeof win.fetch !== 'function') {
            restoreSession(win);
            return;
        }
        event.preventDefault();
        const FormDataClass = win.FormData || FormData;
        const body = new FormDataClass(form, event.submitter);
        // Marking tasks as new closes their panels: reopening one would see the task again.
        let closing = [];
        if (body.get('action') === 'unseen') {
            closing = [String(body.get('uuid') || '')];
        } else if (body.get('action') === 'bulk' && body.get('op') === 'unseen') {
            closing = body.getAll('tasks[]').map((item) => String(item).split(':')[0]);
        }
        const target = new URL(form.getAttribute('action') || '', win.location.href).href;
        latest++;
        sending++;
        refreshFrom(root, win, target, { method: 'POST', body }, { closing, stale: since(), sent: form })
            .finally(() => {
                sending--;
            })
            .catch(() => {
                // The change may have been saved before the failure, so it isn't posted again:
                // the list is reloaded to show where things stand.
                restoreSession(win);
                win.location.assign(win.location.href);
            });
    });

    root.addEventListener('click', (event) => {
        const target = event.target;
        if (!target || typeof target.closest !== 'function') {
            return;
        }
        if (target.closest('[data-task-nav]')) {
            restoreSession(win);
            return;
        }
        const opener = target.closest('[data-task-open]');
        if (opener) {
            const uuid = opener.dataset.taskOpen;
            const body = root.querySelector('[data-task-detail-body="' + uuid + '"]');
            if (body) {
                loadDetail(body, uuid, win).then((loaded) => {
                    if (!loaded) {
                        return;
                    }
                    enhanceSelects(body, win);
                    // Opened is seen: the server marked it read as it sent the panel.
                    clearNew(root, uuid);
                });
            }
            return;
        }
        const patient = target.closest('[data-task-patient]');
        if (patient) {
            event.preventDefault();
            openChart(patient.dataset.taskPatient, root.dataset.csrf || '', webroot, win);
            return;
        }
        const snooze = target.closest('[data-task-snooze-days]');
        if (snooze) {
            // Snooze shortcuts fill the date for the person to confirm.
            const input = snooze.closest('form')?.querySelector('input[name="until"]');
            if (input) {
                input.value = dayAfter(new Date(), Number(snooze.dataset.taskSnoozeDays));
            }
            return;
        }
        if (target.closest('[data-task-choose-patient]') && typeof win.dlgopen === 'function') {
            // pflag=0: choose a patient only; the popup's "add a new patient" needs a form this page doesn't have.
            win.dlgopen(webroot + '/interface/main/calendar/find_patient_popup.php?pflag=0', '_blank', 650, 400);
            return;
        }
        if (target.closest('[data-task-clear-patient]')) {
            const pid = doc.getElementById('task-pid');
            const name = doc.getElementById('task-patient-name');
            if (pid && name) {
                pid.value = '';
                name.value = '';
            }
        }
    });

    root.addEventListener('change', (event) => {
        const target = event.target;
        if (!target || typeof target.matches !== 'function') {
            return;
        }
        if (target.matches('[data-task-check-all]')) {
            root.querySelectorAll('[data-task-check]').forEach((box) => {
                box.checked = target.checked;
            });
        }
        if (target.matches('[data-task-check], [data-task-check-all], [data-task-bulk] select[name="op"]')) {
            updateBulk(root);
            return;
        }
        if (target.matches('[data-task-template]')) {
            applyTemplate(target, doc);
            return;
        }
        const filters = target.closest('[data-task-filters]');
        if (filters && target.tagName === 'SELECT') {
            restoreSession(win);
            filters.submit();
        }
    });

    // find_patient_popup.php hands the patient chosen to its opener's setpatient().
    win.setpatient = (chosenPid, lname, fname) => {
        const pid = doc.getElementById('task-pid');
        const name = doc.getElementById('task-patient-name');
        if (pid && name) {
            pid.value = chosenPid;
            name.value = lname + ', ' + fname;
        }
    };

    enhanceSelects(root, win);
    updateBulk(root);

    // Left alone, the list keeps itself current; nothing is fetched while someone is mid-change.
    if (typeof win.setInterval === 'function' && typeof win.fetch === 'function') {
        win.setInterval(() => {
            if (doc.visibilityState === 'visible' && sending === 0 && !isBusy(root, doc)) {
                // Quiet: a list left open on the screen doesn't keep its session from timing out.
                const url = new URL(win.location.href);
                url.searchParams.set(QUIET, '1');
                refreshFrom(root, win, url.href, {}, { unlessBusy: doc, stale: since() }).catch(() => {
                    // Tried again at the next interval.
                });
            }
        }, REFRESH_MS);
    }
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initTaskList(document, window);
}
