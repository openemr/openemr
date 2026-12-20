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

// patient-tabs.js, and frame_proxies.js (left_nav, where a patient's pages report to the patient bar).
const SCRIPT = fs.readFileSync(path.join(__dirname, '../../public/js/patient-tabs/patient-tabs.js'), 'utf8')
    + '\n' + fs.readFileSync(path.join(__dirname, '../../interface/main/tabs/js/frame_proxies.js'), 'utf8');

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
    'showPatientLimitIfFull', 'patientTabKeydown', 'patientTabFocusable', 'left_nav', 'patientTabsStopNewPatientForm',
    'closePatientTabOnServer', 'checkPatientPage', 'holdPatientTabNavigation', 'homeBadgeClicked', 'removeHomeBadge',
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
    // library/ajax/user_settings.php: the worklists on the user's row.
    if (data.lab !== undefined) {
        server.settings[data.lab] = data.val;
        return [200, {}];
    }
    const pid = Number(data.pid);
    if (server.fail === data.action) {
        return [500, {}];
    }
    switch (data.action) {
        case 'open': {
            const open = server.tabs.find((tab) => tab.pid === pid);
            if (open) {
                server.active = open.id;
                if (server.alone) {
                    server.tabs = [open];
                }
                return [200, answer()];
            }
            // Multiple Patient Tabs off: the new patient replaces the one open (PatientTabSet::openAlone()).
            if (server.alone) {
                server.tabs = [];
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
        case 'show_none':
            server.active = null;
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
    window.app_view_model.application_data.patient(new window.patient_data_view_model('Patient ' + pid, pid));
}

function flush() {
    return new Promise((resolve) => setTimeout(resolve, 0));
}

beforeEach(() => {
    jest.useRealTimers();
    server = { tabs: [], active: null, max: 2, nextId: 0, fail: null, slow: false, inFlight: 0, mostInFlight: 0, alone: false, settings: {} };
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
        this.encounterArray = ko.observableArray([]);
        this.selectedEncounterID = ko.observable(null);
    };
    window.encounter_data = function (id) {
        this.id = id;
    };
    window.tabCloseByName = jest.fn();
    window.visitHistoryTab = 'enc-list';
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
    // The server answers at once, or (server.slow) on a later turn, counting requests in flight.
    window.$ = Object.assign(jest.fn(() => ({ modal: jest.fn() })), {
        ajax: jest.fn((options) => {
            const callbacks = { done: [], fail: [] };
            const answer = () => {
                const [status, body] = respond(options.data);
                const xhr = { status, responseJSON: body };
                server.inFlight--;
                if (status === 200) {
                    callbacks.done.forEach((callback) => callback(body, 'success', xhr));
                } else {
                    callbacks.fail.forEach((callback) => callback(xhr));
                }
            };
            server.inFlight++;
            server.mostInFlight = Math.max(server.mostInFlight, server.inFlight);
            if (server.slow) {
                setTimeout(answer, 5);
            } else {
                queueMicrotask(answer);
            }
            return {
                done(callback) {
                    callbacks.done.push(callback);
                    return this;
                },
                fail(callback) {
                    callbacks.fail.push(callback);
                    return this;
                },
                always(callback) {
                    callbacks.done.push(callback);
                    callbacks.fail.push(callback);
                    return this;
                },
            };
        }),
    });

    // Fresh for each test: the script's top-level declarations stay inside this function.
    pt = new Function(SCRIPT + '\nreturn {' + EXPORTS.join(', ') + '};')();
    // Multiple Patient Tabs on (data-multiple-patient-tabs), and the home badges the page lists
    // (data-home-badges, tabs_template.html.twig), the worklists already on the row.
    window.app_view_model.application_data.multiplePatientTabs(true);
    window.app_view_model.application_data.availableHomeBadges(['cal', 'fin', 'flb', 'rcb', 'msg', 'tsk'].map((name) => ({
        name, url: '/openemr/' + name + '.php', label: name, icon: 'fa-' + name, home: true,
        removable: ['flb', 'rcb', 'msg', 'tsk'].includes(name), pinned: ko.observable(true),
    })));
});

function homeBadge(name) {
    return window.app_view_model.application_data.availableHomeBadges().find((badge) => badge.name === name);
}

function homeBadgeNames() {
    return window.app_view_model.application_data.homeBadges().map((badge) => badge.name);
}

// A home view's tab, shown, as navigateTab() and activateTabByName() leave it.
function showHomeTab(name) {
    tabs()().forEach((tab) => tab.visible(false));
    const open = tabs()().find((tab) => tab.name() === name);
    if (open) {
        open.visible(true);
    } else {
        tabs().push(chartTab(name, null));
    }
}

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

describe('switching back to a patient', () => {
    test('shows another of their chart tabs when the one shown last was closed', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        tabs().push(chartTab('enc', 'tab1'));
        tabs()().find((tab) => tab.name() === 'pat').visible(false);
        await pt.openPatientTab(20);
        dashboardLoaded(20);
        // Phil's dashboard, the tab shown when he was left, has since been closed.
        tabs().remove((tab) => tab.homeName === 'pat' && tab.owner() === 'tab1');
        pt.findPatientTab('tab1').lastShownTabName = 'pat';

        await pt.patientTabClicked(pt.findPatientTab('tab1'));

        expect(window.activateTabByName).toHaveBeenLastCalledWith('enc', true);
    });

    test('a dashboard that loads after the user moved to another patient leaves the view alone', async () => {
        await pt.openPatientTab(10);
        const philsLoad = window.navigateTab.mock.calls.at(-1)[2];
        dashboardLoaded(10);
        await pt.openPatientTab(20);
        window.activateTabByName.mockClear();

        philsLoad();

        expect(window.activateTabByName).not.toHaveBeenCalled();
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

    test('a dialog opened from a dialog names the same patient; one opened from the main window names the patient shown', async () => {
        await pt.openPatientTab(10);
        pt.notePatientTabOfDialog('first', tabs()()[0].window);
        pt.notePatientTabOfDialog('second', frameIn(window, 'first'));
        pt.notePatientTabOfDialog('menu-dialog', window);

        expect(pt.patientTabIdForWindow(frameIn(window, 'second'))).toBe('tab1');
        expect(pt.patientTabIdForWindow(frameIn(window, 'menu-dialog'))).toBe('tab1');
    });

    test('a dialog opened from the main window while no patient is shown names none', () => {
        pt.notePatientTabOfDialog('menu-dialog', window);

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

describe('a page built for another patient than its frame\'s', () => {
    // A chart tab whose frame is a real page, as the browser loads it.
    function chartTabWithPage(name, owner, body = '<form><input name="note"></form>') {
        const frame = document.createElement('iframe');
        document.body.appendChild(frame);
        frame.contentWindow.document.body.innerHTML = body;
        const tab = chartTab(name, owner);
        tab.window = frame.contentWindow;
        tabs().push(tab);
        return frame.contentWindow;
    }

    function cover(win) {
        return win.document.getElementById('oe-patient-page-cover');
    }

    test('is covered, and nothing under the cover can be reached, until it is reloaded', async () => {
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);
        const philsFrame = chartTabWithPage('enc', 'tab1');

        await pt.checkPatientPage(philsFrame, 'tab2');

        expect(cover(philsFrame)).not.toBeNull();
        expect(cover(philsFrame).getAttribute('role')).toBe('alertdialog');
        expect(philsFrame.document.querySelector('form').hasAttribute('inert')).toBe(true);
        expect(cover(philsFrame).querySelector('button').textContent).toBe('Reload');
    });

    test('in view, gives its Reload button the focus', async () => {
        await pt.openPatientTab(10);
        const philsFrame = chartTabWithPage('enc', 'tab1');

        await pt.checkPatientPage(philsFrame, 'tab2');

        expect(philsFrame.document.activeElement).toBe(cover(philsFrame).querySelector('button'));
    });

    test('out of view, takes the focus only when the user switches back to its patient', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        const philsFrame = chartTabWithPage('enc', 'tab1');
        await pt.openPatientTab(20);

        await pt.checkPatientPage(philsFrame, 'tab3');
        const reload = cover(philsFrame).querySelector('button');
        expect(philsFrame.document.activeElement).not.toBe(reload);

        await pt.patientTabClicked(pt.findPatientTab('tab1'));
        expect(philsFrame.document.activeElement).toBe(reload);
    });

    test('built for its own patient tab is left alone', async () => {
        await pt.openPatientTab(10);
        const philsFrame = chartTabWithPage('enc', 'tab1');

        await pt.checkPatientPage(philsFrame, 'tab1');

        expect(cover(philsFrame)).toBeNull();
    });

    test('in a shared tab, or saying that a request was refused, is left alone', async () => {
        await pt.openPatientTab(10);
        const calendar = chartTabWithPage('cal', null);
        const notSaved = chartTabWithPage('enc', 'tab1', '<p>Not saved</p>');
        notSaved.document.body.dataset.patientTabRefusal = 'not-saved';

        await pt.checkPatientPage(calendar, 'tab1');
        await pt.checkPatientPage(notSaved, 'tab2');

        expect(cover(calendar)).toBeNull();
        expect(cover(notSaved)).toBeNull();
    });

    test('that went on to another page before the check is left alone', async () => {
        await pt.openPatientTab(10);
        // A frame's window keeps its identity across pages; its document is new on each.
        const philsFrame = { parent: window, closed: false, document: document.implementation.createHTMLDocument('') };
        const tab = chartTab('enc', 'tab1');
        tab.window = philsFrame;
        tabs().push(tab);
        const firstPage = philsFrame.document;

        const check = pt.checkPatientPage(philsFrame, 'tab2');
        philsFrame.document = document.implementation.createHTMLDocument('');
        await check;

        expect(cover(philsFrame)).toBeNull();
        expect(firstPage.getElementById('oe-patient-page-cover')).toBeNull();
    });

    test('is checked only after the patient changes already asked for', async () => {
        await pt.openPatientTab(10);
        const philsFrame = chartTabWithPage('enc', 'tab1');
        server.slow = true;
        let opened = false;
        // As a link in Phil's page to a new patient does: that patient's page, then the switch.
        pt.openPatientTab(20).then(() => {
            opened = true;
        });

        await pt.checkPatientPage(philsFrame, 'tab2');

        expect(opened).toBe(true);
        expect(tabs()().find((tab) => tab.window === philsFrame).parked()).toBe(true);
    });
});

describe('a hidden patient\'s page going to another page', () => {
    // A chart tab's frame, with the location calls a held navigation is made with.
    function frameOf(owner) {
        const win = {
            parent: window,
            closed: false,
            document: {},
            location: { assign: jest.fn(), replace: jest.fn(), reload: jest.fn() },
        };
        const tab = chartTab('enc', owner);
        tab.window = win;
        tabs().push(tab);
        return win;
    }

    test('is held while its patient is hidden, then made when the user switches back', async () => {
        await pt.openPatientTab(10);
        const philsFrame = frameOf('tab1');
        await pt.openPatientTab(20);

        expect(pt.holdPatientTabNavigation(philsFrame, '/openemr/next.php', 'push')).toBe(true);
        expect(philsFrame.location.assign).not.toHaveBeenCalled();

        await pt.patientTabClicked(pt.findPatientTab('tab1'));

        expect(philsFrame.location.assign).toHaveBeenCalledWith('/openemr/next.php');
    });

    test('the latest one is made, as a reload or a replace when it was one', async () => {
        await pt.openPatientTab(10);
        const reloads = frameOf('tab1');
        const replaces = frameOf('tab1');
        await pt.openPatientTab(20);

        pt.holdPatientTabNavigation(reloads, '/openemr/first.php', 'push');
        pt.holdPatientTabNavigation(reloads, '/openemr/same.php', 'reload');
        pt.holdPatientTabNavigation(replaces, '/openemr/other.php', 'replace');
        await pt.patientTabClicked(pt.findPatientTab('tab1'));

        expect(reloads.location.reload).toHaveBeenCalledTimes(1);
        expect(reloads.location.assign).not.toHaveBeenCalled();
        expect(replaces.location.replace).toHaveBeenCalledWith('/openemr/other.php');
    });

    test('in the shown patient\'s tab or a shared tab is not held', async () => {
        await pt.openPatientTab(10);
        const philsFrame = frameOf('tab1');
        const calendar = frameOf(null);

        expect(pt.holdPatientTabNavigation(philsFrame, '/openemr/next.php', 'push')).toBe(false);
        expect(pt.holdPatientTabNavigation(calendar, '/openemr/next.php', 'push')).toBe(false);
    });

    test('is dropped when its frame went to another site meanwhile, and the switch goes on', async () => {
        await pt.openPatientTab(10);
        const elsewhere = frameOf('tab1');
        const philsFrame = frameOf('tab1');
        await pt.openPatientTab(20);
        pt.holdPatientTabNavigation(elsewhere, '/openemr/first.php', 'push');
        pt.holdPatientTabNavigation(philsFrame, '/openemr/next.php', 'push');
        // Another site's page: the browser refuses to let this window read it.
        Object.defineProperty(elsewhere, 'document', { get() {
            throw new DOMException('Blocked a frame from accessing a cross-origin frame.', 'SecurityError');
        } });

        await pt.patientTabClicked(pt.findPatientTab('tab1'));

        expect(pt.activePatientTab().id).toBe('tab1');
        expect(philsFrame.location.assign).toHaveBeenCalledWith('/openemr/next.php');
        expect(elsewhere.location.assign).not.toHaveBeenCalled();

        // Gone for good: a later switch back does not trip on it either.
        await pt.patientTabClicked(pt.findPatientTab('tab2'));
        await pt.patientTabClicked(pt.findPatientTab('tab1'));
        expect(pt.activePatientTab().id).toBe('tab1');
    });

    test('is dropped when its page changed meanwhile, and is not made for another patient', async () => {
        server.max = 3;
        await pt.openPatientTab(10);
        const philsFrame = frameOf('tab1');
        await pt.openPatientTab(20);
        pt.holdPatientTabNavigation(philsFrame, '/openemr/next.php', 'push');

        await pt.openPatientTab(30);
        expect(pt.activePatientTab().pid()).toBe(30);
        expect(philsFrame.location.assign).not.toHaveBeenCalled();

        philsFrame.document = {};
        await pt.patientTabClicked(pt.findPatientTab('tab1'));
        expect(philsFrame.location.assign).not.toHaveBeenCalled();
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

describe('requests run one at a time', () => {
    test('quick clicks wait for each other, and the last one wins', async () => {
        server.slow = true;
        server.max = 3;
        await Promise.all([pt.openPatientTab(10), pt.openPatientTab(20), pt.openPatientTab(30)]);
        await pt.patientTabClicked(pt.findPatientTab('tab1'));

        expect(server.mostInFlight).toBe(1);
        expect(server.active).toBe('tab1');
        expect(pt.activePatientTab().id).toBe('tab1');
    });
});

describe('a new patient tab opened on an encounter', () => {
    test('opens the dashboard on that encounter', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);

        await pt.openPatientTab(20, 77);

        expect(window.navigateTab).toHaveBeenLastCalledWith(expect.stringContaining('set_encounterid=77'), 'pat', expect.any(Function));
    });
});

describe('closing a patient', () => {
    test('when the server did not close it, the patient and its pages stay', async () => {
        await pt.openPatientTab(10);
        server.fail = 'close';

        const closed = await pt.closePatientTab(pt.findPatientTab('tab1'));

        expect(closed).toBe(false);
        expect(patientTabs().map((tab) => tab.pid())).toEqual([10]);
        expect(tabs()().map((tab) => tab.owner())).toEqual(['tab1']);
        expect(pt.activePatientTab().id).toBe('tab1');
    });
});

describe('a hidden patient\'s page that finishes loading after the switch', () => {
    test('reports its patient and encounters to its own tab, not the bar shown', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        await pt.openPatientTab(20);
        dashboardLoaded(20);
        const shown = window.app_view_model.application_data.patient();

        // What Phil's dashboard script does as it finishes loading.
        pt.left_nav.setPatient('Phil Belford', 10, 'P10', '', ' DOB: 1972-02-09', false);
        pt.left_nav.setPatientEncounter([5], ['2026-12-01'], ['Office Visit']);
        pt.left_nav.setEncounter('2026-12-01', 5, '');
        pt.left_nav.loadFrame('enc2', 'enc', 'patient_file/encounter/encounter_top.php?set_encounter=5');
        await flush();

        expect(window.app_view_model.application_data.patient()).toBe(shown);
        expect(shown.encounterArray()).toEqual([]);
        const phil = pt.findPatientTab('tab1').patient;
        expect(phil.pid()).toBe(10);
        expect(phil.encounterArray().map((encounter) => encounter.id)).toEqual([5]);
        expect(phil.selectedEncounterID()).toBe(5);
        // The server still shows Wanda: Phil's encounter page is not opened over her chart.
        expect(pt.activePatientTab().pid()).toBe(20);
        expect(window.navigateTab).not.toHaveBeenCalledWith(expect.stringContaining('set_encounter=5'), 'enc', expect.any(Function));
    });

    test('a link in the page shown to another open patient switches to that patient, with its encounter', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        await pt.openPatientTab(20);
        dashboardLoaded(20);
        // Wanda's page linked to Phil's dashboard: the server switched to Phil (setPid()).
        server.active = 'tab1';

        pt.left_nav.setPatient('Phil Belford', 10, 'P10', '', ' DOB: 1972-02-09', false);
        pt.left_nav.setPatientEncounter([5], ['2026-12-01'], ['Office Visit']);
        pt.left_nav.loadFrame('enc2', 'enc', 'patient_file/encounter/encounter_top.php?set_encounter=5');
        await flush();

        expect(pt.activePatientTab().pid()).toBe(10);
        const shown = window.app_view_model.application_data.patient();
        expect(shown.pid()).toBe(10);
        expect(shown.encounterArray().map((encounter) => encounter.id)).toEqual([5]);
        expect(window.navigateTab).toHaveBeenLastCalledWith(expect.stringContaining('set_encounter=5'), 'enc', expect.any(Function));
    });

    test('a hidden patient reporting while the server switched to a third patient stays on its own tab', async () => {
        server.max = 3;
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        await pt.openPatientTab(30);
        dashboardLoaded(30);
        await pt.openPatientTab(20);
        dashboardLoaded(20);
        const carl = pt.findPatientTab('tab2').patient;
        expect(carl.pid()).toBe(30);
        const wanda = window.app_view_model.application_data.patient();
        // Wanda's page linked to Carl's dashboard; Carl's page has not reported yet.
        server.active = 'tab2';

        // Phil's hidden page finishes loading meanwhile.
        pt.left_nav.setPatient('Phil Belford', 10, 'P10', '', ' DOB: 1972-02-09', false);
        pt.left_nav.loadFrame('enc2', 'enc', 'patient_file/encounter/encounter_top.php?set_encounter=5');
        await flush();

        // Carl is shown as his tab knows him, not with Wanda's bar or Phil's.
        expect(pt.activePatientTab().pid()).toBe(30);
        expect(window.app_view_model.application_data.patient()).toBe(carl);
        expect(window.app_view_model.application_data.patient()).not.toBe(wanda);
        expect(pt.findPatientTab('tab1').patient.pid()).toBe(10);
        // Phil's encounter page does not open in Carl's chart.
        expect(window.navigateTab).not.toHaveBeenCalledWith(expect.stringContaining('set_encounter=5'), 'enc', expect.any(Function));
    });

    test('the patient shown still updates its own bar', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        const shown = window.app_view_model.application_data.patient();

        pt.left_nav.setPatientEncounter([7], ['2026-12-02'], ['Office Visit']);

        expect(shown.encounterArray().map((encounter) => encounter.id)).toEqual([7]);
    });
});

describe('the keyboard', () => {
    // The badge row: the six home badges, then one badge per open patient.
    function drawBadges() {
        document.body.insertAdjacentHTML('beforeend', '<div class="patient-badges">'
            + '<div class="patient-badge" tabindex="-1"></div>'.repeat(patientTabs().length + 6) + '</div>');
        return [...document.querySelectorAll('.patient-badges .patient-badge')];
    }

    test('Tab reaches the shown patient, else the home view shown, else the first badge', async () => {
        expect(pt.patientTabFocusable(homeBadge('cal'))).toBe(true);
        showHomeTab('fin');
        expect(['cal', 'fin', 'flb'].map((name) => pt.patientTabFocusable(homeBadge(name)))).toEqual([false, true, false]);
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);
        expect([homeBadge('fin'), ...patientTabs()].map((badge) => pt.patientTabFocusable(badge))).toEqual([false, false, true]);
    });

    test('Enter or Space opens a badge', async () => {
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);

        expect(pt.patientTabKeydown(pt.findPatientTab('tab1'), { key: 'Enter' })).toBe(false);
        await flush();
        expect(pt.activePatientTab().id).toBe('tab1');

        pt.patientTabKeydown(homeBadge('flb'), { key: ' ' });
        await flush();
        await flush();
        expect(pt.activePatientTab()).toBeNull();
        expect(window.navigateTab).toHaveBeenLastCalledWith('/openemr/flb.php', 'flb', expect.any(Function));
    });

    test('the arrow keys, Home and End move between badges, wrapping around', async () => {
        server.max = 3;
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);
        await pt.openPatientTab(30);
        const elements = drawBadges();
        const [first, second, third] = patientTabs();

        pt.patientTabKeydown(first, { key: 'ArrowRight' });
        expect(document.activeElement).toBe(elements[7]);
        pt.patientTabKeydown(first, { key: 'ArrowLeft' });
        expect(document.activeElement).toBe(elements[5]);
        pt.patientTabKeydown(homeBadge('cal'), { key: 'ArrowLeft' });
        expect(document.activeElement).toBe(elements[8]);
        pt.patientTabKeydown(third, { key: 'ArrowRight' });
        expect(document.activeElement).toBe(elements[0]);
        pt.patientTabKeydown(second, { key: 'End' });
        expect(document.activeElement).toBe(elements[8]);
        pt.patientTabKeydown(second, { key: 'Home' });
        expect(document.activeElement).toBe(elements[0]);
    });

    test('other keys are left alone', async () => {
        await pt.openPatientTab(10);
        expect(pt.patientTabKeydown(pt.findPatientTab('tab1'), { key: 'a' })).toBe(true);
    });
});

describe('the home badges', () => {
    test('show no patient: the shown patient stays open with their chart tabs parked, and the page opens', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        await pt.openPatientTab(20);
        dashboardLoaded(20);

        expect(await pt.homeBadgeClicked(homeBadge('cal'))).toBe(true);

        expect(server.active).toBeNull();
        expect(pt.activePatientTab()).toBeNull();
        expect(patientTabs().map((tab) => tab.pid())).toEqual([10, 20]);
        expect(window.app_view_model.application_data.patient()).toBeNull();
        expect(tabs()().map((tab) => [tab.name(), tab.parked(), tab.visible()])).toEqual([
            ['pat~tab1', true, false],
            ['pat~tab2', true, false],
        ]);
        expect(window.navigateTab).toHaveBeenLastCalledWith('/openemr/cal.php', 'cal', expect.any(Function));
    });

    test('each opens its own page', async () => {
        for (const name of ['cal', 'fin', 'flb', 'rcb', 'msg', 'tsk']) {
            await pt.homeBadgeClicked(homeBadge(name));
            expect(window.navigateTab).toHaveBeenLastCalledWith('/openemr/' + name + '.php', name, expect.any(Function));
        }
    });

    test('picking a patient again brings back their chart as they left it', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        const phil = window.app_view_model.application_data.patient();
        await pt.homeBadgeClicked(homeBadge('fin'));

        await pt.patientTabClicked(pt.findPatientTab('tab1'));

        expect(server.active).toBe('tab1');
        expect(pt.activePatientTab().pid()).toBe(10);
        expect(window.app_view_model.application_data.patient()).toBe(phil);
        expect(tabs()().map((tab) => [tab.name(), tab.parked()])).toEqual([['pat', false]]);
        expect(window.activateTabByName).toHaveBeenLastCalledWith('pat', true);
    });

    test('an open home view is shown as it is, not reloaded', async () => {
        tabs().push(chartTab('cal', null));

        await pt.homeBadgeClicked(homeBadge('cal'));

        expect(window.navigateTab).not.toHaveBeenCalled();
        expect(window.activateTabByName).toHaveBeenLastCalledWith('cal', true);
    });

    test('when the server keeps the patient shown, nothing changes', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        server.fail = 'show_none';

        expect(await pt.homeBadgeClicked(homeBadge('cal'))).toBe(false);

        expect(pt.activePatientTab().pid()).toBe(10);
        expect(tabs()().map((tab) => [tab.name(), tab.parked()])).toEqual([['pat', false]]);
        expect(window.navigateTab).not.toHaveBeenCalledWith('/openemr/cal.php', 'cal', expect.any(Function));
    });

    test('a home view opened some other way while a patient is shown shows no patient', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);

        // A keyboard shortcut or a page opened the Calendar's tab, not its badge.
        showHomeTab('cal');
        await flush();
        await flush();

        expect(server.active).toBeNull();
        expect(pt.activePatientTab()).toBeNull();
        expect(tabs()().map((tab) => [tab.name(), tab.parked()])).toEqual([['pat~tab1', true], ['cal', false]]);
    });

    test('a home view is found as shown beside a locked tab before it', () => {
        const locked = chartTab('rpt', null);
        tabs().push(locked);
        showHomeTab('cal');
        locked.visible(true);

        expect(window.app_view_model.application_data.homeViewShown()).toBe('cal');
    });

    test('a home view opened some other way leaves the patient when another patient was shown first', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        server.slow = true;
        const opening = pt.openPatientTab(20);

        // Calendar's tab opened, then the user went back to a chart before the queue ran.
        showHomeTab('cal');
        tabs()().find((tab) => tab.name() === 'cal').visible(false);
        await opening;
        await new Promise((resolve) => setTimeout(resolve, 20));

        expect(server.active).toBe('tab2');
        expect(pt.activePatientTab().pid()).toBe(20);
    });

    test('a home view opened some other way brings back the chart when the server keeps the patient', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        server.fail = 'show_none';

        showHomeTab('cal');
        await flush();
        await flush();

        expect(pt.activePatientTab().pid()).toBe(10);
        expect(window.activateTabByName).toHaveBeenLastCalledWith('pat', true);
    });

    test('says which home view is shown, and keeps them out of the tab row', () => {
        const data = window.app_view_model.application_data;
        tabs().push(chartTab('rpt', null));
        expect(data.homeViewShown()).toBeNull();

        showHomeTab('flb');

        expect(data.homeViewShown()).toBe('flb');
        expect(data.tabs.sharedTabs().map((tab) => tab.name())).toEqual(['rpt']);
    });

    test('a hidden patient\'s page that reports while no patient is shown stays on its own tab', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        await pt.homeBadgeClicked(homeBadge('cal'));

        pt.left_nav.setPatient('Phil Belford', 10, 'P10', '', ' DOB: 1972-02-09', false);
        pt.left_nav.loadFrame('enc2', 'enc', 'patient_file/encounter/encounter_top.php?set_encounter=5');
        await flush();

        expect(window.app_view_model.application_data.patient()).toBeNull();
        expect(pt.activePatientTab()).toBeNull();
        expect(pt.findPatientTab('tab1').patient.pid()).toBe(10);
        expect(window.navigateTab).not.toHaveBeenCalledWith(expect.stringContaining('set_encounter=5'), 'enc', expect.any(Function));
    });

    test('a link to an open patient while none is shown switches to them and brings back their chart', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        await pt.homeBadgeClicked(homeBadge('cal'));
        // A page linked to Phil's dashboard: the server switched to Phil (setPid()).
        server.active = 'tab1';

        pt.left_nav.setPatient('Phil Belford', 10, 'P10', '', ' DOB: 1972-02-09', false);
        await flush();
        await flush();

        expect(pt.activePatientTab().pid()).toBe(10);
        expect(window.app_view_model.application_data.patient().pid()).toBe(10);
        expect(tabs()().map((tab) => [tab.name(), tab.parked()])).toEqual([['pat', false]]);
    });
});

describe('the worklist badges', () => {
    test('the x takes a worklist off the row, remembers that, and closes its page', async () => {
        tabs().push(chartTab('msg', null));

        expect(pt.removeHomeBadge(homeBadge('msg'))).toBe(true);
        await flush();

        expect(homeBadgeNames()).toEqual(['cal', 'fin', 'flb', 'rcb', 'tsk']);
        expect(server.settings.patient_tabs_worklists).toBe('flb,rcb,tsk');
        expect(tabs()().map((tab) => tab.name())).toEqual([]);
    });

    test('saves go one at a time, so the last removal is the one stored', async () => {
        server.slow = true;

        pt.removeHomeBadge(homeBadge('msg'));
        pt.removeHomeBadge(homeBadge('tsk'));
        await new Promise((resolve) => setTimeout(resolve, 30));

        expect(server.mostInFlight).toBe(1);
        expect(server.settings.patient_tabs_worklists).toBe('flb,rcb');
    });

    test('removing the worklist shown shows the Calendar', () => {
        showHomeTab('tsk');

        pt.removeHomeBadge(homeBadge('tsk'));

        expect(window.navigateTab).toHaveBeenLastCalledWith('/openemr/cal.php', 'cal', expect.any(Function));
    });

    test('unsaved changes on its page are asked about, and kept when the user says no', () => {
        showHomeTab('msg');
        tabs()()[0].window.somethingChanged = true;
        window.confirm = jest.fn(() => false);

        expect(pt.removeHomeBadge(homeBadge('msg'))).toBe(false);

        expect(homeBadgeNames()).toContain('msg');
        expect(tabs()().map((tab) => tab.name())).toEqual(['msg']);
    });

    test('opening a worklist that is not on the row (the Worklists menu) adds its badge', async () => {
        homeBadge('rcb').pinned(false);
        homeBadge('msg').pinned(false);
        expect(homeBadgeNames()).toEqual(['cal', 'fin', 'flb', 'tsk']);

        showHomeTab('msg');
        await flush();

        expect(homeBadgeNames()).toEqual(['cal', 'fin', 'flb', 'msg', 'tsk']);
        expect(server.settings.patient_tabs_worklists).toBe('flb,msg,tsk');
    });

    test('Calendar and Finder have no x', () => {
        expect(['cal', 'fin', 'flb', 'rcb', 'msg', 'tsk'].map((name) => homeBadge(name).removable)).toEqual([false, false, true, true, true, true]);
    });

    test('the Flow Board comes off the row like the others', async () => {
        showHomeTab('flb');

        pt.removeHomeBadge(homeBadge('flb'));
        await flush();

        expect(homeBadgeNames()).toEqual(['cal', 'fin', 'rcb', 'msg', 'tsk']);
        expect(server.settings.patient_tabs_worklists).toBe('rcb,msg,tsk');
        expect(window.navigateTab).toHaveBeenLastCalledWith('/openemr/cal.php', 'cal', expect.any(Function));
    });
});

describe('with Multiple Patient Tabs off', () => {
    beforeEach(() => {
        window.app_view_model.application_data.multiplePatientTabs(false);
        server.alone = true;
        server.max = 1;
    });

    test('opening another patient replaces the one shown and closes their pages', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);

        await pt.openPatientTab(20);

        expect(patientTabs().map((tab) => tab.pid())).toEqual([20]);
        expect(pt.activePatientTab().pid()).toBe(20);
        expect(tabs()().map((tab) => [tab.name(), tab.owner()])).toEqual([['pat', 'tab2']]);
        expect(pt.patientTabsFull()).toBe(false);
    });

    test('unsaved changes of the patient replaced are asked about first; no keeps them', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        tabs()()[0].window.somethingChanged = true;
        window.confirm = jest.fn(() => false);

        await pt.openPatientTab(20);

        expect(window.confirm).toHaveBeenCalled();
        expect(patientTabs().map((tab) => tab.pid())).toEqual([10]);
        expect(server.tabs.map((tab) => tab.pid)).toEqual([10]);
    });

    test('Calendar, Finder and the rest are ordinary tabs: shown in the tab row, and the patient stays', async () => {
        await pt.openPatientTab(10);
        dashboardLoaded(10);
        const data = window.app_view_model.application_data;

        showHomeTab('cal');
        await flush();
        await flush();

        expect(data.homeViewShown()).toBeNull();
        expect(data.tabs.sharedTabs().map((tab) => tab.name())).toEqual(['cal']);
        expect(server.active).toBe('tab1');
        expect(pt.activePatientTab().pid()).toBe(10);
    });

    test('the New Patient form is never stopped by the limit', async () => {
        await pt.openPatientTab(10);

        expect(pt.patientTabsStopNewPatientForm('/openemr/interface/new/new.php')).toBe(false);
    });
});

describe('before the window is the one in use', () => {
    test('nothing changes the patient until the window has claimed the login', async () => {
        let claim;
        window.oeWindowClaimed = new Promise((resolve) => {
            claim = resolve;
        });
        const opening = pt.openPatientTab(10);
        await flush();
        expect(window.$.ajax).not.toHaveBeenCalled();

        claim();
        await opening;
        expect(patientTabs().map((tab) => tab.pid())).toEqual([10]);
        delete window.oeWindowClaimed;
    });
});

describe('the New Patient form at the max', () => {
    test('shows the limit dialog instead of opening, so nothing typed is lost', async () => {
        await pt.openPatientTab(10);
        await pt.openPatientTab(20);

        expect(pt.patientTabsStopNewPatientForm('/openemr/interface/new/new.php')).toBe(true);
        expect(document.getElementById('patient-tab-limit')).not.toBeNull();
        expect(pt.patientTabsStopNewPatientForm('/openemr/interface/new/new_comprehensive.php')).toBe(true);
    });

    test('opens when there is room, and other pages are never stopped', async () => {
        await pt.openPatientTab(10);
        expect(pt.patientTabsStopNewPatientForm('/openemr/interface/new/new.php')).toBe(false);

        await pt.openPatientTab(20);
        expect(pt.patientTabsStopNewPatientForm('/openemr/interface/main/calendar/index.php')).toBe(false);
    });
});

describe('closing a patient on the server for clearPatient()', () => {
    test('runs in turn: a patient opened meanwhile is not undone by the late answer', async () => {
        server.slow = true;
        await pt.openPatientTab(10);
        const closing = pt.closePatientTabOnServer(pt.findPatientTab('tab1'));
        const opening = pt.openPatientTab(20);
        await Promise.all([closing, opening]);

        expect(server.mostInFlight).toBe(1);
        expect(patientTabs().map((tab) => tab.pid())).toEqual([20]);
    });
});
