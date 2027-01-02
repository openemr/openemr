/**
 * @jest-environment jsdom
 */

/**
 * Loading a frame in the background must leave the active tab in front.
 *
 * Run with: npm run test:js -- tests/js/tabs-background-load.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenEMR Foundation
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const tabsSource = fs.readFileSync(
    path.resolve(__dirname, '../../interface/main/tabs/js/tabs_view_model.js'),
    'utf8'
);
const frameProxiesSource = fs.readFileSync(
    path.resolve(__dirname, '../../interface/main/tabs/js/frame_proxies.js'),
    'utf8'
);

const { left_nav } = new Function(
    tabsSource + '\n' + frameProxiesSource + '\nreturn { left_nav };'
)();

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

function fakeTab(name, url, visible) {
    return {
        name: () => name,
        url: observable(url),
        visible: observable(visible),
        locked: observable(false),
    };
}

let tabs;
let loadHandlers;
let iframe;

beforeEach(() => {
    tabs = [];
    loadHandlers = [];
    iframe = { contentWindow: { location: 'about:blank' } };
    window.app_view_model = {
        application_data: {
            tabs: {
                tabsList: Object.assign(() => tabs, {
                    push: (tab) => {
                        tabs.push(tab);
                    },
                    remove: (tab) => {
                        tabs = tabs.filter((current) => current !== tab);
                    },
                }),
            },
        },
    };
    window.xl = (text) => text;
    window.webroot_url = '/openemr';
    window.restoreSession = jest.fn();
    window.ko = { observable };
    window.$ = (selector) => {
        if (selector === "iframe[name='RBot']" || selector === "iframe[name='enc']") {
            return {
                length: 1,
                one: (event, handler) => {
                    loadHandlers.push({ event, handler });
                },
                get: () => iframe,
                off: () => {},
            };
        }
        if (selector === 'body') {
            return { off: () => {} };
        }
        return { length: 0, one: () => {}, get: () => null, off: () => {} };
    };
});

describe('left_nav.loadFrame', () => {
    test('loads a frame in the background without changing the active tab', () => {
        const groupTab = fakeTab('gdg', '/openemr/interface/therapy_groups/index.php?method=groupDetails', true);
        const pastTab = fakeTab('RBot', '/openemr/interface/about_page.php', false);
        tabs = [groupTab, pastTab];

        left_nav.loadFrame('enc2', 'RBot', 'patient_file/history/encounters.php', false);

        expect(pastTab.url()).toBe('/openemr/interface/patient_file/history/encounters.php');
        expect(iframe.contentWindow.location).toBe('/openemr/interface/patient_file/history/encounters.php');
        expect(loadHandlers).toHaveLength(1);
        expect(loadHandlers[0].event).toBe('load');

        loadHandlers[0].handler();

        expect(groupTab.visible()).toBe(true);
        expect(pastTab.visible()).toBe(false);
    });

    test('shows and activates a frame after it loads by default', () => {
        const groupTab = fakeTab('gdg', '/openemr/interface/therapy_groups/index.php?method=groupDetails', true);
        const encounterTab = fakeTab('enc', '/openemr/interface/about_page.php', false);
        tabs = [groupTab, encounterTab];

        left_nav.loadFrame('enc2', 'enc', 'patient_file/history/encounters.php');

        expect(encounterTab.url()).toBe('/openemr/interface/patient_file/history/encounters.php');
        expect(iframe.contentWindow.location).toBe('/openemr/interface/patient_file/history/encounters.php');
        expect(loadHandlers).toHaveLength(1);

        loadHandlers[0].handler();

        expect(groupTab.visible()).toBe(false);
        expect(encounterTab.visible()).toBe(true);
    });
});
