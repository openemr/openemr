/**
 * @jest-environment jsdom
 */

/**
 * "Check All" on the prescription list rebuilds the ID list at the end of each
 * PDF, HTML, and Fax link. The rest of the link has to survive.
 *
 * Run with: npm run test:js -- tests/js/prescription-check-all.test.js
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
    path.resolve(__dirname, '../../templates/prescription/general_list.html.twig'),
    'utf8'
);

function functionSource(name) {
    return template.match(new RegExp(`\\nfunction ${name}\\([^)]*\\) \\{[\\s\\S]*?\\n\\}\\n`))[0];
}

const checkSource = `${functionSource('changeLinkHref_All')}${functionSource('Check')}
return Check(document.presc.check_list);`;

function checkAll(links) {
    document.body.innerHTML = Object.entries(links)
        .map(([id, href]) => `<a id="${id}" href="${href.replaceAll('&', '&amp;')}"></a>`)
        .join('');
    const row = (inactive) => ({ parents: () => ({ length: inactive ? 1 : 0 }) });
    const boxes = [{ value: '11' }, { value: '22' }, { value: '33', inactive: true }];
    const page = {
        getElementById: (id) => document.getElementById(id),
        presc: { check_list: boxes },
    };
    new Function('document', 'prescriptionButtons', '$', 'updateSendEmailIdList', checkSource)(
        page,
        Object.keys(links),
        (box) => row(box.inactive),
        () => {}
    );
    return Object.fromEntries(
        Object.keys(links).map((id) => [id, new URL(document.getElementById(id).href)])
    );
}

const ROUTE = '/openemr/controller.php?controller=prescription&action=';

describe('prescription list Check All', () => {
    test.each(['multiprint', 'multiprintcss', 'multiprintfax'])('keeps the %s route', (action) => {
        const { link } = checkAll({ link: `${ROUTE}${action}&id=` });

        expect(link.pathname).toBe('/openemr/controller.php');
        expect(Object.fromEntries(link.searchParams)).toEqual({
            controller: 'prescription',
            action,
            id: ':11::22:',
        });
    });

    test('replaces the IDs that were already selected', () => {
        const { link } = checkAll({ link: `${ROUTE}multiprint&id=:22:` });

        expect(link.searchParams.get('id')).toBe(':11::22:');
    });

    test('keeps a module template link', () => {
        const { link } = checkAll({ link: '/openemr/module/public/prescription-pdf-template/default?id=:22:' });

        expect(link.pathname).toBe('/openemr/module/public/prescription-pdf-template/default');
        expect(link.search).toBe('?id=:11::22:');
    });
});
