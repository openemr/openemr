/**
 * @jest-environment jsdom
 */

/**
 * A menu item that opens in a popup passes its label to dlgopen(), which
 * inserts the title as HTML, so the label has to be escaped first.
 *
 * Run with: npm run test:js -- tests/js/tabs-menu-popup-title.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const source = fs.readFileSync(
    path.resolve(__dirname, '../../interface/main/tabs/js/tabs_view_model.js'),
    'utf8'
);

// The script declares its functions at the top level; hand back the one under test.
const { popMenuDialog } = new Function(source + '\nreturn { popMenuDialog };')();

beforeEach(() => {
    window.dlgopen = jest.fn();
    window.jsText = (text) => text.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;');
});

test('escapes the menu label used as the popup title', () => {
    popMenuDialog('/labs', 'Labs & <Imaging>');

    expect(window.dlgopen.mock.calls[0][5]).toBe('Labs &amp; &lt;Imaging&gt;');
});

test('still sizes a label-printing popup to full height', () => {
    popMenuDialog('/labels', 'Address Label');

    expect(window.dlgopen.mock.calls[0][6].sizeHeight).toBe('full');
});
