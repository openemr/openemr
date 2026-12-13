/**
 * @jest-environment jsdom
 */

/**
 * The visit history list gets a tab of its own while the encounter tab shows
 * something else, so asking for the list leaves an open encounter where it is,
 * and a row of that list opens its encounter in the encounter tab.
 *
 * Run with: npm run test:js -- tests/js/tabs-visit-history.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
    path.resolve(__dirname, '../../interface/main/tabs/js/tabs_view_model.js'),
    'utf8'
);

// The script declares its functions at the top level; hand back the ones under test.
const {
    closeVisitHistoryTabFor,
    encounterList,
    encounterTabFromList,
    isVisitHistoryPath,
    visitHistoryTab,
    visitHistoryTabName,
} = new Function(
    source + '\nreturn { closeVisitHistoryTabFor, encounterList, encounterTabFromList, isVisitHistoryPath,'
        + ' visitHistoryTab, visitHistoryTabName };'
)();

const LIST = '/openemr/interface/patient_file/history/encounters.php';
const ENCOUNTER = '/openemr/interface/patient_file/encounter/encounter_top.php';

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

function fakeTab(name, pathname) {
    return {
        name: () => name,
        visible: observable(true),
        locked: observable(false),
        // Patient tabs (public/js/patient-tabs/patient-tabs.js): no patient open here.
        owner: observable(null),
        parked: observable(false),
        window: { location: { pathname }, frames: [] },
    };
}

let tabs;

beforeEach(() => {
    tabs = [];
    window.app_view_model = {
        application_data: {
            tabs: {
                tabsList: Object.assign(() => tabs, {
                    push: (tab) => {
                        tabs.push(tab);
                    },
                    remove: (tab) => {
                        tabs = tabs.filter((t) => t !== tab);
                    },
                }),
            },
        },
    };
    window.xl = (s) => s;
    window.webroot_url = '/openemr';
    window.restoreSession = jest.fn();
    window.ko = { observable };
    // From patient-tabs.js, which the tabs page loads beside this script: no patient tab is shown.
    window.isPatientChartTabName = (name) => ['pat', 'enc', 'ens', 'rev', 'pop'].includes(name);
    window.app_view_model.application_data.activePatientTabId = () => null;
    // No iframe carries the name yet: navigateTab() opens a new tab.
    window.$ = () => ({ length: 0 });
});

describe('isVisitHistoryPath', () => {
    test.each([
        [LIST],
        [LIST + '?billing=1&issue=0'],
        ['patient_file/history/encounters.php'],
        ['patient_file/history/encounters.php?pid=5'],
        ['/patient_file/history/encounters.php'],
    ])('knows the list at %s', (url) => {
        expect(isVisitHistoryPath(url)).toBe(true);
    });

    test.each([
        [ENCOUNTER],
        ['/openemr/interface/patient_file/history/history.php'],
        ['/openemr/interface/other_patient_file/history/encounters.php'],
        ['/openemr/interface/patient_file/history/encounters.php.bak'],
        [undefined],
    ])('does not take %s for the list', (url) => {
        expect(isVisitHistoryPath(url)).toBe(false);
    });
});

describe('visitHistoryTabName', () => {
    test('is the encounter tab when none is open', () => {
        tabs = [fakeTab('pat', '/openemr/interface/patient_file/summary/demographics.php')];
        expect(visitHistoryTabName()).toBe('enc');
    });

    test('is the encounter tab when that shows the list already', () => {
        tabs = [fakeTab('enc', LIST)];
        expect(visitHistoryTabName()).toBe('enc');
    });

    test('is a tab of its own while the encounter tab shows an encounter', () => {
        tabs = [fakeTab('enc', ENCOUNTER)];
        expect(visitHistoryTabName()).toBe(visitHistoryTab);
        expect(visitHistoryTab).not.toBe('enc');
    });

    test('is a tab of its own when the encounter tab cannot be read', () => {
        const unreadable = fakeTab('enc', ENCOUNTER);
        Object.defineProperty(unreadable.window, 'location', {
            get: () => {
                throw new Error('cross-origin');
            },
        });
        tabs = [unreadable];
        expect(visitHistoryTabName()).toBe(visitHistoryTab);
    });
});

describe('encounterTabFromList', () => {
    test('opens the encounter in the encounter tab from the list in its own tab', () => {
        expect(encounterTabFromList(visitHistoryTab)).toBe('enc');
    });

    test('opens the encounter where the list is otherwise', () => {
        expect(encounterTabFromList('enc')).toBe('enc');
        expect(encounterTabFromList('RBot')).toBe('RBot');
    });
});

describe('encounterList', () => {
    test('opens the list beside an open encounter and shows it', () => {
        const encounter = fakeTab('enc', ENCOUNTER);
        tabs = [encounter];

        encounterList();

        expect(tabs.map((tab) => tab.name())).toEqual(['enc', visitHistoryTab]);
        expect(tabs[1].url()).toBe(LIST);
        expect(tabs[1].visible()).toBe(true);
        expect(encounter.visible()).toBe(false);
        expect(encounter.window.location.pathname).toBe(ENCOUNTER);
    });

    test('opens the list in the encounter tab when none is open', () => {
        encounterList();

        expect(tabs.map((tab) => tab.name())).toEqual(['enc']);
        expect(tabs[0].url()).toBe(LIST);
    });
});

describe('closeVisitHistoryTabFor', () => {
    test('closes the list\'s own tab once the list is in the encounter tab', () => {
        tabs = [fakeTab('enc', LIST), fakeTab(visitHistoryTab, LIST)];
        closeVisitHistoryTabFor('enc');
        expect(tabs.map((tab) => tab.name())).toEqual(['enc']);
    });

    test('leaves it when the encounter tab kept its encounter (the navigation was canceled)', () => {
        tabs = [fakeTab('enc', ENCOUNTER), fakeTab(visitHistoryTab, LIST)];
        closeVisitHistoryTabFor('enc');
        expect(tabs.map((tab) => tab.name())).toEqual(['enc', visitHistoryTab]);
    });

    test('leaves it when it has moved on to another page', () => {
        tabs = [fakeTab('enc', LIST), fakeTab(visitHistoryTab, '/openemr/controller.php')];
        closeVisitHistoryTabFor('enc');
        expect(tabs.map((tab) => tab.name())).toEqual(['enc', visitHistoryTab]);
    });

    test('leaves it when another tab loaded', () => {
        tabs = [fakeTab('enc', LIST), fakeTab(visitHistoryTab, LIST)];
        closeVisitHistoryTabFor('pat');
        expect(tabs.map((tab) => tab.name())).toEqual(['enc', visitHistoryTab]);
    });

    test('leaves it while the encounter tab has no frame to read yet', () => {
        const opening = fakeTab('enc', LIST);
        opening.window = null;
        tabs = [opening, fakeTab(visitHistoryTab, LIST)];
        closeVisitHistoryTabFor('enc');
        expect(tabs.map((tab) => tab.name())).toEqual(['enc', visitHistoryTab]);
    });
});
