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
});
