/**
 * @jest-environment jsdom
 */

/**
 * Functional and Cognitive Status form: a selected code's description is shown as text.
 *
 * Run with: npm run test:js -- tests/js/functional-cognitive-code-text.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const page = fs.readFileSync(
    path.resolve(__dirname, '../../interface/forms/functional_cognitive_status/new.php'),
    'utf8'
);

// The callback is inline in the page and holds no PHP, so it runs as it is written there.
const start = page.indexOf('function set_related(');
const end = page.indexOf('function checkVal(', start);

test('a code description with markup is shown as text', () => {
    expect(start).toBeGreaterThan(-1);
    expect(end).toBeGreaterThan(start);
    document.body.innerHTML = `
        <input id="clickId" value="_1">
        <input id="code_1">
        <input id="codetext_1">
        <span id="displaytext_1"></span>`;
    window.eval(page.slice(start, end));

    const description = '<img src="x" onerror="alert(1)">';
    window.set_related('SNOMED-CT', '12345', '', description);

    const shown = document.getElementById('displaytext_1');
    expect(shown.textContent).toBe(description);
    expect(shown.children).toHaveLength(0);
    expect(document.getElementById('codetext_1').value).toBe(description);
});
