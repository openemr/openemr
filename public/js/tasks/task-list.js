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

import { wireTabLinks } from './open-tab.js';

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
 *   for the session timeout
 * @param {boolean} [peek] the request doesn't mark the task seen, as for a panel a redraw puts back
 *   rather than one the person opened; the panel is marked peeked, so opening it later loads it
 *   again as seen. A quiet load always peeks.
 * @returns {Promise<boolean>} whether the panel is in place, now or from before
 */
export async function loadDetail(body, uuid, win, quiet = false, peek = quiet) {
    const fresh = body.dataset.loaded !== '1';
    const url = detailUrl(uuid, win.location?.search || '') + (quiet ? '&' + QUIET + '=1' : '') + (quiet || peek ? '&peek=1' : '');
    const loaded = await loadFragment(body, url, win, 'This task could not be loaded.');
    if (loaded && (quiet || peek) && fresh) {
        body.dataset.peeked = '1';
    }
    return loaded;
}

/**
 * Opens a task's panel as the person asked: loads it, or loads it again when the list only
 * peeked at it, so the server marks it seen; then takes the New mark off its row. A panel a
 * redraw has since replaced is left alone.
 *
 * @param {HTMLElement} root #task-list
 * @param {HTMLElement} body the panel's element
 * @param {string} uuid the task's uuid
 * @param {Window} win the page's window
 * @returns {Promise<boolean>} whether the panel is in place and seen
 */
export async function openDetail(root, body, uuid, win) {
    const loaded = await loadDetail(body, uuid, win);
    if (loaded && body.dataset.peeked === '1') {
        // Loaded again off the page and swapped in only once it is in, keeping anything typed into
        // the peeked panel meanwhile; if it fails, the peeked panel stays as it was, typing and all.
        // A second click while it loads waits for the same request.
        if (!seenLoads.has(body)) {
            const seen = body.ownerDocument.createElement('div');
            seenLoads.set(body, loadDetail(seen, uuid, win)
                .then((ok) => (ok ? seen : null))
                .finally(() => seenLoads.delete(body)));
        }
        let seen = await seenLoads.get(body);
        // Shown but not recorded seen: the panel stays peeked, so the next open tries again.
        if (seen?.dataset.unseen === '1') {
            seen = null;
        }
        // A change sent meanwhile redraws the list itself: swapping now could put the note it sent
        // back as unsent typing, so the panel is left to that redraw.
        if (!seen || !isCurrent(root, body, uuid) || root.getAttribute('aria-busy') === 'true') {
            return false;
        }
        // The first of two clicks has already swapped it in.
        if (body.dataset.peeked === '1') {
            const drafts = draftsOf(body, null);
            // As a full redraw does: select2 keeps each list in its cache until it's destroyed.
            destroySelects(body, win);
            body.replaceChildren(...seen.childNodes);
            delete body.dataset.peeked;
            applyDrafts(body, drafts);
        }
    }
    if (!loaded || !isCurrent(root, body, uuid)) {
        return false;
    }
    takeHeldDrafts(body, uuid);
    enhanceSelects(body, win);
    if (body.dataset.unseen === '1') {
        delete body.dataset.unseen;
        body.dataset.peeked = '1';
        return false;
    }
    clearNew(root, uuid);
    return true;
}

/**
 * Typing in the forms of panels a redraw closed, by task, until the panel next loads. The form
 * whose change was sent is never among them (draftsOf leaves it out).
 */
const heldDrafts = new Map();

/**
 * Puts back into a panel just loaded the typing a redraw held for it, once.
 *
 * @param {HTMLElement} body the panel's element
 * @param {string} uuid the task's uuid
 */
function takeHeldDrafts(body, uuid) {
    const fields = heldDrafts.get(uuid);
    if (fields) {
        heldDrafts.delete(uuid);
        applyDrafts(body, { fields, checked: [] });
    }
}

/**
 * Whether a panel is still the one on the page for its task, not one a redraw replaced.
 *
 * @param {HTMLElement} root #task-list
 * @param {HTMLElement} body the panel's element
 * @param {string} uuid the task's uuid
 * @returns {boolean}
 */
function isCurrent(root, body, uuid) {
    return body.isConnected !== false && root.querySelector('[data-task-detail-body="' + uuid + '"]') === body;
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
 * The forms whose unsent typing a redraw keeps: the new task form, a task's note box, and the
 * queues the person works. None carries a task's version, so nothing kept can land on a newer
 * version of a task than the one it was typed against.
 */
const KEPT_FORMS = ['create', 'note', 'queues', 'coverage'];

/**
 * What has been typed, chosen or ticked and not sent in the forms a redraw keeps (all but the one
 * being sent), and the tasks checked for a bulk change. The new task form's patient goes with it:
 * its id is a hidden field and its name a read-only one.
 *
 * @param {HTMLElement} root #task-list
 * @param {HTMLFormElement|null} sent the form being sent, whose fields start over
 * @returns {{fields: Array<{form: string, name: string, value: string, checked?: boolean}>, checked: string[]}}
 */
export function draftsOf(root, sent) {
    const fields = [];
    root.querySelectorAll('form').forEach((form) => {
        const action = hiddenValue(form, 'action');
        if (form === sent || !KEPT_FORMS.includes(action)) {
            return;
        }
        const key = draftKey(form);
        form.querySelectorAll('input, textarea, select').forEach((field) => {
            if (!field.name || field.type === 'hidden') {
                return;
            }
            if (field.type === 'checkbox') {
                if (field.checked !== field.defaultChecked) {
                    fields.push({ form: key, name: field.name, value: field.value, checked: field.checked });
                }
            } else if (changed(field)) {
                fields.push({ form: key, name: field.name, value: field.value });
            }
        });
        // A retired queue or a person who left, left unchosen, stays unchosen through every redraw:
        // none may make it None or "Me, or the queue".
        ['#task-queue', '#task-owner', '#away-by'].forEach((id) => {
            if (form.querySelector(id)?.classList.contains('is-invalid')) {
                fields.push({ form: key, name: id, value: '', unresolved: true });
            }
        });
        const pid = form.querySelector('#task-pid');
        const name = form.querySelector('#task-patient-name');
        // A hidden field's value is its attribute, so the id the page gave is kept in data-start:
        // two patients can share a name, and the id alone says which one was chosen.
        const start = pid?.dataset.start ?? pid?.defaultValue;
        if (pid && name && (pid.value !== start || name.value !== name.defaultValue)) {
            // "No patient" too: an empty id is a choice, not a field to fill from the page.
            fields.push({ form: key, name: '#task-pid', value: pid.value }, { form: key, name: '#task-patient-name', value: name.value });
        }
    });
    // A checked task is kept only at the version it was checked at; one changed meanwhile is left
    // unchecked, so a bulk change can't reach a version the person never saw.
    const checked = [...root.querySelectorAll('[data-task-check]:checked')].map((box) => String(box.value));
    return { fields, checked };
}

/**
 * Puts drafts back into the forms a redraw just filled, and checks again the tasks still at the
 * version they were checked at.
 *
 * @param {HTMLElement} container the element filled
 * @param {{fields: Array<{form: string, name: string, value: string, checked?: boolean}>, checked: string[]}} drafts
 */
export function applyDrafts(container, drafts) {
    container.querySelectorAll('form').forEach((form) => {
        const action = hiddenValue(form, 'action');
        if (!KEPT_FORMS.includes(action)) {
            return;
        }
        const key = draftKey(form);
        drafts.fields.filter((draft) => draft.form === key).forEach((draft) => {
            if (draft.name.startsWith('#')) {
                const field = form.querySelector(draft.name);
                if (field && draft.unresolved) {
                    chooseOption(field, null);
                } else if (field) {
                    field.value = draft.value;
                }
                return;
            }
            const field = [...form.elements].find((element) => element.name === draft.name && element.type !== 'hidden'
                && (draft.checked === undefined || element.value === draft.value));
            if (!field) {
                return;
            }
            if (draft.checked === undefined) {
                // A choice no longer offered (someone who left, a queue retired) isn't swapped for
                // the list's first option: the list waits for the person to choose again.
                if (field.tagName === 'SELECT' && ![...field.options].some((option) => option.value === draft.value)) {
                    chooseOption(field, null);
                } else {
                    field.value = draft.value;
                }
            } else {
                field.checked = draft.checked;
            }
        });
    });
    container.querySelectorAll('[data-task-check]').forEach((box) => {
        if (drafts.checked.includes(String(box.value))) {
            box.checked = true;
        }
    });
}

/**
 * Which form a draft belongs to, matched again after a redraw: its action and task.
 *
 * @param {HTMLFormElement} form
 * @returns {string}
 */
function draftKey(form) {
    return hiddenValue(form, 'action') + '|' + hiddenValue(form, 'uuid');
}

/**
 * A hidden field's value in a form, or '' without one.
 *
 * @param {HTMLFormElement} form
 * @param {string} name
 * @returns {string}
 */
function hiddenValue(form, name) {
    return form.querySelector('input[type="hidden"][name="' + name + '"]')?.value || '';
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

/** The reloads, as seen, of panels the list only peeked at, by the panel on the page. */
const seenLoads = new WeakMap();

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
        // Only the task fragment carries the marker: a session that ended sends the login page
        // instead, which mustn't count as the panel loaded (nor clear New).
        if (!response.ok || response.headers?.get('X-Task-Fragment') !== '1') {
            throw new Error('fragment ' + response.status);
        }
        // The fragment is rendered and escaped by the server (task_history.html.twig,
        // task_detail.html.twig). Parsed, not assigned as HTML: DOMParser runs no scripts and
        // builds the nodes off the page.
        const parsed = new win.DOMParser().parseFromString(await response.text(), 'text/html');
        body.replaceChildren(...parsed.body.childNodes);
        body.dataset.loaded = '1';
        // The server couldn't record it seen: the task stays New until a later open records it.
        if (response.headers.get('X-Task-Seen') === '0') {
            body.dataset.unseen = '1';
        }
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

/**
 * Today on the practice's calendar, as the server's page gave it (data-today), so a shortcut
 * fills a date the form's minimum accepts; the device's day without one.
 *
 * @param {HTMLElement|null} root #task-list
 * @returns {Date}
 */
export function practiceToday(root) {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(root?.dataset.today || '');
    return match ? new Date(Number(match[1]), Number(match[2]) - 1, Number(match[3])) : new Date();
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

/** The notices of a change the server turned down (TaskListController::change()). */
const REFUSED = ['invalid', 'conflict', 'not-allowed', 'not-found'];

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
 *   for, so the panels it reopens don't count as activity for the session timeout, nor mark a task
 *   seen; sent: the form whose change this is, the one form whose unsent typing isn't put back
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
    // The page's own forms that were open (New task, Queues I work, Out of office) stay open, but
    // for the one whose change went through, which the server's page closes and resets.
    const sentIn = options.sent ? options.sent.closest('.collapse[id]') : null;
    const openForms = [...root.querySelectorAll('.collapse.show[id]')]
        .filter((form) => form !== sentIn && !form.hasAttribute('data-task-detail'))
        .map((form) => form.id);
    // Typing in other forms, including any done while the change was being sent, survives the redraw.
    const drafts = draftsOf(root, options.sent || null);
    const scroll = win.scrollY || 0;
    root.dataset.csrf = fresh.dataset.csrf || root.dataset.csrf;
    // The practice's today too: a list redrawn past midnight counts its shortcuts from the new day.
    root.dataset.today = fresh.dataset.today || root.dataset.today || '';
    destroySelects(root, win);
    root.replaceChildren(...fresh.childNodes);
    applyDrafts(root, drafts);
    // A panel's typing waits until a panel for its task has it: the redraw's reload, or, when the
    // panel is closed or that reload fails, the next open.
    drafts.fields.forEach((draft) => {
        const uuid = draft.form.split('|')[1] || '';
        if (uuid !== '') {
            const kept = heldDrafts.get(uuid) || [];
            heldDrafts.set(uuid, [...kept.filter((k) => k.form !== draft.form || k.name !== draft.name), draft]);
        }
    });
    openForms.forEach((id) => {
        const form = root.ownerDocument.getElementById(id);
        if (form && root.contains(form)) {
            form.classList.add('show');
            root.querySelectorAll('[data-target="#' + id + '"]').forEach((button) => button.setAttribute('aria-expanded', 'true'));
        }
    });
    open.forEach((uuid) => {
        const detail = root.querySelector('[data-task-detail="' + uuid + '"]');
        if (detail) {
            detail.classList.add('show');
            root.querySelectorAll('[data-task-open="' + uuid + '"]').forEach((button) => button.setAttribute('aria-expanded', 'true'));
            const body = root.querySelector('[data-task-detail-body="' + uuid + '"]');
            if (body) {
                // Put back by the redraw, not opened again: a peek, so a change someone else made to
                // this task stays New. The task just changed was marked seen by the server as it saved.
                loadDetail(body, uuid, win, options.quiet === true, true).then((loaded) => {
                    if (!loaded || !isCurrent(root, body, uuid)) {
                        return;
                    }
                    takeHeldDrafts(body, uuid);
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
    // More than the server takes at once would leave the rest skipped, the same ones each time.
    const max = Number(form.dataset.taskBulkMax || 0);
    const over = form.querySelector('[data-task-bulk-over]');
    if (over) {
        over.hidden = !(max > 0 && count > max);
    }
    form.querySelectorAll('button[type="submit"]').forEach((button) => {
        button.disabled = max > 0 && count > max;
    });
    const op = form.querySelector('select[name="op"]')?.value || '';
    form.querySelectorAll('[data-task-bulk-for]').forEach((field) => {
        const shown = field.dataset.taskBulkFor.split(' ').includes(op);
        field.hidden = !shown;
        // Disabled too: a hidden field left with a stale value would still be validated and sent.
        field.disabled = !shown;
        // Snooze needs its date: without one the server would skip every task checked.
        if (field.name === 'until') {
            field.required = shown;
        }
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
    chooseOption(doc.getElementById('task-queue'), chosen.dataset.queue || '');
    set('task-recurrence', chosen.dataset.recurrence || '');
    const days = chosen.dataset.dueDays;
    set('task-due', days === undefined || days === '' ? '' : dayAfter(practiceToday(doc.getElementById('task-list')), Number(days)));
}

/**
 * Turns off the list's submit buttons while a change is on its way, and marks the list busy. The
 * form being sent is held too, read-only: what it sent is already taken, and typing added now
 * would be lost when the redraw starts the form over.
 *
 * @param {HTMLElement} root #task-list
 * @param {HTMLFormElement|null} [sent] the form being sent
 * @returns {function(): void} turns back on what it turned off, and clears the mark
 */
export function holdButtons(root, sent = null) {
    const held = [...root.querySelectorAll('button:not([type]), button[type="submit"], input[type="submit"]')]
        .filter((button) => !button.disabled);
    held.forEach((button) => {
        button.disabled = true;
    });
    // Read-only rather than disabled, for typed fields: a disabled field's focus is lost. Checkboxes,
    // radio buttons and lists ignore read-only, so they are disabled.
    const ticked = 'input[type="checkbox"], input[type="radio"]';
    // The form's own fields, which include those outside it that name it (the rows' checkboxes name
    // the bulk form); and while a bulk change is on its way, Check them all too.
    const fields = sent ? [...sent.elements].filter((field) => field.matches('input:not([type="hidden"]), textarea, select')) : [];
    if (sent && sent.matches('[data-task-bulk]')) {
        fields.push(...root.querySelectorAll('[data-task-check-all]'));
    }
    const frozen = fields.filter((field) => field.matches('input, textarea') && !field.matches(ticked) && !field.readOnly && !field.disabled);
    const locked = fields.filter((field) => field.matches('select, ' + ticked) && !field.disabled);
    frozen.forEach((field) => {
        field.readOnly = true;
    });
    locked.forEach((field) => {
        field.disabled = true;
    });
    root.setAttribute('aria-busy', 'true');
    return () => {
        held.forEach((button) => {
            button.disabled = false;
        });
        frozen.forEach((field) => {
            field.readOnly = false;
        });
        locked.forEach((field) => {
            field.disabled = false;
        });
        root.removeAttribute('aria-busy');
    };
}

/**
 * Chooses an option in a list of the new task form, such as a template's queue. One no longer
 * offered (a queue retired since the template was saved, a person who left) isn't swapped for
 * another: the list is left with nothing chosen and the form won't send until the person chooses,
 * rather than the task quietly going to its creator.
 *
 * @param {HTMLSelectElement|null} queue the list
 * @param {?string} wanted the option's value, '' for none, or null for one known to be gone
 */
function chooseOption(queue, wanted) {
    if (!queue) {
        return;
    }
    const offered = wanted !== null && [...queue.options].some((option) => option.value === wanted);
    const settle = () => {
        queue.setCustomValidity?.('');
        queue.classList.remove('is-invalid');
    };
    if (offered) {
        queue.value = wanted;
        settle();
        return;
    }
    queue.selectedIndex = -1;
    queue.setCustomValidity?.(queue.dataset.retired || 'Choose again');
    queue.classList.add('is-invalid');
    queue.addEventListener('change', settle, { once: true });
    // A Select2 list reports a choice as a jQuery event, which a native listener doesn't hear.
    const $ = queue.ownerDocument?.defaultView?.jQuery;
    if (typeof $ === 'function') {
        $(queue).one('change', settle);
    }
}

/**
 * Takes select2 off the lists a redraw is about to replace, so its cached instances go with them.
 *
 * @param {HTMLElement} root #task-list
 * @param {Window} win the page's window
 */
function destroySelects(root, win) {
    const $ = win.jQuery;
    if (typeof $ !== 'function' || !$.fn || typeof $.fn.select2 !== 'function') {
        return;
    }
    $(root).find('select.task-select').each(function () {
        if ($(this).data('select2')) {
            $(this).select2('destroy');
        }
    });
}

/**
 * Puts the cursor in a form's first field that takes input.
 *
 * @param {HTMLElement} panel the panel holding the form
 */
export function focusFirstField(panel) {
    const field = panel.querySelector('select:not([hidden]):not([disabled]), textarea:not([disabled]), input:not([type="hidden"]):not([readonly]):not([disabled])');
    if (field && typeof field.focus === 'function') {
        field.focus();
    }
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
            // In a stacked form the box fills its column, under its label, as the plain lists beside
            // it do; sized to its text, it sat next to its label instead. Inline forms keep that size.
            const width = $(this).closest('.form-inline').length ? 'style' : '100%';
            $(this).select2({ theme: 'bootstrap4', width: width, dropdownAutoWidth: true });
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
 *   for the session timeout); whether a change has been sent since, so this older answer is
 *   dropped; and the form whose change this is, whose typing starts over unless the server
 *   turned the change down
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
    // A change the server turned down keeps what was typed in its form, to correct and send again.
    const notice = response.url ? new URL(response.url, win.location.href).searchParams.get('notice') : null;
    const sent = REFUSED.includes(notice || '') ? null : options.sent || null;
    if (!swapIn(root, html, win, options.closing || [], { quiet: options.unlessBusy !== undefined, sent })) {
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
 * Opens the new task form and puts the cursor in its first field. Already open, Bootstrap sends no
 * shown event, so the field is focused here. A form whose patient was changed from the one the
 * page was opened for is left alone, so the caller can load a fresh one for its own patient.
 *
 * @param {Document} doc the task list
 * @param {Window} win its window
 * @returns {boolean} whether the form was opened for the patient the page was opened for
 */
export function openNewTaskForm(doc, win) {
    const form = doc.getElementById('task-new');
    const pid = doc.getElementById('task-pid');
    if (!form || (pid && pid.value !== (pid.dataset.start ?? ''))) {
        return false;
    }
    if (form.classList.contains('show')) {
        focusFirstField(form);
    } else if (typeof win.jQuery === 'function') {
        // The shown listener initTaskList() adds puts the cursor in it.
        win.jQuery(form).collapse('show');
    }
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
    // For the dashboard's New task link, which reaches this page across the tabs (tasks-card.js).
    win.openNewTaskForm = () => openNewTaskForm(doc, win);
    const webroot = root.dataset.webroot || '';

    // Links to a result, the portal dashboard or the app submissions open in their own tab.
    wireTabLinks(root, win);

    // Opening the new task form puts the cursor in its first field, ready to type.
    if (typeof win.jQuery === 'function') {
        win.jQuery(root).on('shown.bs.collapse', '#task-new', function (event) {
            if (event.target === this) {
                focusFirstField(this);
            }
        });
    }
    // Loaded with the form already open (a New task link, new=1), Bootstrap sends no shown event.
    const newTask = doc.getElementById('task-new');
    if (newTask && newTask.classList.contains('show')) {
        focusFirstField(newTask);
    }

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
    // One change at a time: while one is on its way, the list's buttons are off and another submit
    // sends nothing. Each change's answer is then the one that redraws the list, so what the person
    // typed is never lost to, or restored over, another change's answer.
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
        if (sending > 0) {
            return;
        }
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
        // Marks the form on its way, so controls that would change it hold off until it's back.
        form.setAttribute('data-task-sending', '');
        const paused = holdButtons(root, form);
        refreshFrom(root, win, target, { method: 'POST', body }, { closing, stale: since(), sent: form })
            .finally(() => {
                sending--;
                form.removeAttribute('data-task-sending');
                // The redraw brings new buttons; a list left in place gets its own back.
                paused();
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
            // Closing it isn't opening it: a panel shown, or on its way, is left to collapse.
            const row = root.querySelector('[data-task-detail="' + uuid + '"]');
            const closing = row ? row.classList.contains('show') || row.classList.contains('collapsing') : false;
            if (body && !closing) {
                // Opened is seen: the server marks it read as it sends the panel.
                openDetail(root, body, uuid, win);
            }
            return;
        }
        const patient = target.closest('[data-task-patient]');
        if (patient) {
            event.preventDefault();
            openChart(patient.dataset.taskPatient, root.dataset.csrf || '', webroot, win);
            return;
        }
        // A form on its way is sent as it stood: its snooze shortcuts and the new task's patient
        // buttons don't change it under the request, and the redraw would undo them anyway. Other
        // forms' controls work as usual.
        const snooze = target.closest('[data-task-snooze-days]');
        if (snooze) {
            if (snooze.closest('form')?.hasAttribute('data-task-sending')) {
                return;
            }
            // Snooze shortcuts fill the date for the person to confirm.
            const input = snooze.closest('form')?.querySelector('input[name="until"]');
            if (input) {
                input.value = dayAfter(practiceToday(root), Number(snooze.dataset.taskSnoozeDays));
            }
            return;
        }
        if (creating() && target.closest('[data-task-choose-patient], [data-task-clear-patient]')) {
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
            // No more than the server takes at once: the first that many, in the list's order.
            const max = Number(root.querySelector('[data-task-bulk]')?.dataset.taskBulkMax || 0);
            root.querySelectorAll('[data-task-check]').forEach((box, index) => {
                box.checked = target.checked && (max <= 0 || index < max);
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

    /** Whether the new-task form, which holds the patient chosen, is on its way. */
    const creating = () => doc.getElementById('task-pid')?.closest('form')?.hasAttribute('data-task-sending') === true;

    // find_patient_popup.php hands the patient chosen to its opener's setpatient().
    win.setpatient = (chosenPid, lname, fname) => {
        // A patient chosen while a new task is on its way doesn't change the one sent.
        if (creating()) {
            return;
        }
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
        // One background refresh at a time: a slow one finishing after a later one would put an
        // older list back.
        let refreshing = false;
        win.setInterval(() => {
            if (!refreshing && doc.visibilityState === 'visible' && sending === 0 && !isBusy(root, doc)) {
                // Quiet: a list left open on the screen doesn't keep its session from timing out.
                const url = new URL(win.location.href);
                url.searchParams.set(QUIET, '1');
                refreshing = true;
                refreshFrom(root, win, url.href, {}, { unlessBusy: doc, stale: since() }).catch(() => {
                    // Tried again at the next interval.
                }).finally(() => {
                    refreshing = false;
                });
            }
        }, REFRESH_MS);
    }
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initTaskList(document, window);
}
