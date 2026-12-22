/**
 * @jest-environment jsdom
 */

/**
 * clearPatient() in the tabbed UI (interface/main/tabs/js/tabs_view_model.js):
 * with a patient tab shown it closes that tab in turn with the other patient
 * changes; with none it clears the session's patient on the server, in turn
 * with the patient tab changes too (oneAtATime() in patient-tabs.js, which also
 * waits until this window is the one in use), so a patient opened just after is
 * not cleared by a late request.
 *
 * Run with: npm run test:js -- tests/js/tabs-clear-patient.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(path.resolve(__dirname, '../../interface/main/tabs/js/tabs_view_model.js'), 'utf8');

function observable(value) {
    const read = (...args) => {
        if (args.length > 0) {
            value = args[0];
        }
        return value;
    };
    read.subscribe = () => {};
    return read;
}

let clearPatient;
let queued;
let answered;

beforeEach(() => {
    window.app_view_model = {
        application_data: {
            tabs: { tabsList: Object.assign(() => [], { remove: () => {} }) },
            patient: observable({ pid: () => 10 }),
        },
    };
    window.ko = { observable };
    window.restoreSession = jest.fn();
    window.activePatientTab = () => null;
    window.webroot_url = '/openemr';
    window.csrf_token_js = 'token';
    window.WindowTitleAddPatient = false;
    window.$ = Object.assign(() => ({ length: 0 }), {
        ajax: jest.fn(() => ({ always: (callback) => answered.push(callback) })),
    });
    answered = [];
    // patient-tabs.js's queue: the work waits its turn.
    queued = [];
    window.oneAtATime = jest.fn((work) => queued.push(work));
    ({ clearPatient } = new Function(source + '\nreturn { clearPatient };')());
});

afterEach(() => {
    delete window.oneAtATime;
});

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

test('clears the session patient in its turn with the patient tab changes', async () => {
    clearPatient(false);
    expect(window.app_view_model.application_data.patient()).toBeNull();
    expect(window.$.ajax).not.toHaveBeenCalled();
    expect(queued).toHaveLength(1);

    // Its turn: the request goes, and the next change waits until it is answered.
    let done = false;
    queued[0]().then(() => {
        done = true;
    });
    expect(window.$.ajax).toHaveBeenCalledWith(expect.objectContaining({
        url: '/openemr/library/ajax/unset_session_ajax.php',
        data: { func: 'unset_pid', csrf_token_form: 'token' },
    }));
    await flush();
    expect(done).toBe(false);
    answered[0]();
    await flush();
    expect(done).toBe(true);
});

test('with a patient tab shown, has patient-tabs.js close it on the server, and sends no unset_pid', () => {
    window.closePatientTabOnServer = jest.fn();
    window.closeChartTabsOf = jest.fn();
    window.activePatientTab = () => ({ id: 'tab1' });
    window.app_view_model.application_data.activePatientTabId = observable('tab1');
    ({ clearPatient } = new Function(source + '\nreturn { clearPatient };')());

    clearPatient(false);

    expect(window.closePatientTabOnServer).toHaveBeenCalledWith({ id: 'tab1' });
    expect(window.closeChartTabsOf).toHaveBeenCalledWith('tab1');
    expect(window.app_view_model.application_data.activePatientTabId()).toBeNull();
    expect(window.$.ajax).not.toHaveBeenCalled();
    delete window.closePatientTabOnServer;
    delete window.closeChartTabsOf;
});

test('sends nothing when the session already has no patient (clearSession false)', () => {
    clearPatient(false, false);

    expect(window.app_view_model.application_data.patient()).toBeNull();
    expect(queued).toHaveLength(0);
    expect(window.$.ajax).not.toHaveBeenCalled();
});
