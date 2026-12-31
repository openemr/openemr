/**
 * @jest-environment jsdom
 */

/**
 * The prior-visit canvas image URL routes through controller.php, which maps
 * query-string parameters to DocumentController::retrieve_action($patient_id,
 * $document_id, $as_file) by name.
 *
 * Run with: npm run test:js -- tests/js/eye-mag-prior-canvas-url.test.js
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
    path.resolve(__dirname, '../../interface/forms/eye_mag/js/eye_base.php'),
    'utf8'
);

const fnSource = source.match(/function show_PRIOR_CANVAS_section\s*\([^)]*\)\s*\{[\s\S]*?\n\}/)[0]
    .replace(/<\?php[\s\S]*?\?>/g, '');

const showPRIORCANVASSection = new Function('$', 'base', fnSource + '\nreturn show_PRIOR_CANVAS_section;');

function stubJquery(captured) {
    return (selector) => ({
        val: () => '17',
        addClass: () => {},
        removeClass: () => {},
        html: (content) => {
            captured[selector] = content;
        },
    });
}

describe('show_PRIOR_CANVAS_section', () => {
    test('passes patient_id, document_id and as_file as retrieve_action parameters', () => {
        const captured = {};
        showPRIORCANVASSection(stubJquery(captured), '/openemr')('ANTSEG', '99');

        const imgSrc = captured['#ANTSEG_olddrawing'].match(/<img src='([^']+)'/)[1];
        const url = new URL(imgSrc, 'https://example.test');

        expect(url.pathname).toBe('/openemr/controller.php');
        expect(Array.from(url.searchParams.keys())).toEqual([
            'controller',
            'action',
            'patient_id',
            'document_id',
            'as_file',
        ]);
        expect(url.searchParams.get('controller')).toBe('document');
        expect(url.searchParams.get('action')).toBe('retrieve');
        expect(url.searchParams.get('patient_id')).toBe('17');
        expect(url.searchParams.get('document_id')).toBe('99');
        expect(url.searchParams.get('as_file')).toBe('false');
    });
});
