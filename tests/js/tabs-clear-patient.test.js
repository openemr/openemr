/**
 * @jest-environment jsdom
 */

/**
 * clearPatient() in the tabbed UI (interface/main/tabs/js/tabs_view_model.js):
 * with a patient tab shown it closes that tab in turn with the other patient
 * changes; with none it clears the session's patient on the server, but only
 * once this window is the one in use (public/js/patient-tabs/window-lock.js),
 * like every other patient change.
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
    window.$ = Object.assign(() => ({ length: 0 }), { ajax: jest.fn() });
    ({ clearPatient } = new Function(source + '\nreturn { clearPatient };')());
});

afterEach(() => {
    delete window.oeWindowClaimed;
});

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

test('clears the session patient once the window has claimed the login', async () => {
    let claim;
    window.oeWindowClaimed = new Promise((resolve) => {
        claim = resolve;
    });

    clearPatient(false);
    await flush();
    expect(window.$.ajax).not.toHaveBeenCalled();
    expect(window.app_view_model.application_data.patient()).toBeNull();

    claim();
    await flush();
    expect(window.$.ajax).toHaveBeenCalledWith(expect.objectContaining({
        url: '/openemr/library/ajax/unset_session_ajax.php',
        data: { func: 'unset_pid', csrf_token_form: 'token' },
    }));
});

test('with a patient tab shown, closes it in turn with the other patient changes', async () => {
    const queued = [];
    window.oneAtATime = jest.fn((work) => queued.push(work));
    window.patientTabsRequest = jest.fn(() => Promise.resolve({ status: 200, body: { tabs: [] } }));
    window.syncPatientTabs = jest.fn();
    window.closeChartTabsOf = jest.fn();
    window.activePatientTab = () => ({ id: 'tab1' });
    window.app_view_model.application_data.activePatientTabId = observable('tab1');
    ({ clearPatient } = new Function(source + '\nreturn { clearPatient };')());

    clearPatient(false);
    expect(window.patientTabsRequest).not.toHaveBeenCalled();
    expect(queued).toHaveLength(1);

    await queued[0]();
    expect(window.patientTabsRequest).toHaveBeenCalledWith('close', { tab: 'tab1' });
    expect(window.syncPatientTabs).toHaveBeenCalledWith({ tabs: [] });
    expect(window.$.ajax).not.toHaveBeenCalled();
    for (const name of ['oneAtATime', 'patientTabsRequest', 'syncPatientTabs', 'closeChartTabsOf']) {
        delete window[name];
    }
});

test('clears it right away when the window is already the one in use', async () => {
    window.oeWindowClaimed = Promise.resolve();

    clearPatient(false);
    await flush();

    expect(window.$.ajax).toHaveBeenCalledTimes(1);
});
