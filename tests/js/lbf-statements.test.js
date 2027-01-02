/**
 * @jest-environment jsdom
 */

/**
 * Layout statement scripts: finder, layout select, and encounter button.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

function load(name) {
    const file = path.resolve(__dirname, '../../public/js/lbf-statements/' + name);
    const run = new Function(fs.readFileSync(file, 'utf8'));
    run();
}

describe('layout statement scripts', () => {
    test('the finder and the layout select do not use inline handlers', () => {
        document.body.innerHTML = ''
            + '<form id="lbf-stmt-pick">'
            + '<input id="patient_display" data-finder-url="/finder" />'
            + '<button type="button" id="lbf-stmt-find"></button>'
            + '<select id="form_id"><option value="LBFecho">Echo</option></select>'
            + '</form>';
        const opened = [];
        window.dlgopen = function (url) {
            opened.push(url);
        };
        const form = document.getElementById('lbf-stmt-pick');
        form.submit = function () {
            form.dataset.submitted = '1';
        };
        load('generate.js');
        document.getElementById('lbf-stmt-find').click();
        document.getElementById('patient_display').click();
        document.getElementById('form_id').dispatchEvent(new Event('change'));
        expect(opened).toEqual(['/finder', '/finder']);
        expect(form.dataset.submitted).toBe('1');
    });

    test('the rules screen submits the layout form when the select changes', () => {
        document.body.innerHTML = ''
            + '<form id="rules">'
            + '<select id="form_id"><option value="LBFecho">Echo</option></select>'
            + '</form>';
        const form = document.getElementById('rules');
        form.submit = function () {
            form.dataset.submitted = '1';
        };
        load('admin.js');
        document.getElementById('form_id').dispatchEvent(new Event('change'));
        expect(form.dataset.submitted).toBe('1');
    });

    test('the encounter toolbar reads its config and opens the statement', () => {
        const navigated = [];
        top.restoreSession = function () {};
        top.navigateTab = function (url, name, done) {
            navigated.push([url, name]);
            done();
        };
        top.activateTabByName = function () {};
        document.body.innerHTML = ''
            + '<div id="holder"><div class="form_header_controls"></div></div>'
            + '<div id="lbf-statements-toolbar" hidden data-config="'
            + '{&quot;items&quot;:[{&quot;holder&quot;:&quot;holder&quot;,&quot;url&quot;:&quot;/stmt&quot;}],&quot;label&quot;:&quot;Form statements&quot;}'
            + '"></div>';
        load('toolbar.js');
        const button = document.querySelector('.lbf-stmt-btn');
        expect(button).not.toBeNull();
        expect(button.textContent).toBe('Form statements');
        button.click();
        expect(navigated).toEqual([['/stmt', 'mod']]);
    });

    test('the rules modal matches PHP rounding on a negative half bound', () => {
        global.$ = function () {
            return { modal: function () {} };
        };
        global.$.fn = { modal: function () {} };
        document.body.innerHTML = ''
            + '<div id="ruleModal" data-band-rules="'
            + '[{&quot;id&quot;:1,&quot;source_field_id&quot;:&quot;ef&quot;,&quot;min_value&quot;:0,&quot;max_value&quot;:1,&quot;min_inclusive&quot;:1,&quot;max_inclusive&quot;:1,&quot;match_token&quot;:&quot;&quot;,&quot;enabled&quot;:1}]'
            + '">'
            + '<form>'
            + '<div id="rule-overlap-msg" class="d-none"></div>'
            + '<input id="rule_id" value="" />'
            + '<input id="source_field_id" value="ef" />'
            + '<input id="source_field_id_2" value="" />'
            + '<select id="op"><option value="band" selected>band</option></select>'
            + '<input id="min_value" value="-1" />'
            + '<input id="max_value" value="-0.00005" />'
            + '<input id="min_inclusive" type="checkbox" checked />'
            + '<input id="max_inclusive" type="checkbox" checked />'
            + '<input id="enabled" type="checkbox" checked />'
            + '<input id="match_token" value="" />'
            + '</form>'
            + '</div>';
        load('admin.js');
        const form = document.querySelector('#ruleModal form');
        const allowed = new Event('submit', { cancelable: true });
        form.dispatchEvent(allowed);
        expect(allowed.defaultPrevented).toBe(false);

        document.getElementById('max_value').value = '-0.00004';
        const overlapping = new Event('submit', { cancelable: true });
        form.dispatchEvent(overlapping);
        expect(overlapping.defaultPrevented).toBe(true);

        // The loaded rules may be stale, so saving the same draft again reaches the server.
        const again = new Event('submit', { cancelable: true });
        form.dispatchEvent(again);
        expect(again.defaultPrevented).toBe(false);

        document.getElementById('max_value').value = '0.5';
        const changed = new Event('submit', { cancelable: true });
        form.dispatchEvent(changed);
        expect(changed.defaultPrevented).toBe(true);
        delete global.$;
    });

    test('switching patients from an encounter clears the previous chart tabs', () => {
        const read = (file) => fs.readFileSync(path.resolve(__dirname, '../..', file), 'utf8');
        let tabs = [];
        const navigated = [];
        let confirms = 0;
        const run = (hostTab, currentPid, options = {}) => {
            const { dirty = '', proceed = true, switchTo = null } = options;
            tabs = ['mod', 'enc', 'rev', 'ens', 'gdg', 'pop', 'pat', 'bil']
                .map((name) => ({ name: () => name, window: { somethingChanged: name === dirty } }));
            navigated.length = 0;
            confirms = 0;
            const makePatient = (pid) => ({ pid: () => pid, pname() {}, pubpid() {}, str_dob() {}, selectedEncounterID() {} });
            let patient = currentPid ? makePatient(currentPid) : null;
            const model = {
                application_data: {
                    patient: (...args) => {
                        if (args.length) {
                            patient = args[0];
                        }
                        return patient;
                    },
                    therapy_group() {},
                    tabs: { tabsList: () => tabs },
                },
            };
            const nav = new Function('app_view_model', 'tabCloseByName', 'navigateTab', 'visitHistoryTab', 'webroot_url',
                'tabHasUnsavedChanges', 'top', read('interface/main/tabs/js/frame_proxies.js') + '\nreturn left_nav;')(
                model,
                (name) => {
                    tabs = tabs.filter((tab) => tab.name() !== name);
                },
                (url, name) => navigated.push([url, name]),
                'ens',
                '/openemr',
                (win) => Boolean(win && win.somethingChanged === true),
                {}
            );
            const shell = {
                left_nav: nav,
                app_view_model: model,
                patient_data_view_model: function (name, pid) {
                    this.pid = () => pid;
                    this.selectedEncounterID = () => {};
                },
                document: {},
            };
            const listeners = {};
            const page = {
                name: hostTab,
                parent: shell,
                document: { currentScript: { dataset: { pid: '2', name: '', pubpid: '', dob: '', picture: '0', encounterId: '', encounterWhen: '' } } },
                addEventListener: (event, handler) => {
                    listeners[event] = handler;
                },
                confirm: () => {
                    confirms++;
                    return proceed;
                },
            };
            new Function('window', read('public/js/lbf-statements/shell-sync.js'))(page);
            if (switchTo) {
                // Another patient is chosen before this page finishes loading.
                model.application_data.patient(makePatient(switchTo));
            }
            listeners.load();
            return { tabs: tabs.map((tab) => tab.name()), pid: patient ? patient.pid() : null };
        };

        expect(run('mod', '1')).toEqual({ tabs: ['mod', 'bil'], pid: '2' });
        expect(navigated).toEqual([]);
        expect(run('enc', '1').tabs).toEqual(['mod', 'enc', 'bil']);
        expect(navigated).toEqual([]);
        expect(run('mod', '2').tabs).toEqual(['mod', 'enc', 'rev', 'ens', 'gdg', 'pop', 'pat', 'bil']);
        expect(run('enc', null).tabs).toEqual(['mod', 'enc', 'pop', 'pat', 'bil']);
        expect(navigated).toEqual([]);
        expect(confirms).toBe(0);

        // Once encounter_top.php has switched the server session, shell-sync brings the
        // header and tabs into line without prompting after the fact.
        expect(run('mod', '1', { dirty: 'pat', proceed: false })).toEqual({ tabs: ['mod', 'bil'], pid: '2' });
        expect(confirms).toBe(0);

        // A load that finishes after another patient was chosen changes nothing.
        expect(run('mod', '1', { switchTo: '3' })).toEqual({
            tabs: ['mod', 'enc', 'rev', 'ens', 'gdg', 'pop', 'pat', 'bil'],
            pid: '3',
        });
        expect(navigated).toEqual([]);
    });
    test('selecting a visit uses the generate route supplied by the page', () => {
        document.body.innerHTML = ''
            + '<form id="lbf-stmt-pick" data-generate-url="/openemr/app/lbf-statements/generate"'
            + '>'
            + '<input id="pid" value="9" />'
            + '<select id="form_id"><option value="LBFecho">Echo</option></select>'
            + '</form>'
            + '<a class="lbf-stmt-pick-inst" data-instance-id="12">Visit</a>';
        const location = { href: '' };
        const pageWindow = Object.create(window);
        pageWindow.addEventListener = () => {};
        Object.defineProperty(pageWindow, 'location', { value: location });
        pageWindow.top = window.top;
        new Function('window', fs.readFileSync(path.resolve(__dirname, '../../public/js/lbf-statements/generate.js'), 'utf8'))(pageWindow);
        const event = new window.MouseEvent('click', { bubbles: true, cancelable: true });
        document.querySelector('.lbf-stmt-pick-inst').dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(location.href).toBe('/openemr/app/lbf-statements/generate?form_id=LBFecho&pid=9&instance_id=12');
    });

    test('opening another patient encounter asks before navigating when previous tabs are dirty', () => {
        const runClick = (selector, { currentPid, dirty, proceed }) => {
            document.body.innerHTML = ''
                + '<form id="lbf-stmt-pick" data-generate-url="/app/lbf-statements/generate">'
                + '<input id="pid" value="2" />'
                + '<select id="form_id"><option value="LBFecho">Echo</option></select>'
                + '</form>'
                + '<button type="submit" name="after" value="form">Open encounter</button>'
                + '<a class="lbf-stmt-open-encounter" href="/app/lbf-statements/open">Open encounter</a>';
            let confirms = 0;
            const shell = {
                left_nav: {
                    previousPatientTabsHaveUnsavedChanges: () => dirty,
                },
                app_view_model: {
                    application_data: {
                        patient: () => (currentPid ? { pid: () => currentPid } : null),
                    },
                },
            };
            const pageWindow = Object.create(window);
        pageWindow.addEventListener = () => {};
            Object.defineProperty(pageWindow, 'parent', { value: shell });
            Object.defineProperty(pageWindow, 'name', { value: 'mod' });
            pageWindow.confirm = () => {
                confirms++;
                return proceed;
            };
            new Function('window', fs.readFileSync(path.resolve(__dirname, '../../public/js/lbf-statements/generate.js'), 'utf8'))(pageWindow);
            const event = new window.MouseEvent('click', { bubbles: true, cancelable: true });
            document.querySelector(selector).dispatchEvent(event);
            return { prevented: event.defaultPrevented, confirms };
        };

        expect(runClick('.lbf-stmt-open-encounter', { currentPid: '1', dirty: true, proceed: false })).toEqual({ prevented: true, confirms: 1 });
        expect(runClick('.lbf-stmt-open-encounter', { currentPid: '1', dirty: true, proceed: true })).toEqual({ prevented: false, confirms: 1 });
        expect(runClick('button[name="after"][value="form"]', { currentPid: '1', dirty: true, proceed: false })).toEqual({ prevented: true, confirms: 1 });
        expect(runClick('button[name="after"][value="form"]', { currentPid: '2', dirty: true, proceed: false })).toEqual({ prevented: false, confirms: 0 });
        expect(runClick('.lbf-stmt-open-encounter', { currentPid: '1', dirty: false, proceed: false })).toEqual({ prevented: false, confirms: 0 });
    });


    test('shell-sync selects new encounter on cross-patient load even when previous patient had an encounter', () => {
        const read = (rel) => fs.readFileSync(path.resolve(__dirname, '../..', rel), 'utf8');
        const makePatient = (pid, encId) => {
            let selected = encId;
            const encounters = [];
            return {
                pid: () => pid,
                pname: () => {},
                pubpid: () => {},
                str_dob: () => {},
                selectedEncounterID: (v) => {
                    if (v !== undefined) selected = v;
                    return selected;
                },
                encounterArray: Object.assign(() => encounters, { push: (e) => encounters.push(e) }),
            };
        };
        const runSync = ({ startEnc, midEnc, targetPid, targetEnc }) => {
            let cur = makePatient('1', startEnc);
            const setCalls = [];
            const model = {
                application_data: {
                    patient: (next) => {
                        if (next !== undefined) cur = next;
                        return cur;
                    },
                    therapy_group: () => {},
                },
            };
            const shell = {
                left_nav: {
                    setEncounter: (edate, eid, frame) => setCalls.push([edate, eid, frame]),
                },
                app_view_model: model,
                patient_data_view_model: function (name, pid) {
                    return makePatient(pid, '');
                },
                encounter_data: function (id, date) {
                    this.id = () => id;
                    this.date = () => date;
                },
                document: {},
            };
            const listeners = {};
            const page = {
                name: 'enc',
                parent: shell,
                document: {
                    currentScript: {
                        dataset: { pid: targetPid, name: 'Pat B', pubpid: targetPid, dob: '1980-01-01', picture: '0', encounterId: targetEnc, encounterWhen: '2026-12-31' },
                    },
                },
                addEventListener: (ev, fn) => {
                    listeners[ev] = fn;
                },
            };
            new Function('window', read('public/js/lbf-statements/shell-sync.js'))(page);
            if (midEnc !== undefined) {
                cur.selectedEncounterID(midEnc);
            }
            listeners.load();
            return setCalls;
        };

        // Cross-patient load (A enc 10 -> B enc 50) must select B's encounter 50.
        expect(runSync({ startEnc: '10', targetPid: '2', targetEnc: '50' })).toEqual([['2026-12-31', '50', 'enc']]);
        // Same-patient load where user changed encounter from 10 to 20 before load must NOT overwrite.
        expect(runSync({ startEnc: '10', midEnc: '20', targetPid: '1', targetEnc: '10' })).toEqual([]);
    });

    test('marks paragraph_text editor dirty on input and guards layout change with confirm', () => {
        document.body.innerHTML = ''
            + '<form id="lbf-stmt-pick" data-generate-url="/app/lbf-statements/generate">'
            + '<input id="pid" value="2" />'
            + '<select id="form_id"><option value="LBFecho">Echo</option><option value="LBFother">Other</option></select>'
            + '</form>'
            + '<form id="lbf-stmt-save">'
            + '<textarea id="paragraph_text" name="paragraph_text">Original text</textarea>'
            + '</form>';
        let confirms = 0;
        let allowDiscard = false;
        let submitted = 0;
        const pickForm = document.getElementById('lbf-stmt-pick');
        pickForm.submit = () => {
            submitted++;
        };
        const pageWindow = Object.create(window);
        pageWindow.addEventListener = () => {};
        Object.defineProperty(pageWindow, 'parent', { value: { xl: (s) => s } });
        pageWindow.confirm = () => {
            confirms++;
            return allowDiscard;
        };
        new Function('window', fs.readFileSync(path.resolve(__dirname, '../../public/js/lbf-statements/generate.js'), 'utf8'))(pageWindow);

        const editor = document.getElementById('paragraph_text');
        const layoutSelect = document.getElementById('form_id');
        editor.value = 'Edited draft';
        editor.dispatchEvent(new window.Event('input', { bubbles: true }));
        expect(pageWindow.somethingChanged).toBe(true);

        // Cancelling confirm reverts layout selection and does not submit.
        layoutSelect.value = 'LBFother';
        layoutSelect.dispatchEvent(new window.Event('change', { bubbles: true }));
        expect(confirms).toBe(1);
        expect(layoutSelect.value).toBe('LBFecho');
        expect(submitted).toBe(0);
        expect(pageWindow.somethingChanged).toBe(true);

        // Confirming discard clears dirty state and submits.
        allowDiscard = true;
        layoutSelect.value = 'LBFother';
        layoutSelect.dispatchEvent(new window.Event('change', { bubbles: true }));
        expect(confirms).toBe(2);
        expect(layoutSelect.value).toBe('LBFother');
        expect(submitted).toBe(1);
        expect(pageWindow.somethingChanged).toBe(false);
    });
});
