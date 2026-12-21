/**
 * @jest-environment jsdom
 */

/**
 * Tests that find_available() in the appointment editor handles an empty
 * provider list.
 *
 * The editor lists only active providers. With none active, the list is
 * empty and selectedIndex is -1, and find_available() threw a TypeError
 * reading options[-1], so Save and Find Available did nothing.
 *
 * add_edit_event.js is loaded as real source under jsdom.
 *
 * Run with: npm run test:js -- tests/js/add-edit-event-find-available.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(
    path.resolve(__dirname, '../../interface/main/calendar/add_edit_event.js'),
    'utf8'
);

const translations = {
    availableAppointments: 'Available Appointments Calendar',
    noProvider: 'no provider message'
};

let find_available;

function renderForm(providerOptions) {
    document.body.innerHTML = `
        <form>
            <select name="form_provider" id="provd">${providerOptions}</select>
            <select name="facility"><option value="3" selected>Facility Three</option></select>
            <select name="form_category"><option value="5" selected>Office Visit</option></select>
            <input type="text" name="form_date" value="2026-12-10" />
            <input type="text" name="form_duration" value="15" />
        </form>
        <input type="button" id="form_save" value="Save" />
    `;

    // Browsers expose each named control as a property of its form, and
    // add_edit_event.js reads them that way (document.forms[0].form_provider).
    // jsdom leaves that off the form itself, so supply it from form.elements.
    const form = document.forms[0];
    Array.from(form.elements).forEach((control) => {
        form[control.name] = control;
    });
}

beforeEach(() => {
    const jQuery = require('jquery');
    global.jQuery = jQuery;
    global.$ = jQuery;
    window.jQuery = jQuery;

    window.alert = jest.fn();
    window.restoreSession = jest.fn();
    global.dlgopen = jest.fn();
    window.addEditEventConfig = {userId: 0, webRoot: '', eid: 0, translations};

    // add_edit_event.js declares top-level functions rather than attaching
    // them to window, so hand find_available back out of the loader.
    find_available = new Function(`${src}\nreturn find_available;`)();
});

describe('find_available()', () => {
    test('tells the user, and does not throw, when the provider list is empty', () => {
        renderForm('');

        expect(() => find_available('')).not.toThrow();
        expect(window.alert).toHaveBeenCalledWith(translations.noProvider);
        expect(global.dlgopen).not.toHaveBeenCalled();
    });

    test('opens the availability popup for the chosen provider', () => {
        renderForm('<option value="10" selected>Provider Ten</option>');

        find_available('');

        expect(window.alert).not.toHaveBeenCalled();
        expect(global.dlgopen).toHaveBeenCalledTimes(1);
        expect(global.dlgopen.mock.calls[0][0]).toContain('providerid=10');
    });
});
