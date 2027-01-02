/**
 * @jest-environment jsdom
 */

/**
 * Tests that setpatient() in the appointment editor clears the follow-up only when
 * another patient is chosen.
 *
 * With Live Patient Search on, typing in the Patient box clears form_pid before the
 * next patient is chosen, so the check compares against the patient chosen last,
 * not form_pid.
 *
 * Run with: npm run test:js -- tests/js/add-edit-event-followup-patient.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const reasonsSrc = fs.readFileSync(path.resolve(__dirname, '../../library/js/appointmentReasons.js'), 'utf8');
const src = fs.readFileSync(
    path.resolve(__dirname, '../../interface/main/calendar/add_edit_event.js'),
    'utf8'
);

let setpatient;

function renderForm(pid, followup) {
    document.body.innerHTML = `
        <form>
            <input type="text" name="form_patient" value="" />
            <input type="hidden" name="form_pid" value="${pid}" />
            <input type="text" name="form_followup_interval" value="${followup}" />
            <input type="hidden" name="form_reason" id="form_reason" value="Fever; knee" />
            <div data-appointment-reasons='{"choices":[],"maxLength":255}'></div>
        </form>
        <div id="dob_row"></div>
    `;

    // Browsers expose each named control as a property of its form; jsdom does not.
    const form = document.forms[0];
    Array.from(form.elements).forEach((control) => {
        form[control.name] = control;
    });

    window.addEditEventConfig = {userId: 0, webRoot: '', eid: 0, translations: {}};
    setpatient = new Function(`${reasonsSrc}
${src}\nreturn setpatient;`)();
    // The page has loaded: the editor notes the patient it opened with.
    document.dispatchEvent(new Event('DOMContentLoaded'));
}

function form() {
    return document.forms[0];
}

describe('setpatient() and the follow-up', () => {
    test('keeps the follow-up when the same patient is chosen again after the box was cleared', () => {
        renderForm('7', '2 wk');

        form().form_pid.value = '';
        setpatient(7, 'Doe', 'Jane', '1970-01-01');

        expect(form().form_followup_interval.value).toBe('2 wk');
        expect(form().form_pid.value).toBe('7');
    });

    test('clears the follow-up when another patient is chosen after the box was cleared', () => {
        renderForm('7', '2 wk');

        form().form_pid.value = '';
        setpatient(9, 'Roe', 'Rick', '1980-01-01');

        expect(form().form_followup_interval.value).toBe('');
        expect(form().form_pid.value).toBe('9');
    });

    test('keeps the follow-up typed before the first patient is chosen', () => {
        renderForm('', '1 month');

        setpatient(9, 'Roe', 'Rick', '1980-01-01');

        expect(form().form_followup_interval.value).toBe('1 month');
    });

    test('clears the follow-up when a second patient replaces the first', () => {
        renderForm('', '');

        setpatient(9, 'Roe', 'Rick', '1980-01-01');
        form().form_followup_interval.value = '3 wk';
        form().form_pid.value = '';
        setpatient(11, 'Poe', 'Ann', '1990-01-01');

        expect(form().form_followup_interval.value).toBe('');
    });

    test('the reasons stay for the same patient and go with another', () => {
        renderForm('7', '');

        setpatient(7, 'Doe', 'Jane', '1970-01-01');
        expect(form().form_reason.value).toBe('Fever; knee');

        setpatient(9, 'Roe', 'Rick', '1980-01-01');
        expect(form().form_reason.value).toBe('');
        expect(document.querySelectorAll('.appt-reason').length).toBe(0);
    });
});
