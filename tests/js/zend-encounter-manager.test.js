/**
 * @jest-environment jsdom
 */

/**
 * Patient selection tests for interface/modules/zend_modules/public/js/carecoordination/encounterManager.js.
 *
 * Run with: npm run test:js -- tests/js/zend-encounter-manager.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
    path.resolve(__dirname, '../../interface/modules/zend_modules/public/js/carecoordination/encounterManager.js'),
    'utf8'
);

beforeAll(async () => {
    document.body.innerHTML = `
        <input type="checkbox" id="form_select_all">
        <input type="checkbox" class="check_pid check_pid_1" value="1">
        <input type="checkbox" class="check_encounter check_1" id="encounter_1a">
        <input type="checkbox" class="check_encounter check_1" id="encounter_1b">
        <input type="checkbox" class="check_pid check_pid_2" value="2">`;
    window.jQuery = window.$ = require('jquery');
    window.$.fn.datepicker = () => window.$();
    window.eval(source);
    // jQuery 3 runs ready handlers asynchronously.
    await new Promise((resolve) => window.$(resolve));
});

const all = () => document.getElementById('form_select_all');
const patient = (pid) => document.querySelector(`.check_pid_${pid}`);
const encounter = (id) => document.getElementById(`encounter_${id}`);

// Each box is clicked by hand first: after that, only the property changes what the user sees.
beforeEach(() => {
    for (const box of document.querySelectorAll('input')) {
        box.click();
    }
    for (const box of document.querySelectorAll('input')) {
        box.checked = false;
    }
});

test('"select all" checks and clears every patient and encounter', () => {
    all().click();
    expect([...document.querySelectorAll('input')].every((box) => box.checked)).toBe(true);

    all().click();
    expect([...document.querySelectorAll('input')].some((box) => box.checked)).toBe(false);
});

test('"select all" follows the patients', () => {
    patient(1).click();
    expect(all().checked).toBe(false);
    patient(2).click();
    expect(all().checked).toBe(true);
    patient(1).click();
    expect(all().checked).toBe(false);
});

test('a patient and the encounters of that patient follow each other', () => {
    patient(1).click();
    expect([encounter('1a').checked, encounter('1b').checked]).toEqual([true, true]);

    encounter('1a').click();
    expect(patient(1).checked).toBe(false);
    encounter('1a').click();
    expect(patient(1).checked).toBe(true);

    patient(1).click();
    expect([encounter('1a').checked, encounter('1b').checked]).toEqual([false, false]);
});
