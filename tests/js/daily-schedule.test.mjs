/**
 * @jest-environment jsdom
 */

/**
 * The Daily Schedule window (public/js/calendar-schedule/daily-schedule.js): a patient's lines
 * take the status color, the category or a double-click opens the appointment dialog and the
 * page reloads after it closes, the name opens the patient in the patient tab, and Print prints.
 *
 * Run with: npm run test:js -- tests/js/daily-schedule.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import {
    appointmentUrl, csrfToken, dropPlace, editInPlace, initDailySchedule, openPatient, PATIENT_TAB, patientUrl,
    readableTextColor, setUpVisitListDrag,
} from '../../public/js/calendar-schedule/daily-schedule.js';

function page() {
    document.body.innerHTML = `
        <div data-oe-schedule data-webroot="/oe">
            <table>
                <tbody data-oe-appointment="5" data-oe-date="2026-03-09" data-oe-status-color="#FFDDDD">
                    <tr>
                        <td><button data-oe-open="patient" data-oe-pid="10">Doe, Jane</button></td>
                        <td><button data-oe-open="appointment">Office Visit</button></td>
                    </tr>
                    <tr><td class="second">Apt 2</td><td></td></tr>
                </tbody>
                <tbody data-oe-appointment="6" data-oe-date="2026-03-09" data-oe-status-color="">
                    <tr><td></td></tr>
                </tbody>
            </table>
            <button data-oe-print>Print</button>
        </div>`;
}

describe('daily schedule', () => {
    test('the appointment dialog URL takes the date without dashes', () => {
        expect(appointmentUrl('/oe', '5', '2026-03-09'))
            .toBe('/oe/interface/main/calendar/add_edit_event.php?date=20260309&eid=5&prov=0');
    });

    test('the patient URL carries the CSRF token', () => {
        expect(patientUrl('/oe', '10', 'tok'))
            .toBe('/oe/interface/patient_file/summary/demographics.php?set_pid=10&csrf_token_form=tok');
    });

    test('a patient opens in the patient tab', () => {
        const top = {
            restoreSession: jest.fn(),
            csrf_token_js: 'tok',
            navigateTab: jest.fn((url, name, after) => after()),
            activateTabByName: jest.fn(),
        };
        openPatient('/oe', '10', { top });
        expect(top.restoreSession).toHaveBeenCalled();
        expect(top.navigateTab.mock.calls[0][0]).toContain('set_pid=10');
        expect(top.navigateTab.mock.calls[0][1]).toBe(PATIENT_TAB);
        expect(top.activateTabByName).toHaveBeenCalledWith(PATIENT_TAB, true);
    });

    test('outside the tabs a patient opens in this window', () => {
        const win = { top: {}, location: { href: '' } };
        openPatient('/oe', '10', win);
        expect(win.location.href).toContain('set_pid=10');
    });

    test('lines, the category, a double-click, the name and Print', () => {
        page();
        const win = {
            top: { restoreSession: jest.fn(), csrf_token_js: 'tok', navigateTab: jest.fn() },
            dlgopen: jest.fn(),
            print: jest.fn(),
            location: { reload: jest.fn() },
        };
        initDailySchedule(document, win);

        const groups = document.querySelectorAll('[data-oe-appointment]');
        groups[0].querySelectorAll('tr').forEach((row) => {
            expect(row.style.backgroundColor).toBe('rgb(255, 221, 221)');
            expect(row.style.color).toBe('rgb(0, 0, 0)');
        });
        expect(groups[1].querySelector('tr').style.backgroundColor).toBe('');

        document.querySelector('[data-oe-open="appointment"]').click();
        expect(win.dlgopen.mock.calls[0][0]).toBe('/oe/interface/main/calendar/add_edit_event.php?date=20260309&eid=5&prov=0');
        expect(win.dlgopen.mock.calls[0][6]).toEqual({ onClosed: 'dailyScheduleReload' });
        win.dailyScheduleReload();
        expect(win.location.reload).toHaveBeenCalled();

        document.querySelector('.second').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }));
        expect(win.dlgopen).toHaveBeenCalledTimes(2);
        document.querySelector('[data-oe-open="patient"]').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }));
        expect(win.dlgopen).toHaveBeenCalledTimes(2);

        document.querySelector('[data-oe-open="patient"]').click();
        expect(win.top.navigateTab.mock.calls[0][0]).toContain('set_pid=10');

        document.querySelector('[data-oe-print]').click();
        expect(win.print).toHaveBeenCalled();
    });

    test('the CSRF token comes from the tab shell, else from the page itself', () => {
        document.body.innerHTML = '<div data-oe-schedule data-csrf="page-tok"></div>';
        expect(csrfToken({ top: { csrf_token_js: 'shell-tok' }, document })).toBe('shell-tok');
        // A schedule opened in a window of its own is its own top, with no token there.
        const own = { document };
        own.top = own;
        expect(csrfToken(own)).toBe('page-tok');
        own.location = { href: '' };
        openPatient('/oe', '10', own);
        expect(own.location.href).toContain('csrf_token_form=page-tok');
        expect(csrfToken({ top: {} })).toBe('');
    });

    test('text on a status color is black or white, whichever reads', () => {
        expect(readableTextColor('#FEFDCF')).toBe('#000');
        expect(readableTextColor('rgb(255, 221, 221)')).toBe('#000');
        expect(readableTextColor('#036')).toBe('#fff');
        expect(readableTextColor('rgba(20, 20, 60, 1)')).toBe('#fff');
        expect(readableTextColor('teal-ish')).toBe('');
    });

    test('a page without the schedule is left alone', () => {
        document.body.innerHTML = '<div></div>';
        expect(() => initDailySchedule(document, {})).not.toThrow();
    });

    test('a status changes in place: its choices, then the pick saved and the page reloaded', async () => {
        document.body.innerHTML = '<td><button data-oe-edit="status" aria-label="Change status: None">None</button></td>';
        const answers = [
            { current: '-', options: [{ value: '-', label: '- None' }, { value: '@', label: '@ Arrived' }] },
            { saved: true },
        ];
        const win = {
            top: { restoreSession: jest.fn(), csrf_token_js: 'tok' },
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve(answers.shift()) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
            confirm: jest.fn(),
        };
        editInPlace(document.querySelector('button'), '5', { win, webroot: '/oe', text: { refused: 'r', failed: 'f', anyway: 'a' } });
        await new Promise((resolve) => setTimeout(resolve, 0));

        const select = document.querySelector('select.daily-schedule-choices');
        expect([...select.options].map((option) => option.textContent)).toEqual(['- None', '@ Arrived']);
        expect(select.value).toBe('-');
        const asked = Object.fromEntries(win.fetch.mock.calls[0][1].body);
        expect(asked).toEqual({ csrf_token_form: 'tok', pc_change: '1', eid: '5', field: 'status', options: '1' });

        select.value = '@';
        select.dispatchEvent(new Event('change'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        const saved = Object.fromEntries(win.fetch.mock.calls[1][1].body);
        expect(saved).toMatchObject({ eid: '5', field: 'status', expect: '-', value: '@', anyway: '' });
        expect(win.location.reload).toHaveBeenCalled();
        expect(win.alert).not.toHaveBeenCalled();
    });

    test('Escape puts the value back without saving', async () => {
        document.body.innerHTML = '<td><button data-oe-edit="category">Office Visit</button></td>';
        const win = {
            top: {},
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve({ current: '5', options: [{ value: '5', label: 'Office Visit' }] }) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
        };
        editInPlace(document.querySelector('button'), '7', { win, webroot: '', text: { refused: 'r', failed: 'f', anyway: 'a' } });
        await new Promise((resolve) => setTimeout(resolve, 0));
        document.querySelector('select').dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(document.querySelector('select')).toBeNull();
        expect(document.querySelector('button').textContent).toBe('Office Visit');
        expect(win.fetch).toHaveBeenCalledTimes(1);
    });

    test('a comment changes in a text box: Enter saves it, sent as typed', async () => {
        document.body.innerHTML = '<table><tbody draggable="true"><tr><td><button data-oe-edit="comment">old</button></td></tr></tbody></table>';
        const answers = [{ current: 'old', options: [] }, { saved: true }];
        const win = {
            top: {},
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve(answers.shift()) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
            confirm: jest.fn(),
        };
        editInPlace(document.querySelector('button'), '9', { win, webroot: '', text: { refused: 'r', failed: 'f', anyway: 'a' } });
        await new Promise((resolve) => setTimeout(resolve, 0));

        const input = document.querySelector('input.daily-schedule-comment-input');
        expect(input.value).toBe('old');
        expect(input.maxLength).toBe(1000);
        expect(document.querySelector('tbody').getAttribute('draggable')).toBe('false');
        input.value = 'new note';
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(Object.fromEntries(win.fetch.mock.calls[1][1].body)).toMatchObject({ eid: '9', field: 'comment', expect: 'old', value: 'new note' });
        expect(win.location.reload).toHaveBeenCalled();
    });

    test('a follow-up interval changes in a text box of at most 64 characters', async () => {
        document.body.innerHTML = '<table><tbody><tr><td><button data-oe-edit="followup">4 wks</button></td></tr></tbody></table>';
        const answers = [{ current: '4 wks' }, { saved: true }];
        const win = {
            top: {},
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve(answers.shift()) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
            confirm: jest.fn(),
        };
        editInPlace(document.querySelector('button'), '9', { win, webroot: '', text: { refused: 'r', failed: 'f', anyway: 'a' } });
        await new Promise((resolve) => setTimeout(resolve, 0));

        const input = document.querySelector('input');
        expect(input.value).toBe('4 wks');
        expect(input.maxLength).toBe(64);
        input.value = '6 wks';
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter' }));
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(Object.fromEntries(win.fetch.mock.calls[1][1].body)).toMatchObject({ eid: '9', field: 'followup', expect: '4 wks', value: '6 wks' });
        expect(win.alert).not.toHaveBeenCalled();
    });

    test('Enter that confirms an IME candidate does not save the comment', async () => {
        document.body.innerHTML = '<table><tbody><tr><td><button data-oe-edit="comment">old</button></td></tr></tbody></table>';
        const win = {
            top: {},
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve({ current: 'old', options: [] }) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
        };
        editInPlace(document.querySelector('button'), '9', { win, webroot: '', text: { refused: 'r', failed: 'f', anyway: 'a' } });
        await new Promise((resolve) => setTimeout(resolve, 0));
        const input = document.querySelector('input');
        input.value = 'new';
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', isComposing: true }));
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Enter', keyCode: 229 }));
        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', isComposing: true }));
        expect(document.querySelector('input')).toBe(input);
        expect(input.disabled).toBe(false);
        expect(win.fetch).toHaveBeenCalledTimes(1);
    });

    test('an unchanged comment puts the button back when the box is left', async () => {
        document.body.innerHTML = '<table><tbody draggable="true"><tr><td><button data-oe-edit="comment"></button></td></tr></tbody></table>';
        const win = {
            top: {},
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve({ current: '', options: [] }) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
        };
        editInPlace(document.querySelector('button'), '9', { win, webroot: '', text: { refused: 'r', failed: 'f', anyway: 'a' } });
        await new Promise((resolve) => setTimeout(resolve, 0));
        document.querySelector('input').dispatchEvent(new Event('blur'));
        expect(document.querySelector('input')).toBeNull();
        expect(document.querySelector('tbody').getAttribute('draggable')).toBe('true');
        expect(win.fetch).toHaveBeenCalledTimes(1);
    });

    test('a too-long comment says so', async () => {
        document.body.innerHTML = '<td><button data-oe-edit="comment">x</button></td>';
        const answers = [{ current: 'x', options: [] }, { saved: false, reason: 'too_long' }];
        const win = {
            top: {},
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve(answers.shift()) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
        };
        editInPlace(document.querySelector('button'), '9', { win, webroot: '', text: { refused: 'r', failed: 'f', anyway: 'a', tooLong: 'long' } });
        await new Promise((resolve) => setTimeout(resolve, 0));
        const input = document.querySelector('input');
        input.value = 'y';
        input.dispatchEvent(new Event('blur'));
        await new Promise((resolve) => setTimeout(resolve, 0));
        expect(win.alert).toHaveBeenCalledWith('long');
    });

    test('a dropped patient takes the place of the one it lands on', () => {
        expect(dropPlace(3, 1)).toEqual({ position: 1, side: 'before' });
        expect(dropPlace(1, 3)).toEqual({ position: 3, side: 'after' });
        expect(dropPlace(2, 2)).toBeNull();
        expect(dropPlace(Number.NaN, 2)).toBeNull();
    });

    test('dragging a Visit List patient onto another on its list saves its new Order #', async () => {
        document.body.innerHTML = `<div data-oe-schedule><table>
            <tbody data-oe-appointment="11" data-oe-drag="100" data-oe-order="1"><tr><td>a</td></tr></tbody>
            <tbody data-oe-appointment="12" data-oe-drag="100" data-oe-order="2"><tr><td>b</td></tr></tbody>
            <tbody data-oe-appointment="13" data-oe-drag="100" data-oe-order="3"><tr><td>c</td></tr></tbody>
            <tbody data-oe-appointment="21" data-oe-drag="200" data-oe-order="1"><tr><td>d</td></tr></tbody>
        </table></div>`;
        const win = {
            top: {},
            fetch: jest.fn(() => Promise.resolve({ json: () => Promise.resolve({ saved: true }) })),
            location: { reload: jest.fn() },
            alert: jest.fn(),
        };
        const root = document.querySelector('[data-oe-schedule]');
        setUpVisitListDrag(root, { win, webroot: '', text: { failed: 'f', anyway: 'a' } });
        const [first, , third, other] = root.querySelectorAll('tbody');
        expect(third.getAttribute('draggable')).toBe('true');
        const fire = (target, type) => {
            const event = new Event(type, { bubbles: true, cancelable: true });
            target.dispatchEvent(event);
            return event;
        };

        fire(third, 'dragstart');
        expect(fire(other, 'dragover').defaultPrevented).toBe(false);
        expect(fire(first, 'dragover').defaultPrevented).toBe(true);
        expect(first.classList.contains('daily-schedule-drop-before')).toBe(true);
        fire(first, 'drop');
        await new Promise((resolve) => setTimeout(resolve, 0));

        expect(first.classList.contains('daily-schedule-drop-before')).toBe(false);
        expect(Object.fromEntries(win.fetch.mock.calls[0][1].body)).toMatchObject({ eid: '13', field: 'order', expect: '3', value: '1' });
        expect(win.location.reload).toHaveBeenCalled();
    });

    test('a repeating Visit List takes drops only from its own date', () => {
        document.body.innerHTML = `<div data-oe-schedule><table>
            <tbody data-oe-appointment="11" data-oe-date="2026-03-09" data-oe-drag="100" data-oe-order="1"><tr><td>a</td></tr></tbody>
            <tbody data-oe-appointment="12" data-oe-date="2026-03-10" data-oe-drag="100" data-oe-order="2"><tr><td>b</td></tr></tbody>
        </table></div>`;
        const win = { top: {}, fetch: jest.fn(), location: { reload: jest.fn() }, alert: jest.fn() };
        const root = document.querySelector('[data-oe-schedule]');
        setUpVisitListDrag(root, { win, webroot: '', text: { failed: 'f', anyway: 'a' } });
        const [monday, tuesday] = root.querySelectorAll('tbody');
        const fire = (target, type) => {
            const event = new Event(type, { bubbles: true, cancelable: true });
            target.dispatchEvent(event);
            return event;
        };

        fire(monday, 'dragstart');
        expect(fire(tuesday, 'dragover').defaultPrevented).toBe(false);
        fire(tuesday, 'drop');
        expect(win.fetch).not.toHaveBeenCalled();
    });
});
