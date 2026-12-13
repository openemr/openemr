/**
 * @jest-environment jsdom
 */

/**
 * The patient tabs of the main window (public/js/patient-tabs/patient-tabs.js).
 *
 * The script is loaded into this page as the tabs page loads it, with real
 * Knockout. The rest of the tabs page (navigateTab, the patient bar's view
 * model, the server) is stood in for: a fake server answers the tab bar's
 * requests the way library/ajax/set_pt.php (mode patient_tabs) does.
 *
 * Run with: npm run test:js -- tests/js/patient-tabs.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');
const ko = require('knockout');

const SCRIPT = fs.readFileSync(path.join(__dirname, '../../public/js/patient-tabs/patient-tabs.js'), 'utf8');

// The limit dialog's templates, as in templates/interface/main/tabs/tabs_template.html.twig.
const LIMIT_TEMPLATES = `
<template id="patient-tab-limit-template">
    <div class="modal" id="patient-tab-limit"><div class="modal-body">
        <p class="patient-tab-limit-message" data-full="At the max" data-full-after="Close one." data-room="Room now."></p>
        <ul class="patient-tab-limit-list"></ul>
    </div></div>
</template>
<template id="patient-tab-limit-row-template">
    <li><span class="patient-tab-limit-patient"><span class="patient-tab-marker"></span><span class="patient-tab-limit-name"></span></span><button type="button">Close</button></li>
</template>`;

const PEOPLE = {
    10: { fname: 'Phil', lname: 'Belford', dob: '1972-02-09' },
    20: { fname: 'Wanda', lname: 'Moore', dob: '2007-02-18' },
    30: { fname: 'Susan', lname: 'Underwood', dob: '1967-02-08' },
};

// The script's functions the tests call; in the tabs page they are globals.
const EXPORTS = [
    'activePatientTab', 'closePatientTab', 'findPatientTab', 'isPatientChartTabName', 'notePatientTabOfDialog',
    'notePatientTabRefusal', 'openPatientTab', 'patientTabClicked', 'patientTabIdForWindow', 'patientTabsFull',
    'showPatientLimitIfFull',
];
let pt;

// A fake of set_pt.php's patient_tabs mode: the open tabs and which is active.
let server;

function answer() {
    return {
        active: server.active,
        max: server.max,
        tabs: server.tabs.map((tab) => ({ ...tab, encounter: 0, lastUsed: 0, sex: '', pubpid: '', ...PEOPLE[tab.pid] })),
    };
}

function respond(data) {
    const pid = Number(data.pid);
    switch (data.action) {
        case 'open': {
            const open = server.tabs.find((tab) => tab.pid === pid);
            if (open) {
                server.active = open.id;
                return [200, answer()];
            }
            if (server.tabs.length >= server.max) {
                return [409, { ...answer(), error: 'limit' }];
            }
            const id = 'tab' + (++server.nextId);
            server.tabs.push({ id, pid });
            server.active = id;
            return [200, answer()];
        }
        case 'activate':
            if (!server.tabs.some((tab) => tab.id === data.tab)) {
                return [404, { ...answer(), error: 'unknown_tab' }];
            }
            server.active = data.tab;
            return [200, answer()];
        case 'close':
            server.tabs = server.tabs.filter((tab) => tab.id !== data.tab);
            if (server.active === data.tab) {
                server.active = null;
            }
            return [200, answer()];
        default:
            return [200, answer()];
    }
}

// Chart tabs the way tabs_view_model.js makes them, enough for patient-tabs.js.
function chartTab(name, owner) {
    return {
        homeName: name,
        name: ko.observable(name),
        visible: ko.observable(true),
        parked: ko.observable(false),
        owner: ko.observable(owner),
        window: { name, parent: window, somethingChanged: false },
    };
}

function tabs() {
    return window.app_view_model.application_data.tabs.tabsList;
}

function patientTabs() {
    return window.app_view_model.application_data.patientTabs();
}

// The patient's dashboard has loaded: it replaced the patient bar's placeholder
// (left_nav.setPatient() in the tabs page).
function dashboardLoaded(pid) {
    window.app_view_model.application_data.patient({ pid: () => pid, placeholder: false });
}

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

beforeEach(() => {
    jest.useRealTimers();
    server = { tabs: [], active: null, max: 2, nextId: 0 };
    document.body.innerHTML = '<div id="attendantData"></div>';
    document.head.innerHTML = LIMIT_TEMPLATES;
    window.ko = ko;
    window.app_view_model = {
        application_data: {
            tabs: { tabsList: ko.observableArray([]) },
            patient: ko.observable(null),
            therapy_group: ko.observable(null),
        },
        attendant_template_type: ko.observable(''),
    };
    window.webroot_url = '/openemr';
    window.csrf_token_js = 'token';
    window.xl = (text) => text;
    window.WindowTitleAddPatient = false;
    window.WindowTitleBase = 'OpenEMR';
    window.attendant_type = 'pid';
    window.patient_data_view_model = function (pname, pid) {
        this.pname = () => pname;
        this.pid = () => pid;
    };
    // Opening a patient's dashboard in the "pat" tab, as navigateTab() would.
    window.navigateTab = jest.fn((url, name) => {
        const pid = Number(new URL(url, 'http://localhost').searchParams.get('set_pid'));
        if (pid > 0 && !tabs()().some((tab) => tab.name() === name)) {
            tabs().push(chartTab(name, window.app_view_model.application_data.activePatientTabId()));
        }
    });
    window.activateTabByName = jest.fn();
    window.tabHasUnsavedChanges = (win) => win.somethingChanged === true;
    window.alert = jest.fn();
    window.$ = Object.assign(jest.fn(() => ({ modal: jest.fn() })), {
        ajax: jest.fn((options) => {
            const [status, body] = respond(options.data);
            const xhr = { status, responseJSON: body };
            return {
                done(callback) {
                    if (status === 200) {
                        callback(body, 'success', xhr);
                    }
                    return this;
                },
                fail(callback) {
                    if (status !== 200) {
                        callback(xhr);
                    }
                    return this;
                },
            };
        }),
    });

    // Fresh for each test: the script's top-level declarations stay inside this function.
    pt = new Function(SCRIPT + '\nreturn {' + EXPORTS.join(', ') + '};')();
});

describe('opening and switching patients', () => {
    test('opening a patient makes a patient tab and opens the dashboard', async () => {
        await pt.openPatientTab(10);

        expect(patientTabs().map((tab) => tab.pid())).toEqual([10]);
        expect(pt.activePatientTab().pid()).toBe(10);
        expect(window.navigateTab).toHaveBeenCalledWith(expect.stringContaining('set_pid=10'), 'pat', expect.any(Function));
        expect(tabs()().map((tab) => [tab.name(), tab.owner()])).toEqual([['pat', 'tab1']]);
    });

    test('opening another patient parks the first one\'s chart tabs, and switching back unparks them', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        await pt.openPatientTab(20);
        dashboardLoaded(20);

        expect(tabs()().map((tab) => [tab.name(), tab.owner(), tab.parked(), tab.visible()])).toEqual([
            ['pat~tab1', 'tab1', true, false],
            ['pat', 'tab2', false, true],
        ]);

        await pt.patientTabClicked(pt.findPatientTab('tab1'));

        expect(pt.activePatientTab().pid()).toBe(10);
        expect(tabs()().map((tab) => [tab.name(), tab.parked()])).toEqual([
            ['pat', false],
            ['pat~tab2', true],
        ]);
        expect(window.activateTabByName).toHaveBeenLastCalledWith('pat', true);
    });

    test('a parked patient with unsaved work shows it on its patient tab', async () => {
        await pt.openPatientTab(10);
        tabs()()[0].window.somethingChanged = true;

        await pt.openPatientTab(20);

        expect(pt.findPatientTab('tab1').unsaved()).toBe(true);
        expect(pt.findPatientTab('tab2').unsaved()).toBe(false);
    });

    test('opening a patient who is already open switches to their tab', async () => {
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);

        await pt.openPatientTab(10);

        expect(patientTabs().map((tab) => tab.pid())).toEqual([10, 20]);
        expect(pt.activePatientTab().pid()).toBe(10);
    });

    test('closing the shown patient closes their chart tabs and shows no patient', async () => {
        await pt.openPatientTab(10);

        await pt.closePatientTab(pt.findPatientTab('tab1'));

        expect(patientTabs()).toEqual([]);
        expect(pt.activePatientTab()).toBeNull();
        expect(tabs()().filter((tab) => tab.owner() !== null)).toEqual([]);
        expect(window.app_view_model.application_data.patient()).toBeNull();
    });
});

describe('markers', () => {
    test('each open patient keeps its shape, and a new patient takes the first free one', async () => {
        server.max = 3;
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);
        expect(patientTabs().map((tab) => tab.marker)).toEqual(['●', '◆']);

        await pt.closePatientTab(pt.findPatientTab('tab1'));
        expect(patientTabs().map((tab) => [tab.pid(), tab.marker])).toEqual([[20, '◆']]);

        await pt.openPatientTab(30);
        expect(patientTabs().map((tab) => [tab.pid(), tab.marker])).toEqual([[20, '◆'], [30, '●']]);
    });
});

describe('the limit', () => {
    test('one patient over the max shows the limit dialog and opens nothing', async () => {
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);
        expect(pt.patientTabsFull()).toBe(true);

        await pt.openPatientTab(30);

        expect(patientTabs().map((tab) => tab.pid())).toEqual([10, 20]);
        expect(pt.activePatientTab().pid()).toBe(20);
        const dialog = document.getElementById('patient-tab-limit');
        expect(dialog.querySelector('.patient-tab-limit-message').textContent).toBe('At the max (2). Close one.');
        expect([...dialog.querySelectorAll('.patient-tab-limit-name')].map((name) => name.textContent))
            .toEqual(['Belford, Phil  1972-02-09', 'Moore, Wanda  2007-02-18']);
        expect(window.alert).not.toHaveBeenCalled();
    });

    test('closing a patient from the limit dialog makes room', async () => {
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);
        await pt.openPatientTab(30);
        const dialog = document.getElementById('patient-tab-limit');

        dialog.querySelector('.patient-tab-limit-list button').click();
        await flush();

        expect(patientTabs().map((tab) => tab.pid())).toEqual([20]);
        expect(dialog.querySelector('.patient-tab-limit-message').textContent).toBe('Room now.');
        expect(pt.patientTabsFull()).toBe(false);
    });

    test('showPatientLimitIfFull says whether it showed the dialog', async () => {
        await pt.openPatientTab(10);
        expect(pt.showPatientLimitIfFull()).toBe(false);

        await pt.openPatientTab(20);
        expect(pt.showPatientLimitIfFull()).toBe(true);
    });
});

describe('which patient tab a request comes from', () => {
    function frameIn(parent, name = 'frame') {
        return { name, parent };
    }

    test('a chart tab\'s page, and a frame inside it, name the tab\'s patient', async () => {
        await pt.openPatientTab(10);
        const tabWindow = tabs()()[0].window;

        expect(pt.patientTabIdForWindow(tabWindow)).toBe('tab1');
        expect(pt.patientTabIdForWindow(frameIn(tabWindow))).toBe('tab1');
    });

    test('a shared tab and the main window name no patient', () => {
        const shared = chartTab('cal', null);
        tabs().push(shared);

        expect(pt.patientTabIdForWindow(shared.window)).toBeNull();
        expect(pt.patientTabIdForWindow(window)).toBeNull();
    });

    test('a dialog names the patient of the page that opened it, also after a switch', async () => {
        await pt.openPatientTab(10);
        const philsPage = tabs()()[0].window;
        pt.notePatientTabOfDialog('issue-dialog', philsPage);
        const dialog = frameIn(window, 'issue-dialog');

        await pt.openPatientTab(20);

        expect(pt.patientTabIdForWindow(dialog)).toBe('tab1');
    });

    test('a dialog opened from a dialog names the same patient; one opened from the main window names none', async () => {
        await pt.openPatientTab(10);
        pt.notePatientTabOfDialog('first', tabs()()[0].window);
        pt.notePatientTabOfDialog('second', frameIn(window, 'first'));
        pt.notePatientTabOfDialog('menu-dialog', window);

        expect(pt.patientTabIdForWindow(frameIn(window, 'second'))).toBe('tab1');
        expect(pt.patientTabIdForWindow(frameIn(window, 'menu-dialog'))).toBeNull();
    });
});

describe('a save refused while its patient was hidden', () => {
    test('marks that patient tab until the user switches back to it', async () => {
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);

        pt.notePatientTabRefusal('tab1');
        expect(pt.findPatientTab('tab1').notSaved()).toBe(true);

        await pt.patientTabClicked(pt.findPatientTab('tab1'));
        expect(pt.findPatientTab('tab1').notSaved()).toBe(false);
    });

    test('never marks the shown patient, or a tab that is gone', async () => {
        await pt.openPatientTab(10);

        pt.notePatientTabRefusal('tab1');
        pt.notePatientTabRefusal('gone');
        pt.notePatientTabRefusal(null);

        expect(pt.findPatientTab('tab1').notSaved()).toBe(false);
    });
});

describe('isPatientChartTabName', () => {
    test.each([
        ['pat', true],
        ['enc', true],
        ['flb_pat_12', true],
        ['cal', false],
        ['fin', false],
    ])('%s is %s', (name, expected) => {
        expect(pt.isPatientChartTabName(name)).toBe(expected);
    });
});
