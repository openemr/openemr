/**
 * @jest-environment jsdom
 */

/**
 * The SMART launch buttons pass the app name to dlgopen() as the dialog title.
 *
 * Run with: npm run test:js -- tests/js/smart-launch-dialog-title.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(path.resolve(__dirname, '../../library/js/utility.js'), 'utf8');

const NAME = 'Growth <b>Chart</b> & Co';
const ESCAPED = 'Growth &lt;b&gt;Chart&lt;/b&gt; &amp; Co';

beforeAll(() => {
    window.xl = (text) => text;
    window.eval(src);
});

beforeEach(() => {
    window.dlgopen = jest.fn();
});

test.each([
    ['smart-launch-btn', 'data-intent="patient.summary" data-client-id="abc"'],
    ['smart-launch-dsi-info', 'data-dsi-service-id="7"'],
])('.%s passes the app name as text', (className, data) => {
    document.body.innerHTML = `<button class="${className}" ${data}></button>`;
    const button = document.querySelector('button');
    button.dataset.smartName = NAME;
    window.oeSMART.initLaunch('', 'token');

    button.click();

    expect(window.dlgopen).toHaveBeenCalledTimes(1);
    expect(window.dlgopen.mock.calls[0][5]).toBe(ESCAPED);
});
