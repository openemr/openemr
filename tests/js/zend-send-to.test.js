/**
 * @jest-environment jsdom
 */

/**
 * Send To dialog tests for interface/modules/zend_modules/public/js/application/sendTo.js.
 *
 * Covers the behavior that depends on the jQuery version: the "Check All"
 * checkbox state and the arrow position when the dialog opens near the right edge.
 *
 * Run with: npm run test:js -- tests/js/zend-send-to.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
    path.resolve(__dirname, '../../interface/modules/zend_modules/public/js/application/sendTo.js'),
    'utf8'
);

beforeAll(async () => {
    document.head.innerHTML = '<style>.ap-st-st-12 { width: 500px; }</style>';
    document.body.innerHTML = `
        <div class="send-to">SEND TO</div>
        <div class="ap-st-st-12">
            <div id="chkall_cmp_div1"><input type="checkbox" id="chkall_cmp1" checked></div>
            <input type="checkbox" class="chkbxcmp_click1" id="first" checked>
            <input type="checkbox" class="chkbxcmp_click1" id="second" checked>
        </div>`;
    window.jQuery = window.$ = require('jquery');
    window.eval(source);
    // jQuery 3 runs ready handlers asynchronously.
    await new Promise((resolve) => window.$(resolve));
});

test('"Check All" follows the component checkboxes after the user has clicked it', () => {
    const checkAll = document.getElementById('chkall_cmp1');
    const first = document.getElementById('first');

    checkAll.click();
    checkAll.click();
    expect(checkAll.checked).toBe(true);

    first.click();
    expect(checkAll.checked).toBe(false);

    first.click();
    expect(checkAll.checked).toBe(true);
});

test('the dialog arrow moves to the right when the dialog would overflow the window', () => {
    document.querySelector('.send-to').click();

    const rules = Array.from(document.styleSheets[0].cssRules);
    for (const selector of ['.ap-st-st-12:after', '.ap-st-st-12:before']) {
        const rule = rules.find((candidate) => candidate.selectorText === selector);
        expect(rule?.style.left).toBe('98%');
    }
});
