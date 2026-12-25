/**
 * @jest-environment jsdom
 */

/**
 * The task list (public/js/tasks/task-list.js) and the dashboard's Tasks card
 * (public/js/tasks/tasks-card.js): a task's history loaded once when its panel opens, patient
 * names that open the chart with the CSRF token a patient switch needs, the patient chooser,
 * filters that apply on change, the remembered view, the bulk form, a list redrawn in place without
 * losing open panels, card links that open the Tasks tab, and links to other pages that open in
 * their own OpenEMR tab rather than a new browser tab.
 *
 * Run with: npm run test:js -- tests/js/task-list.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import {
    applyDrafts, applyTemplate, chartPath, focusFirstField, dayAfter, practiceToday, detailUrl, draftsOf, holdButtons, openDetail, historyUrl, initTaskList, isBusy, openNewTaskForm, keepView, loadHistory, openChart, savedView, swapIn, updateBulk, viewQuery, VIEW_KEY,
} from '../../public/js/tasks/task-list.js';
import { initTasksCard, openTasksTab, TASKS_TAB } from '../../public/js/tasks/tasks-card.js';
import { openInTab, wireTabLinks } from '../../public/js/tasks/open-tab.js';

/**
 * A task panel as the server sends it: marked as the fragment, and seen unless told otherwise.
 *
 * @param {string} html the panel
 * @param {boolean} [seen] whether the server recorded it seen
 * @returns {object} a fetch response
 */
function fragment(html, seen = true) {
    const headers = { 'X-Task-Fragment': '1', 'X-Task-Seen': seen ? null : '0' };
    return { ok: true, headers: { get: (name) => headers[name] ?? null }, text: () => Promise.resolve(html) };
}

const UUID = '9f1c2a5e-3b7d-4c8e-a1f0-2d6b8e4c7a19';

/** A window stand-in with the tabbed layout's functions on top. */
function fakeWindow(top = {}) {
    const win = {
        location: { href: '' },
        fetch: jest.fn(),
        dlgopen: jest.fn(),
        DOMParser: window.DOMParser,
    };
    win.top = Object.assign({ restoreSession: jest.fn() }, top);
    return win;
}

function page() {
    document.body.innerHTML = `
        <div id="task-list" data-webroot="/openemr" data-csrf="tok">
            <form data-task-filters><select name="status"><option value="open">Open</option><option value="all">All</option></select></form>
            <input type="hidden" id="task-pid" value="" />
            <input type="text" id="task-patient-name" value="" />
            <button type="button" data-task-choose-patient>Choose</button>
            <button type="button" data-task-clear-patient>x</button>
            <a href="#" data-task-patient="12">Lovelace, Ada</a>
            <table><tbody><tr data-task-row="${UUID}" data-task-new class="font-weight-bold"><td><span data-task-new-badge>New</span></td></tr></tbody></table>
            <button type="button" data-task-open="${UUID}">More</button>
            <div data-task-detail-body="${UUID}" data-error="Could not load">Loading</div>
            <div data-task-history-body="${UUID}" data-error="Could not load">Loading</div>
        </div>`;
}

describe('task list', () => {
    test('URLs carry the task and the CSRF token, encoded', () => {
        expect(historyUrl(UUID)).toBe('tasks.php?view=history&uuid=' + UUID);
        expect(chartPath('12', 'a b&c')).toBe('patient_file/summary/demographics.php?set_pid=12&csrf_token_form=a+b%26c');
    });

    test('a history is fetched once and shown as the server rendered it', async () => {
        page();
        const body = document.querySelector('[data-task-history-body]');
        const win = fakeWindow();
        win.fetch.mockResolvedValue(fragment('<ul><li>created</li></ul>'));

        await loadHistory(body, UUID, win);
        await loadHistory(body, UUID, win);

        expect(win.fetch).toHaveBeenCalledTimes(1);
        expect(win.fetch).toHaveBeenCalledWith(historyUrl(UUID), { credentials: 'same-origin' });
        expect(body.innerHTML).toBe('<ul><li>created</li></ul>');
        expect(win.top.restoreSession).toHaveBeenCalled();
    });

    test('a history that fails to load says so and can be tried again', async () => {
        page();
        const body = document.querySelector('[data-task-history-body]');
        const win = fakeWindow();
        win.fetch.mockResolvedValueOnce({ ok: false, status: 404 });

        await loadHistory(body, UUID, win);

        expect(body.textContent).toBe('Could not load');
        expect(body.dataset.loaded).not.toBe('1');
    });

    test('a patient opens in the patient tab, or in this window outside the tabs', () => {
        const loadFrame = jest.fn();
        const inTabs = fakeWindow({ left_nav: { loadFrame } });
        openChart('12', 'tok', '/openemr', inTabs);
        expect(loadFrame).toHaveBeenCalledWith('pat2', 'pat', chartPath('12', 'tok'));

        const alone = fakeWindow();
        openChart('12', 'tok', '/openemr', alone);
        expect(alone.location.href).toBe('/openemr/interface/' + chartPath('12', 'tok'));
    });

    test('the page wires its patient links, chooser and filters', () => {
        page();
        const loadFrame = jest.fn();
        const win = fakeWindow({ left_nav: { loadFrame } });
        const form = document.querySelector('[data-task-filters]');
        form.submit = jest.fn();

        initTaskList(document, win);

        document.querySelector('[data-task-patient]').click();
        expect(loadFrame).toHaveBeenCalledWith('pat2', 'pat', chartPath('12', 'tok'));

        document.querySelector('[data-task-choose-patient]').click();
        expect(win.dlgopen).toHaveBeenCalledWith('/openemr/interface/main/calendar/find_patient_popup.php?pflag=0', '_blank', 650, 400);
        win.setpatient('12', 'Lovelace', 'Ada', '1960-12-10');
        expect(document.getElementById('task-pid').value).toBe('12');
        expect(document.getElementById('task-patient-name').value).toBe('Lovelace, Ada');
        document.querySelector('[data-task-clear-patient]').click();
        expect(document.getElementById('task-pid').value).toBe('');

        form.querySelector('select').dispatchEvent(new Event('change', { bubbles: true }));
        expect(form.submit).toHaveBeenCalled();
    });

    test('a login page instead of the panel, or a seen mark the server could not record, leaves the task New; closing a panel fetches nothing', async () => {
        page();
        const win = fakeWindow();
        win.location.search = '?scope=all';
        win.fetch
            .mockResolvedValueOnce({ ok: true, headers: { get: () => null }, text: () => Promise.resolve('<form>Log in</form>') })
            .mockResolvedValueOnce(fragment('<p>Panel</p>', false));
        initTaskList(document, win);
        const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
        const row = () => document.querySelector('[data-task-row]');
        const body = document.querySelector('[data-task-detail-body]');

        document.querySelector('[data-task-open]').click();
        await flush();
        expect(body.dataset.loaded).toBeUndefined();
        expect(row().hasAttribute('data-task-new')).toBe(true);

        document.querySelector('[data-task-open]').click();
        await flush();
        expect(body.innerHTML).toBe('<p>Panel</p>');
        expect(row().hasAttribute('data-task-new')).toBe(true);
        expect(body.dataset.peeked).toBe('1');

        // Its row now shown: the click closes it, and nothing is fetched or marked.
        const detail = document.createElement('tr');
        detail.className = 'collapse show';
        detail.dataset.taskDetail = UUID;
        document.querySelector('tbody').append(detail);
        document.querySelector('[data-task-open]').click();
        await flush();
        expect(win.fetch).toHaveBeenCalledTimes(2);
    });

    test('Check them all checks no more than the server takes at once, and more than that holds the Apply button', () => {
        const boxes = Array.from({ length: 3 }, (_, i) => `<input type="checkbox" data-task-check value="${i}" form="task-bulk" />`).join('');
        document.body.innerHTML = `<div id="task-list"><form data-task-bulk data-task-bulk-max="2"><span data-task-bulk-count></span>
            <select name="op"><option value="snooze" selected>Snooze</option></select><input type="date" name="until" data-task-bulk-for="snooze" />
            <button type="submit">Apply</button><span data-task-bulk-over hidden></span></form>
            <input type="checkbox" data-task-check-all />${boxes}</div>`;
        initTaskList(document, fakeWindow());
        const all = document.querySelector('[data-task-check-all]');
        all.checked = true;
        all.dispatchEvent(new Event('change', { bubbles: true }));
        const checked = () => [...document.querySelectorAll('[data-task-check]')].map((box) => box.checked);
        expect(checked()).toEqual([true, true, false]);
        expect(document.querySelector('[name="until"]').required).toBe(true);
        expect(document.querySelector('button[type="submit"]').disabled).toBe(false);

        document.querySelectorAll('[data-task-check]')[2].checked = true;
        updateBulk(document.getElementById('task-list'));
        expect(document.querySelector('button[type="submit"]').disabled).toBe(true);
        expect(document.querySelector('[data-task-bulk-over]').hidden).toBe(false);
    });

    test("relative dates count from the practice's today the page gave, not the device's", () => {
        document.body.innerHTML = '<div id="task-list" data-today="2026-12-13"></div>';
        expect(dayAfter(practiceToday(document.getElementById('task-list')), 1)).toBe('2026-12-14');
        expect(practiceToday(null)).toBeInstanceOf(Date);
    });

    test('a redraw keeps Out of office typing and the new day, and an open panel\'s note survives its failed reload', async () => {
        const note = `<form><input type="hidden" name="action" value="note" /><input type="hidden" name="uuid" value="${UUID}" /><textarea name="note"></textarea></form>`;
        // The page has the panel loaded; the server's new page has it as an empty placeholder to fill.
        const list = (today, panel) => `<div id="task-list" data-today="${today}"><form><input type="hidden" name="action" value="coverage" />
            <input type="date" name="starts" value="" /></form><table><tbody><tr data-task-row="${UUID}"></tr>
            <tr class="collapse show" data-task-detail="${UUID}"><td><div data-task-detail-body="${UUID}" ${panel}</div></td></tr></tbody></table></div>`;
        document.body.innerHTML = list('2026-12-12', `data-loaded="1">${note}`);
        const root = document.getElementById('task-list');
        root.querySelector('[name="starts"]').value = '2026-12-20';
        root.querySelector('textarea').value = 'Unsent';
        const win = fakeWindow();
        win.fetch.mockResolvedValueOnce({ ok: false, status: 500, text: () => Promise.resolve('') });

        swapIn(root, list('2026-12-13', 'data-error="Could not load">'), win);
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(root.querySelector('[name="starts"]').value).toBe('2026-12-20');
        expect(root.dataset.today).toBe('2026-12-13');

        // The redraw's reload of the panel failed: nothing to put the note in yet.
        const body = root.querySelector('[data-task-detail-body]');
        expect(win.fetch).toHaveBeenCalledTimes(1);
        expect(body.dataset.loaded).toBeUndefined();
        expect(body.querySelector('textarea')).toBeNull();

        // The next open loads it, and the note held for it goes in.
        win.fetch.mockResolvedValueOnce(fragment(note));
        await openDetail(root, body, UUID, win);
        expect(win.fetch).toHaveBeenCalledTimes(2);
        expect(body.querySelector('textarea').value).toBe('Unsent');
    });

    test('while a bulk change is on its way, the rows it names and Check them all are locked', () => {
        document.body.innerHTML = `<div id="task-list"><form id="task-bulk" data-task-bulk><input type="hidden" name="action" value="bulk" />
            <button type="submit">Apply</button></form><input type="checkbox" data-task-check-all />
            <input type="checkbox" data-task-check form="task-bulk" value="a" /><form><textarea name="note"></textarea></form></div>`;
        const root = document.getElementById('task-list');
        const release = holdButtons(root, root.querySelector('[data-task-bulk]'));
        expect(root.querySelector('[data-task-check]').disabled).toBe(true);
        expect(root.querySelector('[data-task-check-all]').disabled).toBe(true);
        expect(root.querySelector('textarea').readOnly).toBe(false);
        release();
        expect(root.querySelector('[data-task-check]').disabled).toBe(false);
        expect(root.querySelector('[data-task-check-all]').disabled).toBe(false);
    });

    test('a redraw keeps open the page forms that were open, and holds a closed panel\'s typing until it loads again', async () => {
        const note = (text) => `<form><input type="hidden" name="action" value="note" /><input type="hidden" name="uuid" value="${UUID}" /><textarea name="note">${text}</textarea></form>`;
        const list = (body) => `<div id="task-list"><button data-target="#task-my-queues" aria-expanded="false"></button>
            <div class="collapse" id="task-my-queues"></div><table><tbody><tr data-task-row="${UUID}"></tr>
            <tr class="collapse" data-task-detail="${UUID}"><td><div data-task-detail-body="${UUID}">${body}</div></td></tr></tbody></table></div>`;
        document.body.innerHTML = list(note(''));
        const root = document.getElementById('task-list');
        root.querySelector('#task-my-queues').classList.add('show');
        root.querySelector('textarea').value = 'Half a note';
        const win = fakeWindow();

        swapIn(root, list(''), win);
        expect(root.querySelector('#task-my-queues').classList.contains('show')).toBe(true);
        expect(root.querySelector('[data-target]').getAttribute('aria-expanded')).toBe('true');

        win.fetch.mockResolvedValue(fragment(note('')));
        await openDetail(root, root.querySelector('[data-task-detail-body]'), UUID, win);
        expect(root.querySelector('textarea').value).toBe('Half a note');
    });

    test("opening a task loads its panel and clears New only once it loads; a failure leaves New and can be retried", async () => {
        page();
        const win = fakeWindow();
        win.location.search = '?scope=all';
        win.fetch
            .mockResolvedValueOnce({ ok: false, status: 500, text: () => Promise.resolve('') })
            .mockResolvedValueOnce(fragment('<p>Panel</p>'));
        initTaskList(document, win);
        const flush = () => new Promise((resolve) => setTimeout(resolve, 0));
        const row = () => document.querySelector('[data-task-row]');
        const body = document.querySelector('[data-task-detail-body]');

        document.querySelector('[data-task-open]').click();
        await flush();
        expect(win.fetch).toHaveBeenCalledWith(detailUrl(UUID, '?scope=all'), { credentials: 'same-origin' });
        expect(body.textContent).toBe('Could not load');
        expect(row().hasAttribute('data-task-new')).toBe(true);

        document.querySelector('[data-task-open]').click();
        await flush();
        expect(body.innerHTML).toBe('<p>Panel</p>');
        expect(row().hasAttribute('data-task-new')).toBe(false);
        expect(row().querySelector('[data-task-new-badge]')).toBeNull();
    });

    test('a second click while the panel loads waits for the same request, and New stays until it is in', async () => {
        page();
        const win = fakeWindow();
        win.location.search = '';
        let answer;
        win.fetch.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
        initTaskList(document, win);
        const open = document.querySelector('[data-task-open]');
        open.click();
        open.click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(win.fetch).toHaveBeenCalledTimes(1);
        expect(document.querySelector('[data-task-row]').hasAttribute('data-task-new')).toBe(true);

        answer(fragment('<p>Panel</p>'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(document.querySelector('[data-task-row]').hasAttribute('data-task-new')).toBe(false);
    });

    test('marking checked tasks as new leaves their panels closed on the redraw', async () => {
        const fresh = `<div id="task-list"><table><tbody>
            <tr class="collapse" data-task-detail="${UUID}"></tr><tr class="collapse" data-task-detail="other"></tr></tbody></table></div>`;
        document.body.innerHTML = `<div id="task-list"><table><tbody>
            <tr class="collapse show" data-task-detail="${UUID}"></tr><tr class="collapse show" data-task-detail="other"><td><div data-task-detail-body="other"></div></td></tr>
            </tbody></table>
            <form method="post" action="tasks.php" id="b"><input name="action" value="bulk" /><input name="op" value="unseen" />
                <input type="checkbox" name="tasks[]" value="${UUID}:3" checked /></form></div>`;
        const win = fakeWindow();
        win.location.search = '?scope=all';
        win.location.href = 'http://x/tasks.php?scope=all';
        win.scrollTo = jest.fn();
        win.fetch.mockResolvedValue({ ok: true, url: '', text: () => Promise.resolve(fresh) });
        initTaskList(document, win);

        document.getElementById('b').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(document.querySelector('[data-task-detail="' + UUID + '"]').classList.contains('show')).toBe(false);
        expect(document.querySelector('[data-task-detail="other"]').classList.contains('show')).toBe(true);
    });

    test('a view is kept without its notice, patient or search, and reopened when none is named', () => {
        expect(viewQuery('?scope=all&notice=saved&done=2&skipped=1&new=1')).toBe('?scope=all');
        expect(viewQuery('')).toBe('');
        const kept = {};
        const storage = { getItem: (k) => kept[k] ?? null, setItem: (k, v) => { kept[k] = v; } };
        keepView(storage, '?scope=all&pid=12&q=mri&sort=due&notice=saved');
        expect(kept[VIEW_KEY]).toBe('?scope=all&sort=due');
        expect(savedView(storage)).toBe('?scope=all&sort=due');
        const broken = { getItem: () => { throw new Error('denied'); }, setItem: () => { throw new Error('denied'); } };
        expect(savedView(broken)).toBe('');
        expect(() => keepView(broken, '?scope=all')).not.toThrow();

        page();
        const win = fakeWindow();
        win.location.search = '';
        win.location.replace = jest.fn();
        win.localStorage = storage;
        initTaskList(document, win);
        expect(win.location.replace).toHaveBeenCalledWith('tasks.php?scope=all&sort=due');
    });

    test('the list is busy while someone types, has typed, or has tasks checked', () => {
        document.body.innerHTML = `<div id="task-list"><input type="text" id="t" value="" /><input type="checkbox" data-task-check /></div>`;
        const root = document.getElementById('task-list');
        expect(isBusy(root, document)).toBe(false);
        document.getElementById('t').value = 'half a note';
        expect(isBusy(root, document)).toBe(true);
        document.getElementById('t').value = '';
        root.querySelector('[data-task-check]').checked = true;
        expect(isBusy(root, document)).toBe(true);
    });

    test('a ticked setting or a changed list is unsaved work too, but a list left on its first option is not', () => {
        document.body.innerHTML = `<div id="task-list">
            <input type="checkbox" name="queues[]" id="q" />
            <select id="s"><option value="">No one</option><option value="8">Nora</option></select></div>`;
        const root = document.getElementById('task-list');
        expect(isBusy(root, document)).toBe(false);
        document.getElementById('q').checked = true;
        expect(isBusy(root, document)).toBe(true);
        document.getElementById('q').checked = false;
        document.getElementById('s').value = '8';
        expect(isBusy(root, document)).toBe(true);
    });

    test('a change that fails after posting is not posted again; the list is reloaded', async () => {
        page();
        const win = fakeWindow();
        win.location.search = '?scope=all';
        win.location.href = 'http://x/tasks.php?scope=all';
        win.location.assign = jest.fn();
        win.HTMLFormElement = window.HTMLFormElement;
        win.fetch.mockRejectedValue(new Error('network'));
        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<form method="post" action="tasks.php" id="f"><input name="action" value="note" /></form>');
        const form = document.getElementById('f');
        form.submit = jest.fn();
        initTaskList(document, win);

        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(form.submit).not.toHaveBeenCalled();
        expect(win.location.assign).toHaveBeenCalledWith('http://x/tasks.php?scope=all');
    });

    test("a change posts to the form's own address, though an input named action hides form.action", async () => {
        page();
        const win = fakeWindow();
        win.location.search = '?scope=all';
        win.location.href = 'http://x/interface/main/tasks/tasks.php?scope=all';
        win.scrollTo = jest.fn();
        win.fetch.mockResolvedValue({ ok: true, url: '', text: () => Promise.resolve('<div id="task-list"></div>') });
        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<form method="post" action="tasks.php?scope=all" id="f"><input type="hidden" name="action" value="act" />'
            + '<button type="submit" name="act" value="complete">Done</button></form>');
        initTaskList(document, win);

        const form = document.getElementById('f');
        form.dispatchEvent(new SubmitEvent('submit', { bubbles: true, cancelable: true, submitter: form.querySelector('button') }));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(win.fetch).toHaveBeenCalledWith('http://x/interface/main/tasks/tasks.php?scope=all', expect.objectContaining({ method: 'POST' }));
        const posted = win.fetch.mock.calls[0][1].body;
        expect(posted.get('action')).toBe('act');
        expect(posted.get('act')).toBe('complete');
    });

    test('the bulk form counts what is checked and shows the fields its change needs', () => {
        document.body.innerHTML = `<div id="task-list">
            <form data-task-bulk><span data-task-bulk-count>0</span>
                <select name="op"><option value="">-</option><option value="snooze">Snooze</option><option value="assign">Assign</option></select>
                <input name="until" data-task-bulk-for="snooze" /><select name="owner" data-task-bulk-for="assign"></select>
                <input name="reason" data-task-bulk-for="snooze assign" />
            </form>
            <input type="checkbox" data-task-check checked /><input type="checkbox" data-task-check /></div>`;
        const root = document.getElementById('task-list');
        const op = root.querySelector('select[name="op"]');
        op.value = 'snooze';
        updateBulk(root);
        expect(root.querySelector('[data-task-bulk-count]').textContent).toBe('1');
        expect(root.querySelector('[name="until"]').hidden).toBe(false);
        expect(root.querySelector('[name="owner"]').hidden).toBe(true);
        expect(root.querySelector('[name="owner"]').disabled).toBe(true);
        expect(root.querySelector('[name="reason"]').hidden).toBe(false);
        op.value = 'assign';
        updateBulk(root);
        expect(root.querySelector('[name="until"]').hidden).toBe(true);
        expect(root.querySelector('[name="until"]').disabled).toBe(true);
        expect(root.querySelector('[name="owner"]').hidden).toBe(false);
    });

    test('a redrawn list keeps the panels that were open', () => {
        document.body.innerHTML = `<div id="task-list" data-csrf="old"><table><tbody><tr class="collapse show" data-task-detail="${UUID}"></tr></tbody></table></div>`;
        const root = document.getElementById('task-list');
        const win = fakeWindow();
        win.scrollY = 0;
        win.scrollTo = jest.fn();
        win.fetch.mockResolvedValue(fragment('<ul></ul>'));
        const fresh = `<html><body><div id="task-list" data-csrf="new"><table><tbody>
            <tr class="collapse" data-task-detail="${UUID}"><td><div data-task-detail-body="${UUID}"></div></td></tr>
            <tr class="collapse" data-task-detail="other"></tr></tbody></table></div></body></html>`;

        win.location.search = '?scope=all';
        expect(swapIn(root, fresh, win)).toBe(true);
        expect(root.querySelector('[data-task-detail="' + UUID + '"]').classList.contains('show')).toBe(true);
        // Put back, not opened: a peek, which still counts as activity after a change the person made.
        expect(win.fetch).toHaveBeenCalledWith(detailUrl(UUID, '?scope=all') + '&peek=1', { credentials: 'same-origin' });
        expect(root.querySelector('[data-task-detail="other"]').classList.contains('show')).toBe(false);
        expect(root.dataset.csrf).toBe('new');
        expect(swapIn(root, fresh, win, [UUID])).toBe(true);
        expect(root.querySelector('[data-task-detail="' + UUID + '"]').classList.contains('show')).toBe(false);
        expect(swapIn(root, '<p>Signed out</p>', win)).toBe(false);
    });

    test('a redraw keeps unsent typing in the new task form (with its patient), notes and queues, but not versioned forms or the form just sent', () => {
        const forms = (version, note) => `
            <form id="sent"><input type="hidden" name="action" value="note" /><input type="hidden" name="uuid" value="${UUID}" /><textarea name="note">${note}</textarea></form>
            <form><input type="hidden" name="action" value="note" /><input type="hidden" name="uuid" value="other" /><textarea name="note"></textarea></form>
            <form><input type="hidden" name="action" value="create" /><input type="text" name="title" value="" />
                <input type="hidden" name="pid" id="task-pid" value="12" data-start="12" /><input type="text" id="task-patient-name" readonly value="Lovelace, Ada" /></form>
            <form><input type="hidden" name="action" value="queues" /><input type="checkbox" name="queues[]" value="nursing" checked /><input type="checkbox" name="queues[]" value="lab" /></form>
            <form><input type="hidden" name="action" value="describe" /><input type="hidden" name="uuid" value="${UUID}" /><input type="hidden" name="version" value="${version}" /><textarea name="description">old</textarea></form>
            <input type="checkbox" data-task-check value="${UUID}:${version}" /><input type="checkbox" data-task-check value="other:2" />`;
        document.body.innerHTML = `<div id="task-list">${forms(3, '')}</div>`;
        const root = document.getElementById('task-list');
        root.querySelector('#sent textarea').value = 'sent text';
        root.querySelectorAll('textarea[name="note"]')[1].value = 'A note half written';
        root.querySelector('[name="title"]').value = 'Call the lab';
        root.querySelector('#task-pid').value = '';
        root.querySelector('#task-patient-name').value = '';
        root.querySelector('[value="nursing"]').checked = false;
        root.querySelector('[name="description"]').value = 'my edit';
        root.querySelectorAll('[data-task-check]').forEach((box) => { box.checked = true; });

        const drafts = draftsOf(root, root.querySelector('#sent'));
        root.innerHTML = forms(4, '');
        applyDrafts(root, drafts);

        expect(root.querySelector('#sent textarea').value).toBe('');
        expect(root.querySelectorAll('textarea[name="note"]')[1].value).toBe('A note half written');
        expect(root.querySelector('[name="title"]').value).toBe('Call the lab');
        // "No patient" chosen stays chosen, not the patient the page opened with.
        expect([root.querySelector('#task-pid').value, root.querySelector('#task-patient-name').value]).toEqual(['', '']);
        expect(root.querySelector('[value="nursing"]').checked).toBe(false);
        // The description carries a version: what was typed against version 3 isn't put into 4.
        expect(root.querySelector('[name="description"]').value).toBe('old');
        // A task checked at version 3 is now at 4: left unchecked; one unchanged stays checked.
        expect([...root.querySelectorAll('[data-task-check]')].map((box) => box.checked)).toEqual([false, true]);
    });

    test('a patient chosen with the same name as the one the page opened with is still kept by id', () => {
        const form = `<form><input type="hidden" name="action" value="create" /><input type="hidden" name="pid" id="task-pid" value="12" data-start="12" />
            <input type="text" id="task-patient-name" readonly value="Smith, John" /></form>`;
        document.body.innerHTML = `<div id="task-list">${form}</div>`;
        const root = document.getElementById('task-list');
        root.querySelector('#task-pid').value = '13';

        const drafts = draftsOf(root, null);
        root.innerHTML = form;
        applyDrafts(root, drafts);

        expect(root.querySelector('#task-pid').value).toBe('13');
    });

    test("a template's retired queue leaves the queue unchosen until the person picks one or None", () => {
        document.body.innerHTML = `<select id="tpl"><option value="">Blank</option><option value="4" data-queue="gone">Old</option></select>
            <select id="task-queue" data-retired="Pick a queue"><option value="">None</option><option value="nursing">n</option></select>`;
        const picker = document.getElementById('tpl');
        const queue = document.getElementById('task-queue');
        picker.value = '4';
        applyTemplate(picker, document);
        expect(queue.selectedIndex).toBe(-1);
        expect(queue.validationMessage).toBe('Pick a queue');

        queue.value = '';
        queue.dispatchEvent(new Event('change'));
        expect(queue.validationMessage).toBe('');
        expect(queue.classList.contains('is-invalid')).toBe(false);
    });

    test("a template's retired queue stays unchosen through a redraw", () => {
        const form = `<form><input type="hidden" name="action" value="create" />
            <select id="task-queue" name="queue" data-retired="Pick a queue"><option value="">None</option><option value="nursing">n</option></select></form>`;
        document.body.innerHTML = `<div id="task-list">${form}</div>`;
        const root = document.getElementById('task-list');
        document.body.insertAdjacentHTML('beforeend', '<select id="tpl"><option value="4" data-queue="gone" selected>Old</option></select>');
        applyTemplate(document.getElementById('tpl'), document);

        const drafts = draftsOf(root, null);
        root.innerHTML = form;
        applyDrafts(root, drafts);

        const queue = root.querySelector('#task-queue');
        expect(queue.selectedIndex).toBe(-1);
        expect(queue.validationMessage).toBe('Pick a queue');
    });

    test('a person chosen in a draft who is no longer offered leaves the list unchosen', () => {
        const form = (people) => `<form><input type="hidden" name="action" value="create" />
            <select id="task-owner" name="owner" data-retired="Choose again"><option value="">Me</option>${people}</select></form>`;
        document.body.innerHTML = `<div id="task-list">${form('<option value="8">Nora</option>')}</div>`;
        const root = document.getElementById('task-list');
        root.querySelector('#task-owner').value = '8';

        const drafts = draftsOf(root, null);
        root.innerHTML = form('');
        applyDrafts(root, drafts);

        const owner = root.querySelector('#task-owner');
        expect(owner.selectedIndex).toBe(-1);
        expect(owner.validationMessage).toBe('Choose again');
    });

    test('a person left unchosen stays unchosen through a second redraw', () => {
        const form = (people) => `<form><input type="hidden" name="action" value="create" />
            <select id="task-owner" name="owner" data-retired="Choose again"><option value="">Me</option>${people}</select></form>`;
        document.body.innerHTML = `<div id="task-list">${form('<option value="8">Nora</option>')}</div>`;
        const root = document.getElementById('task-list');
        root.querySelector('#task-owner').value = '8';

        for (let redraw = 0; redraw < 2; redraw++) {
            const drafts = draftsOf(root, null);
            root.innerHTML = form('');
            applyDrafts(root, drafts);
        }

        const owner = root.querySelector('#task-owner');
        expect(owner.selectedIndex).toBe(-1);
        expect(owner.validationMessage).toBe('Choose again');
    });

    test('the form being sent is read-only until its answer comes, and other forms stay open', () => {
        document.body.innerHTML = `<div id="task-list">
            <form id="sent"><textarea name="note">Called</textarea><select name="owner"><option value="">Me</option></select><button>Save</button></form>
            <form id="other"><textarea name="note"></textarea></form></div>`;
        const root = document.getElementById('task-list');
        const sent = document.getElementById('sent');

        const release = holdButtons(root, sent);
        expect(sent.querySelector('textarea').readOnly).toBe(true);
        expect(sent.querySelector('select').disabled).toBe(true);
        expect(sent.querySelector('button').disabled).toBe(true);
        expect(document.querySelector('#other textarea').readOnly).toBe(false);

        release();
        expect(sent.querySelector('textarea').readOnly).toBe(false);
        expect(sent.querySelector('select').disabled).toBe(false);
        expect(root.hasAttribute('aria-busy')).toBe(false);
    });

    test('the My Queues form being sent has its checkboxes held until its answer comes', () => {
        document.body.innerHTML = `<div id="task-list"><form id="sent"><input type="hidden" name="action" value="queues" />
            <input type="checkbox" name="queues[]" value="nursing" checked /><input type="checkbox" name="queues[]" value="lab" /><button>Save</button></form></div>`;
        const root = document.getElementById('task-list');
        const sent = document.getElementById('sent');

        const release = holdButtons(root, sent);
        sent.querySelectorAll('input[type="checkbox"]').forEach((box) => expect(box.disabled).toBe(true));

        release();
        sent.querySelectorAll('input[type="checkbox"]').forEach((box) => {
            expect(box.disabled).toBe(false);
            expect(box.readOnly).toBe(false);
        });
    });

    test('a covering colleague who left stays unchosen through a second redraw, not No one', () => {
        const form = `<form><input type="hidden" name="action" value="coverage" />
            <select id="away-by" name="covered_by"><option value="">No one</option><option value="8">Nora</option></select></form>`;
        document.body.innerHTML = `<div id="task-list">${form}</div>`;
        let root = document.getElementById('task-list');
        // The first redraw: the colleague chosen (9) has left, so the list waits for a new choice.
        applyDrafts(root, { fields: [{ form: 'coverage|', name: 'covered_by', value: '9' }], checked: [] });
        expect(root.querySelector('#away-by').classList.contains('is-invalid')).toBe(true);

        // The second redraw keeps it waiting, rather than restoring the empty value as No one.
        const drafts = draftsOf(root, null);
        document.body.innerHTML = `<div id="task-list">${form}</div>`;
        root = document.getElementById('task-list');
        applyDrafts(root, drafts);
        const awayBy = root.querySelector('#away-by');
        expect(awayBy.classList.contains('is-invalid')).toBe(true);
        expect(awayBy.selectedIndex).toBe(-1);
    });

    test('a form on its way keeps its snooze date and patient; other forms\' controls still work', () => {
        document.body.innerHTML = `<div id="task-list" data-webroot="/openemr" data-csrf="tok" data-today="2026-12-06">
            <form method="post" id="create"><input type="hidden" name="action" value="create" />
                <input type="hidden" id="task-pid" name="pid" value="12" /><input type="text" id="task-patient-name" value="Lovelace, Ada" />
                <button type="button" data-task-choose-patient>Choose</button><button type="button" data-task-clear-patient>x</button></form>
            <form method="post" id="note"><input type="hidden" name="action" value="note" /><textarea name="text"></textarea></form>
            <form method="post" id="snooze"><input type="hidden" name="action" value="snooze" /><input type="date" name="until" value="2026-12-07" />
                <button type="button" data-task-snooze-days="7">Next week</button></form></div>`;
        const win = fakeWindow();
        initTaskList(document, win);
        const pid = document.getElementById('task-pid');
        const until = document.querySelector('input[name="until"]');

        // Only the new task is on its way: its patient is held, the snooze shortcut works.
        document.getElementById('create').setAttribute('data-task-sending', '');
        win.setpatient('13', 'Hopper', 'Grace');
        document.querySelector('[data-task-clear-patient]').click();
        document.querySelector('[data-task-choose-patient]').click();
        expect(pid.value).toBe('12');
        expect(win.dlgopen).not.toHaveBeenCalled();
        document.querySelector('[data-task-snooze-days]').click();
        expect(until.value).toBe('2026-12-13');

        // A note on its way holds nothing of the others: the patient can still be chosen.
        document.getElementById('create').removeAttribute('data-task-sending');
        document.getElementById('note').setAttribute('data-task-sending', '');
        win.setpatient('13', 'Hopper', 'Grace');
        expect(pid.value).toBe('13');

        // The snooze on its way keeps the date it sent.
        document.getElementById('snooze').setAttribute('data-task-sending', '');
        until.value = '2026-12-07';
        document.querySelector('[data-task-snooze-days]').click();
        expect(until.value).toBe('2026-12-07');
    });

    test('a Select2 list clears its choose-again state on its jQuery change event', () => {
        const form = `<form><input type="hidden" name="action" value="create" />
            <select id="task-owner" name="owner" data-retired="Choose again"><option value="">Me</option><option value="8">Nora</option></select></form>`;
        document.body.innerHTML = `<div id="task-list">${form}</div>`;
        const root = document.getElementById('task-list');
        const handlers = [];
        window.jQuery = () => ({ one: (type, handler) => handlers.push([type, handler]) });
        try {
            applyDrafts(root, { fields: [{ form: 'create|', name: 'owner', value: '9' }], checked: [] });
            const owner = root.querySelector('#task-owner');
            expect(owner.validationMessage).toBe('Choose again');

            // Select2 picks Nora and triggers change through jQuery only.
            owner.value = '8';
            handlers.filter(([type]) => type === 'change').forEach(([, handler]) => handler());
            expect(owner.validationMessage).toBe('');
            expect(owner.classList.contains('is-invalid')).toBe(false);
        } finally {
            delete window.jQuery;
        }
    });

    test('a panel a redraw after a save puts back peeks, so another task changed meanwhile stays New', async () => {
        document.body.innerHTML = `<div id="task-list"><table><tbody><tr class="collapse show" data-task-detail="${UUID}"></tr></tbody></table></div>`;
        const root = document.getElementById('task-list');
        const win = fakeWindow();
        win.scrollTo = jest.fn();
        win.fetch.mockResolvedValue(fragment('<p>History</p>'));
        const fresh = `<html><body><div id="task-list"><table><tbody>
            <tr class="font-weight-bold" data-task-row="${UUID}" data-task-new><td><span data-task-new-badge>New</span></td></tr>
            <tr class="collapse" data-task-detail="${UUID}"><td><div data-task-detail-body="${UUID}"></div></td></tr></tbody></table></div></body></html>`;

        swapIn(root, fresh, win, [], {});
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(win.fetch.mock.calls[0][0]).toContain('peek=1');
        expect(win.fetch.mock.calls[0][0]).not.toContain('skip_timeout_reset=1');
        expect(root.querySelector('[data-task-row="' + UUID + '"]').hasAttribute('data-task-new')).toBe(true);
    });

    test('opening a peeked panel keeps a note typed into it, and a failed reload leaves the panel as it was', async () => {
        const note = (text) => `<form><input type="hidden" name="action" value="note" /><input type="hidden" name="uuid" value="${UUID}" /><textarea name="note">${text}</textarea></form>`;
        document.body.innerHTML = `<div id="task-list"><table><tbody>
            <tr data-task-row="${UUID}"></tr><tr class="collapse show" data-task-detail="${UUID}"><td>
            <div data-task-detail-body="${UUID}" data-loaded="1" data-peeked="1">${note('')}</div></td></tr></tbody></table></div>`;
        const root = document.getElementById('task-list');
        const body = root.querySelector('[data-task-detail-body]');
        body.querySelector('textarea').value = 'Called, no answer';
        const win = fakeWindow();

        win.fetch.mockResolvedValueOnce({ ok: false, status: 500 });
        expect(await openDetail(root, body, UUID, win)).toBe(false);
        expect(body.querySelector('textarea').value).toBe('Called, no answer');
        expect(body.dataset.peeked).toBe('1');

        win.fetch.mockResolvedValueOnce(fragment('<p>Seen history</p>' + note('')));
        expect(await openDetail(root, body, UUID, win)).toBe(true);
        expect(body.querySelector('p').textContent).toBe('Seen history');
        expect(body.querySelector('textarea').value).toBe('Called, no answer');
        expect(body.dataset.peeked).toBeUndefined();
    });

    test('two quick opens of a peeked panel share one reload, and a reload landing during a save is left to its redraw', async () => {
        const note = (text) => `<form><input type="hidden" name="action" value="note" /><input type="hidden" name="uuid" value="${UUID}" /><textarea name="note">${text}</textarea></form>`;
        const panel = () => `<div id="task-list"><table><tbody>
            <tr data-task-row="${UUID}"></tr><tr class="collapse show" data-task-detail="${UUID}"><td>
            <div data-task-detail-body="${UUID}" data-loaded="1" data-peeked="1">${note('')}</div></td></tr></tbody></table></div>`;
        document.body.innerHTML = panel();
        let root = document.getElementById('task-list');
        let body = root.querySelector('[data-task-detail-body]');
        const win = fakeWindow();
        win.fetch.mockResolvedValue(fragment('<p>Seen</p>' + note('')));

        const [first, second] = await Promise.all([openDetail(root, body, UUID, win), openDetail(root, body, UUID, win)]);
        expect([first, second]).toEqual([true, true]);
        expect(win.fetch).toHaveBeenCalledTimes(1);
        expect(body.querySelectorAll('p')).toHaveLength(1);

        document.body.innerHTML = panel();
        root = document.getElementById('task-list');
        body = root.querySelector('[data-task-detail-body]');
        body.querySelector('textarea').value = 'Sent already';
        root.setAttribute('aria-busy', 'true');
        expect(await openDetail(root, body, UUID, win)).toBe(false);
        expect(body.dataset.peeked).toBe('1');
        expect(body.querySelector('p')).toBeNull();
    });

    test('a panel the list reloads on its own peeks: its row stays New until the person opens it', async () => {
        document.body.innerHTML = `<div id="task-list"><table><tbody><tr class="collapse show" data-task-detail="${UUID}"></tr></tbody></table></div>`;
        const root = document.getElementById('task-list');
        const win = fakeWindow();
        win.scrollTo = jest.fn();
        win.fetch.mockResolvedValue(fragment('<p>History</p>'));
        const fresh = `<html><body><div id="task-list"><table><tbody>
            <tr class="font-weight-bold" data-task-row="${UUID}" data-task-new><td><span data-task-new-badge>New</span></td></tr>
            <tr class="collapse" data-task-detail="${UUID}"><td><div data-task-detail-body="${UUID}"></div></td></tr></tbody></table></div></body></html>`;

        swapIn(root, fresh, win, [], { quiet: true });
        await new Promise((resolve) => setTimeout(resolve, 0));

        const row = root.querySelector('[data-task-row="' + UUID + '"]');
        expect(win.fetch.mock.calls[0][0]).toContain('skip_timeout_reset=1');
        expect(win.fetch.mock.calls[0][0]).toContain('peek=1');
        expect(row.hasAttribute('data-task-new')).toBe(true);

        const body = root.querySelector('[data-task-detail-body="' + UUID + '"]');
        expect(await openDetail(root, body, UUID, win)).toBe(true);
        expect(win.fetch.mock.calls[1][0]).not.toContain('peek=1');
        expect(row.hasAttribute('data-task-new')).toBe(false);
    });

    test('a panel a redraw replaced while it loaded leaves the new row alone', async () => {
        document.body.innerHTML = `<div id="task-list"><table><tbody>
            <tr data-task-row="${UUID}" data-task-new><td></td></tr>
            <tr><td><div data-task-detail-body="${UUID}" id="old"></div></td></tr></tbody></table></div>`;
        const root = document.getElementById('task-list');
        const win = fakeWindow();
        let answer;
        win.fetch.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
        const opening = openDetail(root, document.getElementById('old'), UUID, win);
        root.innerHTML = `<table><tbody><tr data-task-row="${UUID}" data-task-new><td></td></tr>
            <tr><td><div data-task-detail-body="${UUID}"></div></td></tr></tbody></table>`;
        answer(fragment('<p>History</p>'));

        expect(await opening).toBe(false);
        expect(root.querySelector('[data-task-row]').hasAttribute('data-task-new')).toBe(true);
    });

    test('one change at a time: while one is on its way the buttons are off and other saves send nothing; a refused change keeps what was typed', async () => {
        page();
        const win = fakeWindow();
        win.location.search = '';
        win.location.href = 'http://x/tasks.php?scope=all';
        win.scrollTo = jest.fn();
        let answer;
        win.fetch.mockReturnValue(new Promise((resolve) => { answer = resolve; }));
        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<form method="post" action="tasks.php" id="f"><input type="hidden" name="action" value="create" /><input type="text" name="title" value="" /></form>');
        initTaskList(document, win);
        const form = document.getElementById('f');
        form.querySelector('[name="title"]').value = 'Call the lab';

        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<form method="post" action="tasks.php" id="n"><input type="hidden" name="action" value="note" /><textarea name="text">Left a message</textarea><button type="submit">Add</button></form>');
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        document.getElementById('n').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        expect(win.fetch).toHaveBeenCalledTimes(1);
        expect(document.querySelector('#n button').disabled).toBe(true);
        expect(document.getElementById('task-list').getAttribute('aria-busy')).toBe('true');

        answer({ ok: true, url: 'http://x/tasks.php?scope=all&notice=invalid', text: () => Promise.resolve(
            '<div id="task-list"><form method="post" action="tasks.php" id="f"><input type="hidden" name="action" value="create" /><input type="text" name="title" value="" /></form></div>') });
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(document.querySelector('#f [name="title"]').value).toBe('Call the lab');
        expect(document.getElementById('task-list').hasAttribute('aria-busy')).toBe(false);
    });

    test("a task's panel is asked for with the list's view, so its forms post back to it", () => {
        expect(detailUrl(UUID, '?scope=all&notice=saved')).toBe('tasks.php?scope=all&view=detail&uuid=' + UUID);
    });

    test('a template fills the new task form, its due date that many days from today', () => {
        // One fixed moment for the template and the check, so midnight can't fall between them.
        jest.useFakeTimers({ now: new Date(2026, 11, 30, 23, 59, 59) });
        document.body.innerHTML = `<select id="tpl"><option value="">Blank</option>
            <option value="3" data-description="Call with results" data-priority="urgent" data-queue="nursing" data-due-days="2" data-recurrence="weekly">Call</option></select>
            <textarea id="task-description"></textarea>
            <select id="task-priority"><option value="routine">r</option><option value="urgent">u</option></select>
            <select id="task-queue"><option value="">-</option><option value="nursing">n</option></select>
            <input type="date" id="task-due" /><select id="task-recurrence"><option value="">-</option><option value="weekly">w</option></select>`;
        const picker = document.getElementById('tpl');
        picker.value = '3';
        applyTemplate(picker, document);
        expect(document.getElementById('task-description').value).toBe('Call with results');
        expect(document.getElementById('task-priority').value).toBe('urgent');
        expect(document.getElementById('task-queue').value).toBe('nursing');
        expect(document.getElementById('task-recurrence').value).toBe('weekly');
        expect(document.getElementById('task-due').value).toBe('2027-01-01');
        picker.value = '';
        applyTemplate(picker, document);
        expect(document.getElementById('task-description').value).toBe('Call with results');
        jest.useRealTimers();
    });

    test('a snooze shortcut counts days on in local time', () => {
        expect(dayAfter(new Date(2026, 11, 30), 7)).toBe('2027-01-06');
    });

    test('a page without the task list is left alone', () => {
        document.body.innerHTML = '<p>Elsewhere</p>';
        expect(() => initTaskList(document, fakeWindow())).not.toThrow();
    });
});

describe('links to other pages', () => {
    test('a link to the portal dashboard opens its tab, not a browser tab, and brings it forward', () => {
        const activateTabByName = jest.fn();
        const navigateTab = jest.fn((url, name, after) => after());
        const win = fakeWindow({ navigateTab, activateTabByName });
        page();
        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<span><a href="/openemr/portal/patient/provider" target="_blank" data-task-tab="por"><i>Open the portal dashboard</i></a></span>');
        initTaskList(document, win);

        const event = new MouseEvent('click', { bubbles: true, cancelable: true });
        document.querySelector('[data-task-tab] i').dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
        expect(win.top.restoreSession).toHaveBeenCalled();
        expect(navigateTab).toHaveBeenCalledWith('http://localhost/openemr/portal/patient/provider', 'por', expect.any(Function));
        expect(activateTabByName).toHaveBeenCalledWith('por', true);
    });

    test('a Ctrl, Cmd, Shift or middle click is left to the browser, to open a browser tab or window', () => {
        const navigateTab = jest.fn();
        const win = fakeWindow({ navigateTab });
        page();
        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<a href="/openemr/portal/patient/provider" target="_blank" data-task-tab="por">Open the portal dashboard</a>');
        initTaskList(document, win);
        const link = document.querySelector('[data-task-tab]');

        for (const init of [{ ctrlKey: true }, { metaKey: true }, { shiftKey: true }, { button: 1 }]) {
            const event = new MouseEvent('click', { bubbles: true, cancelable: true, ...init });
            link.dispatchEvent(event);
            expect(event.defaultPrevented).toBe(false);
        }
        expect(navigateTab).not.toHaveBeenCalled();
    });

    test('a link drawn into the list later opens its tab too', () => {
        const navigateTab = jest.fn();
        const win = fakeWindow({ navigateTab });
        page();
        initTaskList(document, win);
        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<a href="/openemr/interface/main/patient_app_submissions.php" target="_blank" data-task-tab="pas">Open the submissions</a>');

        document.querySelector('[data-task-tab]').click();

        expect(navigateTab).toHaveBeenCalledWith('http://localhost/openemr/interface/main/patient_app_submissions.php', 'pas', expect.any(Function));
    });

    test('a tab already on a page the user may be typing in comes forward without reloading', () => {
        const navigateTab = jest.fn();
        const activateTabByName = jest.fn();
        const frames = { por: { location: { href: 'http://localhost/openemr/portal/messaging/messages.php' } } };
        const win = fakeWindow({ navigateTab, activateTabByName, frames });

        expect(openInTab('http://localhost/openemr/portal/messaging/messages.php#inbox', 'por', win, undefined, true)).toBe(true);

        expect(navigateTab).not.toHaveBeenCalled();
        expect(activateTabByName).toHaveBeenCalledWith('por', true);
    });

    test('a result already open is reloaded, so a corrected result filed since shows', () => {
        const navigateTab = jest.fn();
        const url = 'http://localhost/openemr/interface/orders/single_order_results.php?orderid=4';
        const win = fakeWindow({ navigateTab, activateTabByName: jest.fn(), frames: { res: { location: { href: url } } } });
        document.body.innerHTML = `<div id="links"><a href="${url}" target="_blank" data-task-tab="res">Open the result</a>
            <a href="http://localhost/openemr/portal/messaging/messages.php" target="_blank" data-task-tab="pmsg" data-task-reuse>Open portal mail</a></div>`;
        win.top.frames.pmsg = { location: { href: 'http://localhost/openemr/portal/messaging/messages.php' } };
        wireTabLinks(document.getElementById('links'), win);

        document.querySelector('[data-task-tab="res"]').click();
        expect(navigateTab).toHaveBeenCalledWith(url, 'res', expect.any(Function));

        document.querySelector('[data-task-tab="pmsg"]').click();
        expect(navigateTab).toHaveBeenCalledTimes(1);
        expect(win.top.activateTabByName).toHaveBeenCalledWith('pmsg', true);
    });

    test('a tab on another page loads the new one', () => {
        const navigateTab = jest.fn();
        const frames = { res: { location: { href: 'http://localhost/openemr/interface/orders/single_order_results.php?orderid=3' } } };
        const win = fakeWindow({ navigateTab, activateTabByName: jest.fn(), frames });

        openInTab('http://localhost/openemr/interface/orders/single_order_results.php?orderid=4', 'res', win);

        expect(navigateTab).toHaveBeenCalledWith('http://localhost/openemr/interface/orders/single_order_results.php?orderid=4', 'res', expect.any(Function));
    });

    test("a tab whose page can't be read loads the link", () => {
        const navigateTab = jest.fn();
        const frame = {};
        Object.defineProperty(frame, 'location', { get() { const e = new Error('blocked'); e.name = 'SecurityError'; throw e; } });
        const win = fakeWindow({ navigateTab, frames: { por: frame } });

        openInTab('http://localhost/openemr/portal/messaging/messages.php', 'por', win);

        expect(navigateTab).toHaveBeenCalled();
    });

    test("an earlier request's callback, still waiting for its page, is dropped once the same tab is asked for again", () => {
        let firstLoaded;
        const navigateTab = jest.fn((url, name, after) => {
            firstLoaded ??= after;
        });
        const win = fakeWindow({ navigateTab, activateTabByName: jest.fn() });
        const first = jest.fn();
        const second = jest.fn();

        openInTab('http://localhost/openemr/interface/main/tasks/tasks.php?new=1', 'tsk', win, first);
        openInTab('http://localhost/openemr/interface/main/tasks/tasks.php', 'tsk', win, second);
        firstLoaded();

        expect(first).not.toHaveBeenCalled();
    });

    test('a tab still loading is sent to the newer page rather than reused, and an earlier load brings nothing forward', () => {
        const loads = [];
        const frame = { location: { href: 'http://localhost/openemr/interface/main/tasks/tasks.php' } };
        const activateTabByName = jest.fn();
        const win = fakeWindow({ navigateTab: jest.fn((url, name, after) => loads.push(after)), activateTabByName, frames: { pend: frame } });
        win.location.href = 'http://localhost/openemr/interface/patient_file/summary/demographics.php';

        openInTab('http://localhost/openemr/interface/main/tasks/tasks.php?new=1', 'pend', win, jest.fn());
        openInTab('http://localhost/openemr/interface/main/tasks/tasks.php', 'pend', win);
        expect(win.top.navigateTab).toHaveBeenCalledTimes(2);

        loads[0]();
        expect(activateTabByName).not.toHaveBeenCalled();
        loads[1]();
        expect(activateTabByName).toHaveBeenCalledTimes(1);

        openInTab('http://localhost/openemr/interface/main/tasks/tasks.php', 'pend', win, undefined, true);
        expect(win.top.navigateTab).toHaveBeenCalledTimes(2);
    });

    test('outside the tabs the link opens as its markup says', () => {
        const win = fakeWindow();
        expect(openInTab('/openemr/portal/patient/provider', 'por', win)).toBe(false);
        expect(win.top.restoreSession).not.toHaveBeenCalled();
    });

    test("a task's link on the dashboard card opens its tab", () => {
        const navigateTab = jest.fn();
        const win = fakeWindow({ navigateTab });
        document.body.innerHTML = `<div data-tasks-card data-webroot="/openemr">
            <a href="/openemr/interface/orders/single_order_results.php?orderid=4" target="_blank" data-task-tab="res">Open the result</a></div>`;

        initTasksCard(document, win);
        document.querySelector('[data-task-tab]').click();

        expect(navigateTab).toHaveBeenCalledWith('http://localhost/openemr/interface/orders/single_order_results.php?orderid=4', 'res', expect.any(Function));
    });
});

describe('tasks card', () => {
    test('its links open the Tasks tab and bring it forward', () => {
        const activateTabByName = jest.fn();
        const navigateTab = jest.fn((url, name, after) => after());
        const win = fakeWindow({ navigateTab, activateTabByName });
        document.body.innerHTML = `<div data-tasks-card data-webroot="/openemr">
            <a href="#" data-task-open="/interface/main/tasks/tasks.php?scope=all&amp;pid=12">Open</a></div>`;

        initTasksCard(document, win);
        document.querySelector('[data-task-open]').click();

        expect(navigateTab).toHaveBeenCalledWith('/openemr/interface/main/tasks/tasks.php?scope=all&pid=12', TASKS_TAB, expect.any(Function));
        expect(activateTabByName).toHaveBeenCalledWith(TASKS_TAB, true);
    });

    test('outside the tabs it opens in this window', () => {
        const win = fakeWindow();
        openTasksTab('/interface/main/tasks/tasks.php', '/openemr', win);
        expect(win.location.href).toBe('/openemr/interface/main/tasks/tasks.php');
    });

    test("the header's icons open the Tasks tab too", () => {
        const navigateTab = jest.fn();
        const win = fakeWindow({ navigateTab });
        document.body.innerHTML = `<h6><span data-tasks-card data-webroot="/openemr">
            <a href="#" data-task-open="/interface/main/tasks/tasks.php?new=1" aria-label="New task"></a></span></h6>`;

        initTasksCard(document, win);
        document.querySelector('[data-task-open]').click();

        expect(navigateTab).toHaveBeenCalledWith('/openemr/interface/main/tasks/tasks.php?new=1', TASKS_TAB, expect.any(Function));
    });

    test('New task opens the form once the Tasks tab is forward: a tab already on the list at once, one sent there once loaded', () => {
        const openNewTaskForm = jest.fn();
        const frame = { location: { href: 'http://localhost/openemr/interface/main/tasks/tasks.php?new=1' }, openNewTaskForm };
        const order = [];
        const activateTabByName = jest.fn(() => order.push('forward'));
        openNewTaskForm.mockImplementation(() => {
            order.push('form');
            return true;
        });
        const win = fakeWindow({ navigateTab: jest.fn(), activateTabByName, frames: { [TASKS_TAB]: frame } });
        win.location.href = 'http://localhost/openemr/interface/patient_file/summary/demographics.php';

        openTasksTab('/interface/main/tasks/tasks.php?new=1', '/openemr', win);
        expect(win.top.navigateTab).not.toHaveBeenCalled();
        expect(order).toEqual(['forward', 'form']);

        let loaded;
        win.top.navigateTab = jest.fn((url, name, after) => {
            loaded = after;
        });
        frame.location.href = 'http://localhost/openemr/interface/main/tasks/tasks.php';
        openTasksTab('/interface/main/tasks/tasks.php?scope=all&new=1', '/openemr', win);
        expect(openNewTaskForm).toHaveBeenCalledTimes(1);
        loaded();
        expect(openNewTaskForm).toHaveBeenCalledTimes(2);

        openTasksTab('/interface/main/tasks/tasks.php', '/openemr', win);
        expect(openNewTaskForm).toHaveBeenCalledTimes(2);
    });

    test("New task loads a fresh form when the Tasks tab's form was switched to another patient", () => {
        const frame = {
            location: { href: 'http://localhost/openemr/interface/main/tasks/tasks.php?pid=5&new=1' },
            openNewTaskForm: jest.fn(() => false),
        };
        const win = fakeWindow({ navigateTab: jest.fn(), activateTabByName: jest.fn(), frames: { [TASKS_TAB]: frame } });
        win.location.href = 'http://localhost/openemr/interface/patient_file/summary/demographics.php';

        openTasksTab('/interface/main/tasks/tasks.php?pid=5&new=1', '/openemr', win);

        expect(frame.openNewTaskForm).toHaveBeenCalledTimes(1);
        expect(win.top.navigateTab).toHaveBeenCalledWith('/openemr/interface/main/tasks/tasks.php?pid=5&new=1', TASKS_TAB, expect.any(Function));
    });

    test("a task's arrow shows its details, then hides them", () => {
        document.body.innerHTML = `<div data-tasks-card data-webroot="/openemr">
            <button type="button" data-task-toggle="#d1" aria-expanded="false"><i class="fa fa-chevron-down"></i></button>
            <div id="d1" class="d-none">Asked for by Ada</div></div>`;
        initTasksCard(document, fakeWindow());
        const button = document.querySelector('[data-task-toggle]');
        const details = document.getElementById('d1');
        const icon = button.querySelector('.fa');

        button.click();
        expect(details.classList.contains('d-none')).toBe(false);
        expect(button.getAttribute('aria-expanded')).toBe('true');
        expect(icon.classList.contains('fa-chevron-up')).toBe(true);

        icon.click();
        expect(details.classList.contains('d-none')).toBe(true);
        expect(button.getAttribute('aria-expanded')).toBe('false');
        expect(icon.classList.contains('fa-chevron-down')).toBe(true);
    });
});

describe('new task form', () => {
    test('opening it puts the cursor in its first field', () => {
        document.body.innerHTML = `<div id="task-new"><form>
            <input type="hidden" name="action" value="create" />
            <select id="task-template"><option value="">A blank task</option></select>
            <textarea id="task-description"></textarea></form></div>`;

        focusFirstField(document.getElementById('task-new'));

        expect(document.activeElement.id).toBe('task-template');
    });

    test('a list loaded with the form already open (a New task link) puts the cursor in it', () => {
        page();
        document.getElementById('task-list').insertAdjacentHTML('beforeend',
            '<div id="task-new" class="collapse show"><form><textarea id="task-description"></textarea></form></div>');

        initTaskList(document, fakeWindow());

        expect(document.activeElement.id).toBe('task-description');
    });

    test('asked to open, a closed form is opened and an open one gets the cursor, since Bootstrap sends no shown event for it', () => {
        const collapse = jest.fn();
        const win = { jQuery: jest.fn(() => ({ collapse })) };
        document.body.innerHTML = '<div id="task-new" class="collapse"><form><textarea id="task-description"></textarea></form></div>';

        openNewTaskForm(document, win);
        expect(collapse).toHaveBeenCalledWith('show');

        document.getElementById('task-new').classList.add('show');
        expect(openNewTaskForm(document, win)).toBe(true);
        expect(collapse).toHaveBeenCalledTimes(1);
        expect(document.activeElement.id).toBe('task-description');
    });

    test('a form switched to another patient than the page was opened for is left for a fresh one', () => {
        const collapse = jest.fn();
        const win = { jQuery: jest.fn(() => ({ collapse })) };
        document.body.innerHTML = '<div id="task-new" class="collapse"><form><input type="hidden" id="task-pid" value="9" data-start="5"><textarea></textarea></form></div>';

        expect(openNewTaskForm(document, win)).toBe(false);
        expect(collapse).not.toHaveBeenCalled();
    });

    test('with no templates it starts at the description, past read-only fields', () => {
        document.body.innerHTML = `<div id="task-new"><form>
            <input type="text" id="task-patient-name" readonly />
            <textarea id="task-description"></textarea></form></div>`;

        focusFirstField(document.getElementById('task-new'));

        expect(document.activeElement.id).toBe('task-description');
    });
});
