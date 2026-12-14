/**
 * @jest-environment jsdom
 */

/**
 * The task list (public/js/tasks/task-list.js) and the dashboard's Tasks card
 * (public/js/tasks/tasks-card.js): a task's history loaded once when its panel opens, patient
 * names that open the chart with the CSRF token a patient switch needs, the patient chooser,
 * filters that apply on change, and card links that open the Tasks tab.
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
import { chartPath, historyUrl, initTaskList, loadHistory, openChart } from '../../public/js/tasks/task-list.js';
import { initTasksCard, openTasksTab, TASKS_TAB } from '../../public/js/tasks/tasks-card.js';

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
            <button type="button" data-task-history="${UUID}">More</button>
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
        win.fetch.mockResolvedValue({ ok: true, text: () => Promise.resolve('<ul><li>created</li></ul>') });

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
        expect(body.dataset.loaded).toBe('');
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

        form.querySelector('select').dispatchEvent(new Event('change'));
        expect(form.submit).toHaveBeenCalled();
    });

    test('a page without the task list is left alone', () => {
        document.body.innerHTML = '<p>Elsewhere</p>';
        expect(() => initTaskList(document, fakeWindow())).not.toThrow();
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
});
