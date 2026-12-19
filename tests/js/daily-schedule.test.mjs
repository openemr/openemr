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
    appointmentUrl, editInPlace, initDailySchedule, openPatient, PATIENT_TAB, patientUrl,
} from '../../public/js/calendar-schedule/daily-schedule.js';

function page() {
    document.body.innerHTML = `
        <div class="daily-schedule" data-webroot="/oe">
            <table>
                <tbody class="daily-schedule-patient-group" data-eid="5" data-date="2026-03-09" data-status-color="#FFDDDD">
                    <tr>
                        <td><button class="daily-schedule-patient" data-pid="10">Doe, Jane</button></td>
                        <td><button class="daily-schedule-appointment">Office Visit</button></td>
                    </tr>
                    <tr><td class="second">Apt 2</td><td></td></tr>
                </tbody>
                <tbody class="daily-schedule-patient-group" data-eid="6" data-date="2026-03-09" data-status-color="">
                    <tr><td></td></tr>
                </tbody>
            </table>
            <button class="daily-schedule-print">Print</button>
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

        const groups = document.querySelectorAll('.daily-schedule-patient-group');
        groups[0].querySelectorAll('tr').forEach((row) => {
            expect(row.style.backgroundColor).toBe('rgb(255, 221, 221)');
        });
        expect(groups[1].querySelector('tr').style.backgroundColor).toBe('');

        document.querySelector('.daily-schedule-appointment').click();
        expect(win.dlgopen.mock.calls[0][0]).toBe('/oe/interface/main/calendar/add_edit_event.php?date=20260309&eid=5&prov=0');
        expect(win.dlgopen.mock.calls[0][6]).toEqual({ onClosed: 'dailyScheduleReload' });
        win.dailyScheduleReload();
        expect(win.location.reload).toHaveBeenCalled();

        document.querySelector('.second').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }));
        expect(win.dlgopen).toHaveBeenCalledTimes(2);
        document.querySelector('.daily-schedule-patient').dispatchEvent(new MouseEvent('dblclick', { bubbles: true }));
        expect(win.dlgopen).toHaveBeenCalledTimes(2);

        document.querySelector('.daily-schedule-patient').click();
        expect(win.top.navigateTab.mock.calls[0][0]).toContain('set_pid=10');

        document.querySelector('.daily-schedule-print').click();
        expect(win.print).toHaveBeenCalled();
    });

    test('a page without the schedule is left alone', () => {
        document.body.innerHTML = '<div></div>';
        expect(() => initDailySchedule(document, {})).not.toThrow();
    });

    test('a status changes in place: its choices, then the pick saved and the page reloaded', async () => {
        document.body.innerHTML = '<td><button class="daily-schedule-change" data-field="status" aria-label="Change status: None">None</button></td>';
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
        document.body.innerHTML = '<td><button class="daily-schedule-change" data-field="category">Office Visit</button></td>';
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
});
