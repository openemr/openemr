/**
 * @jest-environment jsdom
 */

/**
 * The visit history list gets a tab of its own while the encounter tab shows
 * something else, and encounter selection follows only a successful encounter
 * navigation.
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
    chooseEncounterEvent,
    encounterList,
    encounterTabFromList,
    goToEncounter,
    isVisitHistoryPath,
    navigateTab,
    setEncounterAfterLoad,
    visitHistoryTab,
    visitHistoryTabName,
} = new Function(
    source + '\nreturn { closeVisitHistoryTabFor, chooseEncounterEvent, encounterList, encounterTabFromList,'
        + ' goToEncounter, isVisitHistoryPath, navigateTab, setEncounterAfterLoad, visitHistoryTab, visitHistoryTabName };'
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
    window.csrf_token_js = 'test-token';
    window.restoreSession = jest.fn();
    window.ko = { observable };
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

describe('encounter selection after navigation', () => {
    test('does not select a requested encounter when navigation is canceled or loads another encounter', () => {
        let currentUrl = 'http://localhost' + ENCOUNTER + '?set_encounter=41';
        let loadHandler;
        const frame = {
            contentWindow: {},
        };
        Object.defineProperty(frame.contentWindow, 'location', {
            get: () => ({ href: currentUrl }),
            set: (url) => {
                currentUrl = url;
            },
        });

        const selectedEncounterID = observable('41');
        window.attendant_type = 'patient';
        window.app_view_model.application_data.patient = () => ({ selectedEncounterID });
        window.openExistingTab = jest.fn();
        window.$ = (selector) => selector === "iframe[name='enc']"
            ? {
                length: 1,
                one: jest.fn(),
                on: (event, callback) => {
                    loadHandler = callback;
                },
                off: jest.fn(),
                get: () => frame,
            }
            : { off: jest.fn() };

        chooseEncounterEvent({ id: () => '42' });
        expect(selectedEncounterID()).toBe('41');
        expect(currentUrl).toContain('set_encounter=42');

        currentUrl = 'http://localhost' + ENCOUNTER + '?set_encounter=43';
        loadHandler.call(frame);
        expect(selectedEncounterID()).toBe('41');
    });

    test('selects the encounter only when its encounter page has loaded', () => {
        const selectedEncounterID = observable('41');
        window.attendant_type = 'patient';
        window.app_view_model.application_data.patient = () => ({ selectedEncounterID });

        const frame = {
            contentWindow: {
                location: {
                    href: 'http://localhost' + ENCOUNTER + '?set_encounter=43',
                },
            },
        };
        expect(setEncounterAfterLoad('42', frame)).toBe(false);
        expect(selectedEncounterID()).toBe('41');

        frame.contentWindow.location.href = 'http://localhost' + ENCOUNTER + '?set_encounter=42';
        expect(setEncounterAfterLoad('42', frame)).toBe(true);
        expect(selectedEncounterID()).toBe('42');
    });

    test('keeps the load callback for a new tab until the requested encounter loads', () => {
        const selectedEncounterID = observable('41');
        window.attendant_type = 'patient';
        window.app_view_model.application_data.patient = () => ({ selectedEncounterID });
        window.$ = () => ({ length: 0 });

        goToEncounter('42');

        expect(selectedEncounterID()).toBe('41');
        const encounterTab = tabs.find((tab) => tab.name() === 'enc');
        const frame = {
            contentWindow: {
                location: {
                    href: 'http://localhost' + ENCOUNTER + '?set_encounter=43',
                },
            },
        };
        expect(encounterTab.onFrameLoadFunction(frame)).toBe(false);
        expect(selectedEncounterID()).toBe('41');

        frame.contentWindow.location.href = 'http://localhost' + ENCOUNTER + '?set_encounter=42';
        expect(encounterTab.onFrameLoadFunction(frame)).toBe(true);
        expect(selectedEncounterID()).toBe('42');
    });

    test('keeps an existing frame callback until it accepts the load', () => {
        const frame = { contentWindow: { location: '' } };
        let persistentHandler;
        let oneShotHandler;
        const iframe = {
            length: 1,
            get: () => frame,
            one: (event, callback) => { oneShotHandler = callback; },
            on: (event, callback) => { persistentHandler = callback; },
            off: (event, callback) => {
                if (!callback || callback === persistentHandler) {
                    persistentHandler = null;
                }
            },
        };
        window.$ = () => iframe;
        window.openExistingTab = jest.fn();
        const afterLoad = jest.fn();
        const onFrameLoad = jest.fn().mockReturnValueOnce(false).mockReturnValueOnce(true);

        navigateTab('/encounter/42', 'enc', afterLoad, '', onFrameLoad);
        oneShotHandler.call(frame);
        persistentHandler.call(frame);
        expect(afterLoad).toHaveBeenCalledTimes(1);
        expect(persistentHandler).not.toBeNull();
        persistentHandler.call(frame);
        expect(onFrameLoad).toHaveBeenCalledTimes(2);
        expect(persistentHandler).toBeNull();
    });

    test('replaces pending frame callbacks on a newer navigation', () => {
        const frame = { contentWindow: { location: '' } };
        let persistentHandler;
        const iframe = {
            length: 1,
            get: () => frame,
            on: (event, callback) => { persistentHandler = callback; },
            off: () => { persistentHandler = null; },
        };
        const pendingTab = fakeTab('enc', ENCOUNTER);
        pendingTab.url = observable('/before');
        pendingTab.onFrameLoadFunction = jest.fn();
        tabs = [pendingTab];
        window.$ = () => iframe;
        window.openExistingTab = jest.fn();
        const first = jest.fn().mockReturnValue(false);
        const second = jest.fn().mockReturnValue(true);

        navigateTab('/encounter/42', 'enc', null, '', first);
        expect(pendingTab.onFrameLoadFunction).toBeNull();
        navigateTab('/encounter/43', 'enc', null, '', second);
        persistentHandler.call(frame);
        expect(first).not.toHaveBeenCalled();
        expect(second).toHaveBeenCalledTimes(1);
        expect(persistentHandler).toBeNull();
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
