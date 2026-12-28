/**
 * @jest-environment jsdom
 */

/**
 * Weno pharmacy choice: a save that fails restores the previous pharmacy and tells the user.
 *
 * Run with: npm run test:js -- tests/js/weno-pharmacy-save.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const script = fs.readFileSync(
    path.resolve(__dirname, '../../interface/modules/custom_modules/oe-module-weno/public/assets/js/pharmacy-select.js'),
    'utf8'
);

const byId = (id) => document.getElementById(id);
const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });

// Run the script once: each run would add another DOMContentLoaded listener.
let start;
beforeAll(() => {
    jest.spyOn(document, 'addEventListener').mockImplementationOnce((type, listener) => { start = listener; });
    window.eval(script);
});

beforeEach(() => {
    document.body.innerHTML = `
        <input type="hidden" id="csrf_token_form" value="token">
        <span id="widget-button-set"></span>
        <div id="trigger-debug" data-pid="5" data-messages='{"failed":"Not saved","unconfirmed":"Not confirmed"}'>
            <label id="label-primary"></label>
            <input type="hidden" id="prim_ncpdp" value="111">
            <span id="primary-pharmacy">Old Pharmacy</span>
            <select id="select-primary" class="d-none">
                <option value="">None</option>
                <option value="111" selected>Old Pharmacy</option>
                <option value="222">New Pharmacy</option>
            </select>
            <label id="label-alternate"></label>
            <input type="hidden" id="alt_ncpdp" value="333">
            <span id="alternate-pharmacy">Alternate</span>
            <select id="select-alternate" class="d-none"><option value="333" selected>Alternate</option></select>
        </div>`;
    window.webroot_url = '/openemr';
    window.restoreSession = jest.fn();
    window.alert = jest.fn();
    jest.spyOn(console, 'error').mockImplementation(() => {});
    start();
});

afterEach(() => {
    jest.restoreAllMocks();
    delete window.fetch;
});

function choosePrimary(value) {
    byId('label-primary').click();
    byId('select-primary').value = value;
    byId('select-primary').dispatchEvent(new Event('change'));
}

const answer = (httpStatus, body) => Promise.resolve({ status: httpStatus, json: () => Promise.resolve(body) });

test('the previous pharmacy comes back when the server did not save the new one', async () => {
    window.fetch = jest.fn(() => answer(500, { status: 'error' }));

    choosePrimary('222');
    await settle();

    expect(byId('primary-pharmacy').textContent).toBe('Old Pharmacy');
    expect(byId('select-primary').value).toBe('111');
    expect(byId('prim_ncpdp').value).toBe('111');
    expect(window.alert).toHaveBeenCalledWith('Not saved');
    expect(byId('select-primary').disabled).toBe(false);
});

test.each([
    ['the request never completes', () => Promise.reject(new TypeError('Failed to fetch'))],
    ['the answer is a login page', () => Promise.resolve({ status: 200, json: () => Promise.reject(new SyntaxError()) })],
    ['the answer is not from the script', () => answer(200, {})],
    ['a proxy reports the error', () => answer(502, { status: 'error' })],
])('no further save is possible when %s', async (name, respond) => {
    window.fetch = jest.fn(respond);

    choosePrimary('222');
    await settle();

    expect(byId('primary-pharmacy').textContent).toBe('Not confirmed');
    expect(window.alert).toHaveBeenCalledWith('Not confirmed');
    byId('label-alternate').click();
    expect(byId('select-alternate').classList.contains('d-none')).toBe(true);
    expect(byId('select-alternate').disabled).toBe(true);
});

test('a saved pharmacy stays selected', async () => {
    window.fetch = jest.fn(() => answer(200, { status: 'success' }));

    choosePrimary('222');
    await settle();

    const [url, request] = window.fetch.mock.calls[0];
    expect(url).toBe('/openemr/interface/modules/custom_modules/oe-module-weno/scripts/update_pharmacy.php');
    expect(JSON.parse(request.body)).toEqual({ csrf_token_form: 'token', pid: '5', primary: '222', alternate: '333' });
    expect(byId('primary-pharmacy').textContent).toBe('New Pharmacy');
    expect(byId('prim_ncpdp').value).toBe('222');
    expect(window.alert).not.toHaveBeenCalled();
    expect(byId('widget-button-set').classList.contains('d-none')).toBe(false);

    choosePrimary('');
    await settle();
    expect(byId('widget-button-set').classList.contains('d-none')).toBe(true);
});

test('another pharmacy cannot be chosen until the save finishes', async () => {
    let finish;
    window.fetch = jest.fn(() => new Promise((resolve) => { finish = resolve; }));

    choosePrimary('222');
    byId('label-alternate').click();
    expect(byId('select-alternate').classList.contains('d-none')).toBe(true);

    finish(await answer(500, { status: 'error' }));
    await settle();
    byId('label-alternate').click();
    expect(byId('select-alternate').classList.contains('d-none')).toBe(false);
    byId('select-alternate').dispatchEvent(new Event('blur'));
    expect(byId('select-alternate').classList.contains('d-none')).toBe(true);
});

test('a page without the pharmacy choice is left alone', () => {
    document.body.innerHTML = '';
    expect(start).not.toThrow();
});
