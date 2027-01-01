/**
 * @jest-environment jsdom
 */

/**
 * Double-clicking a document's icon in the Documents tree pops the file up.
 * The handler turns the tree's view link into a retrieve link, or into a DICOM
 * viewer link for .dcm and .zip files.
 *
 * Run with: npm run test:js -- tests/js/documents-popup-url.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const template = fs.readFileSync(
    path.resolve(__dirname, '../../templates/documents/general_list.html'),
    'utf8'
);

const handlerSource = template.match(/\.on\('dblclick', function \(e\) \{([\s\S]*?)\n {4}\}\);\n/)[1]
    .replaceAll('{$GLOBALS.webroot}', '/openemr')
    .replaceAll('{$CSRF_TOKEN_FORM|js_escape}', '"to+ken"')
    .replace(/\{xlj t="([^"]*)"\}/g, '"$1"');

function popUp(href, name) {
    const opened = [];
    const $ = () => ({ next: () => ({ attr: () => href, text: () => name }) });
    const handler = new Function('$', 'dlgopen', 'e', handlerSource);
    handler($, (url) => opened.push(url), { preventDefault: () => {} });
    return opened.map((url) => new URL(url, 'https://example.test'));
}

const VIEW = '/openemr/controller.php?controller=document&action=view&patient_id=17&doc_id=99';

describe('document tree pop-up', () => {
    test('opens a document through the retrieve action', () => {
        const [url] = popUp(VIEW, 'scan.pdf');

        expect(url.pathname).toBe('/openemr/controller.php');
        expect(Object.fromEntries(url.searchParams)).toEqual({
            controller: 'document',
            action: 'retrieve',
            patient_id: '17',
            doc_id: '99',
            as_file: 'false',
        });
    });

    test.each(['image.dcm', 'series.ZIP'])('opens %s in the DICOM viewer', (name) => {
        const [url] = popUp(VIEW, name);

        expect(url.pathname).toBe('/openemr/library/dicom_frame.php');
        expect(Object.fromEntries(url.searchParams)).toEqual({
            patient_id: '17',
            doc_id: '99',
            web_path: '/openemr/controller.php?controller=document',
            csrf_token_form: 'to+ken',
        });
    });

    test('ignores a document the user may not open', () => {
        window.history.replaceState(null, '', VIEW);

        expect(popUp(undefined, 'scan.pdf')).toEqual([]);
    });

    test('ignores a category folder', () => {
        expect(popUp(VIEW.replace('action=view', 'action=upload'), 'Lab Report')).toEqual([]);
    });
});
