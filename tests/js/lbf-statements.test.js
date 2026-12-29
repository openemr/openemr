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
        const run = (hostTab, currentPid) => {
            tabs = ['mod', 'enc', 'rev', 'ens', 'gdg', 'pop', 'pat', 'bil'].map((name) => ({ name: () => name }));
            navigated.length = 0;
            let patient = currentPid ? { pid: () => currentPid, pname() {}, pubpid() {}, str_dob() {}, selectedEncounterID() {} } : null;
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
                read('interface/main/tabs/js/frame_proxies.js') + '\nreturn left_nav;')(
                model,
                (name) => {
                    tabs = tabs.filter((tab) => tab.name() !== name);
                },
                (url, name) => navigated.push([url, name]),
                'ens',
                '/openemr'
            );
            const script = read('templates/encounter/shell_sync.html.twig')
                .split('<script>')[1].split('</script>')[0]
                .replace('{{ pid|js_escape }}', "'2'")
                .replace(/\{\{[^}]*\}\}/g, "''");
            const parent = {
                left_nav: nav,
                app_view_model: model,
                patient_data_view_model: function (name, pid) {
                    this.pid = () => pid;
                    this.selectedEncounterID = () => {};
                },
                document: {},
            };
            const $ = () => ({ on: (event, handler) => handler() });
            new Function('$', 'parent', 'window', script)($, parent, { name: hostTab });
            return tabs.map((tab) => tab.name());
        };

        expect(run('mod', '1')).toEqual(['mod', 'bil']);
        expect(navigated).toEqual([]);
        expect(run('enc', '1')).toEqual(['mod', 'enc', 'bil']);
        expect(navigated).toEqual([]);
        expect(run('mod', '2')).toEqual(['mod', 'enc', 'rev', 'ens', 'gdg', 'pop', 'pat', 'bil']);
        expect(run('enc', null)).toEqual(['mod', 'enc', 'pop', 'pat', 'bil']);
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
        Object.defineProperty(pageWindow, 'location', { value: location });
        pageWindow.top = window.top;
        new Function('window', fs.readFileSync(path.resolve(__dirname, '../../public/js/lbf-statements/generate.js'), 'utf8'))(pageWindow);
        const event = new window.MouseEvent('click', { bubbles: true, cancelable: true });
        document.querySelector('.lbf-stmt-pick-inst').dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(location.href).toBe('/openemr/app/lbf-statements/generate?form_id=LBFecho&pid=9&instance_id=12');
    });

});
