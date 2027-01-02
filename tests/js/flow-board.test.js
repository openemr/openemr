/**
 * @jest-environment jsdom
 */

/**
 * Flow Board (library/js/flowBoard.js): dates and times shown once, the To date kept on or
 * after the From date, the status and room menus, and clicks that open the appointment dialog.
 *
 * Run with: npm run test:js -- tests/js/flow-board.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const board = new Function(
    fs.readFileSync(path.resolve(__dirname, '../../library/js/flowBoard.js'), 'utf8') +
    '\nreturn { flowBoardMarkRepeats, flowBoardDateKey, flowBoardKeepRange,' +
    ' flowBoardFormatDate, flowBoardDateRange, flowBoardMatchRange, flowBoardMarkChanges };'
)();

function row(date, time, hidden) {
    return `<tr${hidden ? ' style="display: none"' : ''}>
        <td data-flb-repeat="${date}"><span class="flb-when">${date}</span></td>
        <td data-flb-repeat="${date} ${time}"><span class="flb-when">${time}</span></td>
    </tr>`;
}

function shown(table) {
    return [...table.querySelectorAll('tbody tr')].map((tr) =>
        [...tr.querySelectorAll('[data-flb-repeat]')]
            .map((td) => (td.classList.contains('flb-repeat') ? '' : td.textContent.trim()))
            .join('|')
    );
}

describe('flowBoardMarkRepeats', () => {
    test('a date shows once per day and a time once per time', () => {
        document.body.innerHTML = `<table id="t"><tbody>
            ${row('2026-11-30', '08:00')}${row('2026-11-30', '08:00')}${row('2026-11-30', '08:30')}
            ${row('2026-12-01', '08:30')}${row('2026-12-01', '08:30')}
        </tbody></table>`;
        const table = document.getElementById('t');

        board.flowBoardMarkRepeats(table);

        expect(shown(table)).toEqual(['2026-11-30|08:00', '|', '|08:30', '2026-12-01|08:30', '|']);
    });

    test('rows hidden by a filter are skipped, and marks are cleared when they no longer repeat', () => {
        document.body.innerHTML = `<table id="t"><tbody>
            ${row('2026-11-30', '08:00')}${row('2026-11-30', '08:00')}
        </tbody></table>`;
        const table = document.getElementById('t');
        board.flowBoardMarkRepeats(table);

        table.querySelector('tr').style.display = 'none';
        board.flowBoardMarkRepeats(table);

        expect(shown(table)[1]).toBe('2026-11-30|08:00');
    });
});

describe('flowBoardDateKey and flowBoardKeepRange', () => {
    test.each([
        ['2026-11-30', 0, '20261130'],
        ['11/30/2026', 1, '20261130'],
        ['30/11/2026', 2, '20261130'],
        ['3/9/2026', 1, '20260309'],
        ['', 0, null],
        ['2026-11', 0, null],
    ])('%s in format %i', (value, format, expected) => {
        expect(board.flowBoardDateKey(value, format)).toBe(expected);
    });

    function inputs(from, to) {
        document.body.innerHTML = `<input id="f" value="${from}"><input id="t" value="${to}">`;
        return [document.getElementById('f'), document.getElementById('t')];
    }

    test('a To date before the From date becomes the From date', () => {
        const [from, to] = inputs('12/01/2026', '11/30/2026');

        expect(board.flowBoardKeepRange(from, to, 1)).toBe(true);
        expect(to.value).toBe('12/01/2026');
    });

    test.each([
        ['11/30/2026', '12/02/2026'],
        ['11/30/2026', '11/30/2026'],
        ['11/30/2026', ''],
    ])('From %s and To %s are left alone', (fromValue, toValue) => {
        const [from, to] = inputs(fromValue, toValue);

        expect(board.flowBoardKeepRange(from, to, 1)).toBe(false);
        expect(to.value).toBe(toValue);
    });

    test('changing either date keeps the range', () => {
        window.flowBoardConfig = { dateFormat: 0, menus: {}, text: { menuLabel: {} } };
        document.body.innerHTML = '<input id="form_from_date" value="2026-11-30"><input id="form_to_date" value="2026-11-30">';
        const from = document.getElementById('form_from_date');
        const to = document.getElementById('form_to_date');

        from.value = '2026-12-03';
        from.dispatchEvent(new Event('change', { bubbles: true }));
        expect(to.value).toBe('2026-12-03');

        to.value = '2026-12-01';
        to.dispatchEvent(new Event('change', { bubbles: true }));
        expect(to.value).toBe('2026-12-03');
    });
});

describe('menus and clicks', () => {
    beforeEach(() => {
        window.flowBoardConfig = {
            url: '/flow_board_change.php',
            csrfToken: 'token',
            dateFormat: 0,
            menus: {
                status: [{ id: '-', title: 'None' }, { id: '@', title: 'Arrived' }],
                room: [{ id: '', title: 'No room' }, { id: 1, title: 'Room 1' }],
                category: [{ id: 5, title: 'Office Visit' }, { id: 9, title: 'Established Patient' }],
                provider: [{ id: 7, title: 'Smith, Ann' }, { id: 8, title: 'Jones, Bo' }],
            },
            text: { menuLabel: { status: 'Change status', room: 'Change room', category: 'Change visit type', provider: 'Change provider' }, failed: 'Not saved.', redrawFailed: 'Saved; reload.', loadFailed: 'Not loaded.', retry: 'Retry', noneMatch: 'None match.', noneForDates: 'None on these dates.', clearFilters: 'Clear filters' },
        };
        window.refreshMe = jest.fn();
        window.calendarpopup = jest.fn();
        global.fetch = jest.fn(() => Promise.resolve({ ok: true, status: 200 }));
        document.body.innerHTML = `<table id="flb_table"><tbody><tr>
            <td class="flb-appt" data-flb-eid="768" data-flb-date="20261130"><span class="flb-when">08:00</span></td>
            <td class="flb-cell" id="status_cell"><button class="flb-badge" data-flb-choice="status" data-flb-eid="768" data-flb-value="-">None</button></td>
            <td><button class="flb-badge" data-flb-choice="room" data-flb-eid="768" data-flb-value="">–</button></td>
            <td><button class="flb-pick" data-flb-choice="provider" data-flb-eid="768" data-flb-value="7">Smith, Ann</button></td>
            <td><button class="flb-pick" data-flb-choice="category" data-flb-eid="768" data-flb-value="5">Office Visit</button></td>
            <td class="flb-cell" id="dialog_cell"><button class="flb-pick flb-appt" data-flb-eid="769" data-flb-date="20261130">Jones, Bo</button></td>
        </tr></tbody></table>`;
    });

    afterEach(() => {
        document.querySelectorAll('.flb-menu, .flb-toasts').forEach((element) => element.remove());
        document.body.click();
    });

    function badge(kind) {
        return document.querySelector(`[data-flb-choice="${kind}"]`);
    }

    function toasts() {
        return [...document.querySelectorAll('.flb-toasts .toast-body span')].map((item) => item.textContent);
    }

    function items() {
        return [...document.querySelectorAll('.flb-menu .flb-menu-item')];
    }

    test('a badge opens its menu with the current value marked, and closes it on a second click', () => {
        badge('status').click();

        expect(items().map((item) => item.textContent)).toEqual(['None', 'Arrived']);
        expect(document.querySelector('.flb-menu .active').textContent).toBe('None');
        expect(document.activeElement).toBe(items()[0]);
        expect(badge('status').getAttribute('aria-expanded')).toBe('true');

        badge('status').click();
        expect(items()).toEqual([]);
        expect(badge('status').getAttribute('aria-expanded')).toBe('false');
    });

    test('choosing a value saves it and redraws the board', async () => {
        badge('room').click();
        items()[1].click();
        await Promise.resolve();
        await Promise.resolve();

        expect(global.fetch).toHaveBeenCalledTimes(1);
        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('/flow_board_change.php');
        expect(Object.fromEntries(options.body)).toEqual({ flb_change: '1', csrf_token_form: 'token', eid: '768', room: '1', date: '20261130' });
        expect(window.refreshMe).toHaveBeenCalledWith(true);
        expect(items()).toEqual([]);
        expect(badge('room').getAttribute('data-flb-value')).toBe('1');
        expect(badge('room').textContent).toBe('Room 1');
        expect(toasts()).toEqual([]);
    });

    test('the Visit Type and Provider cells open their menus and save the id', async () => {
        badge('category').click();
        expect(items().map((item) => item.textContent)).toEqual(['Office Visit', 'Established Patient']);
        expect(document.querySelector('.flb-menu').getAttribute('aria-label')).toBe('Change visit type');
        items()[1].click();
        await Promise.resolve();
        await Promise.resolve();
        expect(Object.fromEntries(global.fetch.mock.calls[0][1].body)).toEqual({ flb_change: '1', csrf_token_form: 'token', eid: '768', category: '9', date: '20261130' });
        expect(badge('category').textContent).toBe('Established Patient');

        badge('provider').click();
        expect(document.querySelector('.flb-menu .active').textContent).toBe('Smith, Ann');
        items()[1].click();
        await Promise.resolve();
        expect(Object.fromEntries(global.fetch.mock.calls[1][1].body)).toEqual({ flb_change: '1', csrf_token_form: 'token', eid: '768', provider: '8', date: '20261130' });
    });

    test('a repeating or Visit List provider cell opens the appointment dialog instead', () => {
        document.querySelector('.flb-pick.flb-appt').click();
        expect(window.calendarpopup).toHaveBeenCalledWith('769', '20261130');
        expect(items()).toEqual([]);
    });

    test('a click anywhere in the cell acts as a click on its badge or value, once', () => {
        document.getElementById('status_cell').click();
        expect(items().map((item) => item.textContent)).toEqual(['None', 'Arrived']);
        document.getElementById('status_cell').click();
        expect(items()).toEqual([]);

        document.getElementById('dialog_cell').click();
        expect(window.calendarpopup).toHaveBeenCalledTimes(1);
        expect(window.calendarpopup).toHaveBeenCalledWith('769', '20261130');
    });

    test('a menu with no room below or above the cell stays inside the window', () => {
        const height = jest.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(360);
        const width = jest.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockReturnValue(200);
        const cell = document.getElementById('status_cell');
        cell.getBoundingClientRect = () => ({ top: 300, bottom: 324, left: 50, right: 150, width: 100, height: 24 });
        const innerHeight = window.innerHeight;
        window.innerHeight = 600;
        try {
            badge('status').click();
            expect(document.querySelector('.flb-menu').style.top).toBe('236px');
        } finally {
            window.innerHeight = innerHeight;
            height.mockRestore();
            width.mockRestore();
        }
    });

    test('the menu has a heading, marks the current value, and long lists get a search box', () => {
        badge('status').click();
        expect(document.querySelector('.flb-menu-header').textContent).toBe('Change status');
        expect(document.querySelector('.flb-menu .active').getAttribute('aria-checked')).toBe('true');
        expect(document.querySelector('.flb-menu-search')).toBeNull();
        document.body.click();

        window.flowBoardConfig.menus.category = Array.from({ length: 12 }, (unused, index) => ({ id: index + 1, title: `Type ${index + 1}` }));
        window.flowBoardConfig.menus.category.push({ id: 20, title: 'Established Patient' });
        badge('category').click();
        const search = document.querySelector('.flb-menu-search');
        expect(document.activeElement).toBe(search);
        search.value = 'establ';
        search.dispatchEvent(new Event('input'));
        expect(items().filter((item) => !item.hidden).map((item) => item.textContent)).toEqual(['Established Patient']);
        search.value = 'zzz';
        search.dispatchEvent(new Event('input'));
        expect(document.querySelector('.flb-menu-empty').hidden).toBe(false);
        search.value = 'type 1';
        search.dispatchEvent(new Event('input'));
        search.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', bubbles: true }));
        expect(Object.fromEntries(global.fetch.mock.calls[0][1].body)).toMatchObject({ category: '1' });
    });

    test('a saved change whose redraw fails keeps the new label, and says once that it was saved', async () => {
        // As refreshMe() does when its load fails.
        window.refreshMe = jest.fn(() => window.flowBoardLoadFailed());
        badge('status').click();
        items()[1].click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(badge('status').textContent).toBe('Arrived');
        expect(badge('status').getAttribute('data-flb-value')).toBe('@');
        expect(toasts()).toEqual(['Saved; reload.']);

        // A later failed load, not after a save, says only that the board was not loaded.
        document.querySelectorAll('.flb-toasts').forEach((element) => element.remove());
        window.flowBoardLoadFailed();
        expect(toasts()).toEqual(['Not loaded.']);
    });

    test('a saved value also goes on the row, where the filters read it', async () => {
        const row = badge('status').closest('tr');
        row.setAttribute('data-apptstatus', '-');
        row.setAttribute('data-apptcat', '5');
        badge('status').click();
        items()[1].click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        badge('category').click();
        items()[1].click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(row.getAttribute('data-apptstatus')).toBe('@');
        expect(row.getAttribute('data-apptcat')).toBe('9');
    });

    test('a saved status, visit type or provider applies the filters again at once; a room does not', async () => {
        window.refineMe = jest.fn();
        try {
            badge('category').click();
            items()[1].click();
            await new Promise((resolve) => setTimeout(resolve, 0));
            expect(window.refineMe).toHaveBeenCalledTimes(1);

            badge('room').click();
            items()[1].click();
            await new Promise((resolve) => setTimeout(resolve, 0));
            expect(window.refineMe).toHaveBeenCalledTimes(1);
        } finally {
            delete window.refineMe;
        }
    });

    test('a filter error after a save is not reported as a failed save, and the board still redraws', async () => {
        const consoleError = jest.spyOn(console, 'error').mockImplementation(() => {});
        window.refineMe = jest.fn(() => { throw new SyntaxError('Invalid regular expression'); });
        window.refreshMe = jest.fn();
        try {
            badge('status').click();
            items()[1].click();
            await new Promise((resolve) => setTimeout(resolve, 0));

            expect(badge('status').textContent).toBe('Arrived');
            expect(window.refreshMe).toHaveBeenCalledWith(true);
            expect(toasts()).toEqual([]);
        } finally {
            delete window.refineMe;
            delete window.refreshMe;
            consoleError.mockRestore();
        }
    });

    test('a badge is disabled while its save is pending, and enabled again after', async () => {
        let finish;
        global.fetch = jest.fn(() => new Promise((resolve) => { finish = resolve; }));
        badge('room').click();
        items()[1].click();

        expect(badge('room').disabled).toBe(true);
        badge('room').click();
        expect(items()).toEqual([]);

        finish({ ok: true, status: 200 });
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(badge('room').disabled).toBe(false);
        expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    test('a redraw while a save is pending keeps the new badge disabled, and the saved value shows on it', async () => {
        let finish;
        global.fetch = jest.fn(() => new Promise((resolve) => { finish = resolve; }));
        badge('room').click();
        items()[1].click();

        // The board redraws with the old value before the save is answered.
        const old = badge('room');
        const redrawn = old.cloneNode(true);
        redrawn.disabled = false;
        old.replaceWith(redrawn);
        window.flowBoardRedrawn(document.body);
        expect(badge('room')).toBe(redrawn);
        expect(redrawn.disabled).toBe(true);
        redrawn.click();
        expect(items()).toEqual([]);

        finish({ ok: true, status: 200 });
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(redrawn.disabled).toBe(false);
        expect(redrawn.getAttribute('data-flb-value')).toBe('1');
        expect(redrawn.textContent).toBe('Room 1');
        expect(global.fetch).toHaveBeenCalledTimes(1);
    });

    test('a board with no rows shown says so, and tells screen readers', () => {
        const root = document.createElement('div');
        document.body.appendChild(root);
        root.innerHTML = '<div><table><tbody><tr style="display: none"><td data-flb-eid="768" data-flb-date="20261130"></td></tr></tbody></table></div>';
        window.flowBoardRedrawn(root);

        expect(root.querySelector('.flb-empty').textContent).toBe('None on these dates.');
        expect(document.getElementById('flb_status').textContent).toBe('None on these dates.');
        expect(document.getElementById('flb_status').getAttribute('aria-live')).toBe('polite');

        root.querySelector('tr').style.display = '';
        window.flowBoardRedrawn(root);
        expect(root.querySelector('.flb-empty')).toBeNull();
        expect(document.getElementById('flb_status').textContent).toBe('');
    });

    test('a failed load says so, and Retry loads again', () => {
        jest.useFakeTimers();
        try {
            window.flowBoardLoadFailed();
            expect(toasts()).toEqual(['Not loaded.']);

            document.querySelector('.flb-toasts .btn-link').click();
            jest.runOnlyPendingTimers();
            expect(toasts()).toEqual([]);
            expect(window.refreshMe).toHaveBeenCalledWith(false, true);
        } finally {
            jest.useRealTimers();
        }
    });

    test('choosing the current value saves nothing', () => {
        badge('status').click();
        items()[0].click();

        expect(global.fetch).not.toHaveBeenCalled();
    });

    test('a failed save says so and leaves the board', async () => {
        global.fetch = jest.fn(() => Promise.resolve({ ok: false, status: 409 }));
        badge('status').click();
        items()[1].click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(toasts()).toEqual(['Not saved.']);
        expect(window.refreshMe).not.toHaveBeenCalled();
        expect(badge('status').disabled).toBe(false);
        expect(badge('status').getAttribute('data-flb-value')).toBe('-');
    });

    test('Escape closes the menu and returns to the badge; the arrows move between items', () => {
        badge('status').click();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown' }));
        expect(document.activeElement).toBe(items()[1]);
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'ArrowDown' }));
        expect(document.activeElement).toBe(items()[0]);

        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(items()).toEqual([]);
        expect(document.activeElement).toBe(badge('status'));
    });

    test('the arrows are left alone once focus leaves the menu', () => {
        badge('status').click();
        badge('room').focus();
        const arrow = new KeyboardEvent('keydown', { key: 'ArrowDown', cancelable: true });
        document.dispatchEvent(arrow);

        expect(arrow.defaultPrevented).toBe(false);
        expect(document.activeElement).toBe(badge('room'));
    });

    test('in fullscreen (kiosk) the menu opens inside the fullscreen element', () => {
        const table = document.getElementById('flb_table');
        Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => table });
        try {
            badge('status').click();
            const menu = document.querySelector('.flb-menu');
            expect(menu.parentElement).toBe(table);
            expect(menu.style.position).toBe('fixed');
        } finally {
            delete document.fullscreenElement;
        }
    });

    test('a date, time or order cell opens the appointment dialog', () => {
        document.querySelector('.flb-when').click();

        expect(window.calendarpopup).toHaveBeenCalledWith('768', '20261130');
    });

    test('a redraw closes a menu whose badge is gone', () => {
        badge('status').click();
        document.getElementById('flb_table').innerHTML = '<tbody></tbody>';

        window.flowBoardRedrawn(document.getElementById('flb_table'));

        expect(items()).toEqual([]);
    });

    test('a change refused because the appointment moved to another date says so and redraws the board', async () => {
        window.flowBoardConfig.text.changed = 'Moved; refresh.';
        global.fetch = jest.fn(() => Promise.resolve({
            ok: false, status: 409, json: () => Promise.resolve({ saved: false, reason: 'changed' })
        }));
        badge('status').click();
        items()[1].click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(toasts()).toEqual(['Moved; refresh.']);
        expect(badge('status').getAttribute('data-flb-value')).toBe('-');
        expect(badge('status').disabled).toBe(false);
        expect(window.refreshMe).toHaveBeenCalledWith(true);
    });

    test('a failed redraw after that refusal says the board was not loaded, not that a change was saved', async () => {
        window.flowBoardConfig.text.changed = 'Moved; refresh.';
        global.fetch = jest.fn(() => Promise.resolve({
            ok: false, status: 409, json: () => Promise.resolve({ saved: false, reason: 'changed' })
        }));
        window.refreshMe = jest.fn(() => window.flowBoardLoadFailed());
        badge('status').click();
        items()[1].click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(toasts()).toEqual(['Moved; refresh.', 'Not loaded.']);
    });

    test('another failed change, or an answer that is not JSON, says it was not saved and does not redraw', async () => {
        window.flowBoardConfig.text.changed = 'Moved; refresh.';
        global.fetch = jest.fn(() => Promise.resolve({
            ok: false, status: 500, json: () => Promise.reject(new Error('not JSON'))
        }));
        badge('status').click();
        items()[1].click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(toasts()).toEqual(['Not saved.']);
        expect(window.refreshMe).not.toHaveBeenCalled();
    });

    test('a row without its date sends no date', async () => {
        document.querySelectorAll('[data-flb-date]').forEach((cell) => cell.removeAttribute('data-flb-date'));
        badge('room').click();
        items()[1].click();
        await Promise.resolve();
        await Promise.resolve();

        expect(Object.fromEntries(global.fetch.mock.calls[0][1].body)).toEqual({ flb_change: '1', csrf_token_form: 'token', eid: '768', room: '1' });
    });
});

describe('filter menus', () => {
    function filterMenu(extra = '') {
        document.body.innerHTML = `<div class="flb-filters">
            <button type="button" id="form_apptcat_menu" class="flb-select" data-flb-select="form_apptcat" aria-expanded="false"${extra}>
                <span class="flb-select-text">Visit Categories</span>
            </button>
            <select id="form_apptcat" aria-label="Visit Categories" hidden>
                <option value="">Visit Categories</option>
                <option value="5">Office Visit</option>
                <option value="1">No Show</option>
                <option value="9" hidden>Only the board sets this</option>
            </select>
        </div>`;
        return {
            button: document.getElementById('form_apptcat_menu'),
            select: document.getElementById('form_apptcat'),
        };
    }

    function menuTexts() {
        return [...document.querySelectorAll('.flb-menu .flb-menu-item')].map((item) => item.textContent);
    }

    afterEach(() => {
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
    });

    test('the button opens a menu of the select\'s shown choices, the current one checked', () => {
        const { button, select } = filterMenu();
        select.value = '5';

        button.click();

        expect(document.querySelector('.flb-menu-header').textContent).toBe('Visit Categories');
        expect(menuTexts()).toEqual(['Visit Categories', 'Office Visit', 'No Show']);
        expect(document.querySelector('.flb-menu-item.active').textContent).toBe('Office Visit');
        expect(button.getAttribute('aria-expanded')).toBe('true');
    });

    test('a choice sets the select, fires its change event and shows on the button', () => {
        const { button, select } = filterMenu();
        const changed = jest.fn();
        select.addEventListener('change', changed);

        button.click();
        [...document.querySelectorAll('.flb-menu-item')].find((item) => item.textContent === 'No Show').click();

        expect(select.value).toBe('1');
        expect(changed).toHaveBeenCalledTimes(1);
        expect(button.textContent.trim()).toBe('No Show');
        expect(document.querySelector('.flb-menu')).toBeNull();
        expect(button.getAttribute('aria-expanded')).toBe('false');
    });

    test('choosing the current value changes nothing', () => {
        const { button, select } = filterMenu();
        const changed = jest.fn();
        select.addEventListener('change', changed);

        button.click();
        document.querySelector('.flb-menu-item.active').click();

        expect(changed).not.toHaveBeenCalled();
    });

    test('a second click on the button closes its menu', () => {
        const { button } = filterMenu();

        button.click();
        button.click();

        expect(document.querySelector('.flb-menu')).toBeNull();
    });

    test('a long list gets a search box, unless the select asks for none', () => {
        const { button, select } = filterMenu();
        for (let i = 0; i < 10; i++) {
            select.add(new Option('Extra ' + i, String(100 + i)));
        }

        button.click();
        expect(document.querySelector('.flb-menu-search')).not.toBeNull();
        button.click();

        select.setAttribute('data-flb-no-search', '');
        button.click();
        expect(document.querySelector('.flb-menu-search')).toBeNull();
    });

    test('Clear filters empties the select and the button shows its first choice', () => {
        const { button, select } = filterMenu();
        document.body.insertAdjacentHTML('beforeend', '<button type="button" id="flb_clear_filters"></button>');
        select.value = '1';
        button.querySelector('.flb-select-text').textContent = 'No Show';

        document.getElementById('flb_clear_filters').click();

        expect(select.value).toBe('');
        expect(button.textContent.trim()).toBe('Visit Categories');
    });
});

describe('date ranges', () => {
    // 2026-11-28 is a Saturday.
    test.each([
        ['today', 1, '2026-11-28', '2026-11-28'],
        ['yesterday', 1, '2026-11-27', '2026-11-27'],
        ['tomorrow', 1, '2026-11-29', '2026-11-29'],
        ['thisWeek', 1, '2026-11-23', '2026-11-29'],
        ['thisWeek', 0, '2026-11-22', '2026-11-28'],
        ['thisWeek', 6, '2026-11-28', '2026-12-04'],
        ['lastWeek', 1, '2026-11-16', '2026-11-22'],
        ['nextWeek', 1, '2026-11-30', '2026-12-06'],
        ['last7', 1, '2026-11-22', '2026-11-28'],
        ['next7', 1, '2026-11-28', '2026-12-04'],
        ['thisMonth', 1, '2026-11-01', '2026-11-30'],
        ['lastMonth', 1, '2026-10-01', '2026-10-31'],
        ['nextMonth', 1, '2026-12-01', '2026-12-31'],
    ])('%s with week starting on day %i', (choice, firstDay, from, to) => {
        expect(board.flowBoardDateRange(choice, '2026-11-28', null, null, firstDay)).toEqual({ from, to });
    });

    test('Day before and Day after step from the shown dates, across a month and a year', () => {
        expect(board.flowBoardDateRange('dayBefore', '2026-11-28', '20260301', '20260305', 1)).toEqual({ from: '2026-02-28', to: '2026-02-28' });
        expect(board.flowBoardDateRange('dayAfter', '2026-11-28', '20261225', '20261231', 1)).toEqual({ from: '2027-01-01', to: '2027-01-01' });
        expect(board.flowBoardDateRange('dayBefore', '2026-11-28', null, null, 1)).toBeNull();
        expect(board.flowBoardDateRange('', '2026-11-28', null, null, 1)).toBeNull();
    });

    test('the menu shows the choice that gives the dates, or custom dates', () => {
        expect(board.flowBoardMatchRange('2026-11-28', '20261128', '20261128', 1)).toBe('today');
        expect(board.flowBoardMatchRange('2026-11-28', '20261130', '20261206', 1)).toBe('nextWeek');
        expect(board.flowBoardMatchRange('2026-11-28', '20261101', '20261130', 1)).toBe('thisMonth');
        expect(board.flowBoardMatchRange('2026-11-28', '20261102', '20261130', 1)).toBe('');
    });

    test.each([
        [0, '2026-03-04'],
        [1, '03/04/2026'],
        [2, '04/03/2026'],
    ])('dates are written in date format %i', (format, expected) => {
        expect(board.flowBoardFormatDate('2026-03-04', format)).toBe(expected);
    });
});

describe('flowBoardMarkChanges', () => {
    function table(status, room) {
        const element = document.createElement('table');
        element.innerHTML = `<tbody>
            <tr data-apptstatus="${status}"><td data-flb-eid="768" data-flb-date="20261130"></td>
                <td><button class="flb-badge">${status}</button></td><td><button class="flb-badge">${room}</button></td></tr>
            <tr data-apptstatus="-"><td data-flb-eid="769" data-flb-date="20261130"></td>
                <td><button class="flb-badge">-</button></td><td><button class="flb-badge">–</button></td></tr>
        </tbody>`;
        return element;
    }

    function changed(element) {
        return [...element.querySelectorAll('tr')].map((tr) => tr.classList.contains('flb-changed'));
    }

    test('the first load marks nothing; later loads mark rows whose status or room changed', () => {
        const first = table('-', '–');
        const shown = board.flowBoardMarkChanges(first, null);
        expect(changed(first)).toEqual([false, false]);

        const second = table('@', '–');
        const next = board.flowBoardMarkChanges(second, shown);
        expect(changed(second)).toEqual([true, false]);

        const third = table('@', 'Room 1');
        board.flowBoardMarkChanges(third, next);
        expect(changed(third)).toEqual([true, false]);
    });
});

describe('the Settings box', () => {
    beforeEach(() => {
        window.flowBoardConfig = {
            url: '/patient_tracker.php',
            settingsUrl: '/user_settings.php',
            openPatientSettings: { newTab: 'flb.setting_new_tab', newWindow: 'flb.setting_new_window' },
            csrfToken: 'token',
            text: { failed: 'Not saved.' },
        };
        global.fetch = jest.fn(() => Promise.resolve({ ok: true, status: 200 }));
        document.body.innerHTML = `<div class="flb-settings-host">
            <button type="button" data-flb-action="settings" aria-expanded="false">Settings</button>
            <div id="flb_settings" hidden>
                <input type="radio" name="flb_open_patient" id="this" value="thisTab" checked>
                <input type="radio" name="flb_open_patient" id="tab" value="newTab">
            </div>
        </div><p id="elsewhere">Board</p>`;
    });

    function box() {
        return document.getElementById('flb_settings');
    }

    test('opens from its button, and closes when the pointer leaves it', () => {
        document.querySelector('[data-flb-action="settings"]').click();
        expect(box().hidden).toBe(false);
        expect(document.querySelector('[data-flb-action="settings"]').getAttribute('aria-expanded')).toBe('true');

        box().dispatchEvent(new MouseEvent('mouseout', { bubbles: true, relatedTarget: document.querySelector('[data-flb-action="settings"]') }));
        expect(box().hidden).toBe(false);

        box().dispatchEvent(new MouseEvent('mouseout', { bubbles: true, relatedTarget: document.getElementById('elsewhere') }));
        expect(box().hidden).toBe(true);
    });

    test('closes on a click elsewhere', () => {
        document.querySelector('[data-flb-action="settings"]').click();
        document.getElementById('elsewhere').click();
        expect(box().hidden).toBe(true);
    });

    function saves() {
        return global.fetch.mock.calls.map(([url, options]) => [url, Object.fromEntries(options.body)]);
    }

    test('a choice is saved at once, one setting after the other, the other one turned off first', async () => {
        document.querySelector('[data-flb-action="settings"]').click();
        document.getElementById('tab').click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(saves()).toEqual([
            ['/user_settings.php', { csrf_token_form: 'token', target: 'flb.setting_new_window', setting: ' ' }],
            ['/user_settings.php', { csrf_token_form: 'token', target: 'flb.setting_new_tab', setting: 'checked' }],
        ]);
    });

    test('a choice made while an earlier one is saving waits for it, so the last choice is saved', async () => {
        const answers = [];
        global.fetch = jest.fn(() => new Promise((resolve) => answers.push(resolve)));
        const answerAll = async () => {
            for (let i = 0; i < 10 && answers.length > 0; i++) {
                answers.shift()({ ok: true, status: 200 });
                await new Promise((resolve) => setTimeout(resolve, 0));
            }
        };
        document.body.insertAdjacentHTML('beforeend', '<input type="radio" name="flb_open_patient" id="window" value="newWindow">');

        document.getElementById('window').click();
        document.getElementById('tab').click();
        await new Promise((resolve) => setTimeout(resolve, 0));
        // Only the first choice's first request has been sent.
        expect(saves()).toHaveLength(1);
        await answerAll();

        expect(saves().map(([, body]) => [body.target, body.setting])).toEqual([
            ['flb.setting_new_tab', ' '],
            ['flb.setting_new_window', 'checked'],
            ['flb.setting_new_window', ' '],
            ['flb.setting_new_tab', 'checked'],
        ]);
    });

    test('when turning the other setting off fails, the choice is not turned on', async () => {
        global.fetch = jest.fn(() => Promise.resolve({ ok: false, status: 500 }));
        document.getElementById('tab').click();
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(saves()).toEqual([
            ['/user_settings.php', { csrf_token_form: 'token', target: 'flb.setting_new_window', setting: ' ' }],
        ]);
        expect([...document.querySelectorAll('.flb-toasts .toast-body span')].map((item) => item.textContent)).toEqual(['Not saved.']);
        document.querySelectorAll('.flb-toasts').forEach((element) => element.remove());
    });
});

describe('redraws and the date range', () => {
    beforeEach(() => {
        window.flowBoardConfig = { dateFormat: 0, today: '2026-11-30', firstDayOfWeek: 0, text: { noneMatch: 'None match.', noneForDates: 'None on these dates.' } };
        window.refreshMe = jest.fn();
        document.body.innerHTML = `<input id="form_from_date" value="2026-11-30"><input id="form_to_date" value="2026-11-30">
            <select id="flb_date_range"><option value="">Custom</option><option value="today">Today</option></select>
            <select id="form_apptcat"><option value="">All</option></select>
            <div id="flb_table"></div>`;
    });

    function draw(status, today) {
        const root = document.getElementById('flb_table');
        root.innerHTML = `<table><thead data-flb-today="${today || '2026-11-30'}"></thead><tbody>
            <tr data-apptstatus="${status}"><td data-flb-eid="768" data-flb-date="20261130"></td>
            <td><button class="flb-badge">${status}</button></td></tr></tbody></table>`;
        window.flowBoardRedrawn(root);
        return root.querySelector('tr');
    }

    test("a timer redraw of the old view, answered during a reload's delay, is not the new view's baseline", () => {
        jest.useFakeTimers();
        try {
            draw('-');
            document.getElementById('form_apptcat').dispatchEvent(new Event('change', { bubbles: true }));
            // The old view's timer redraw arrives before the reload is sent.
            draw('@');
            jest.runOnlyPendingTimers();
            expect(window.refreshMe).toHaveBeenCalledWith(false, true);

            // The new view's first table marks nothing as changed.
            expect(draw('x').classList.contains('flb-changed')).toBe(false);
        } finally {
            jest.useRealTimers();
        }
    });

    test("a board left open overnight takes today from the newest table", () => {
        draw('-', '2026-12-01');
        const menu = document.getElementById('flb_date_range');
        // The shown dates are no longer today, so Today can be chosen again.
        expect(menu.value).toBe('');

        menu.value = 'today';
        menu.dispatchEvent(new Event('change', { bubbles: true }));
        expect(document.getElementById('form_from_date').value).toBe('2026-12-01');
        expect(document.getElementById('form_to_date').value).toBe('2026-12-01');
    });
});

describe('the Exit kiosk button', () => {
    let fullscreen = null;

    beforeAll(() => {
        Object.defineProperty(document, 'fullscreenElement', { configurable: true, get: () => fullscreen });
        document.exitFullscreen = jest.fn(() => {
            fullscreen = null;
            document.dispatchEvent(new Event('fullscreenchange'));
            return Promise.resolve();
        });
    });

    afterAll(() => {
        delete document.fullscreenElement;
        delete document.exitFullscreen;
    });

    beforeEach(() => {
        window.flowBoardConfig = { text: { exitKiosk: 'Exit kiosk' } };
        document.body.innerHTML = '<div id="flb_table"><table><tbody><tr><td>Row</td></tr></tbody></table></div>';
    });

    function button() {
        return document.querySelector('.flb-kiosk-exit');
    }

    test('shows in kiosk mode, survives a redraw, fades when idle, and leaves kiosk mode', () => {
        jest.useFakeTimers();
        try {
            const board = document.getElementById('flb_table');
            fullscreen = board;
            document.dispatchEvent(new Event('fullscreenchange'));
            expect(board.contains(button())).toBe(true);
            expect(button().getAttribute('aria-label')).toBe('Exit kiosk');

            board.innerHTML = '<table><tbody><tr><td>New row</td></tr></tbody></table>';
            window.flowBoardRedrawn(board);
            expect(board.contains(button())).toBe(true);

            jest.advanceTimersByTime(3000);
            expect(button().classList.contains('flb-kiosk-idle')).toBe(true);
            document.dispatchEvent(new MouseEvent('mousemove'));
            expect(button().classList.contains('flb-kiosk-idle')).toBe(false);

            button().click();
            expect(document.exitFullscreen).toHaveBeenCalled();
            expect(button()).toBeNull();
        } finally {
            jest.useRealTimers();
        }
    });
});

describe('the PID and Patient cells', () => {
    beforeEach(() => {
        window.flowBoardConfig = { text: {} };
        window.topatient = jest.fn(() => false);
        document.body.innerHTML = `<table><tbody><tr>
            <td class="flb-chart" data-flb-pid="15" data-flb-enc="41">15</td>
            <td class="flb-chart" data-flb-pid="15" data-flb-enc="41"><a href="#" onclick="return topatient('15','41')">Emmerich, Garth</a></td>
        </tr></tbody></table>`;
    });

    test('a click anywhere in the cell opens the chart', () => {
        document.querySelector('td').click();
        expect(window.topatient).toHaveBeenCalledWith('15', '41');
    });

    test("the name's own link opens it once, not twice", () => {
        document.querySelector('a').click();
        expect(window.topatient).toHaveBeenCalledTimes(1);
    });
});
