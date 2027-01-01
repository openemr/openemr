/**
 * @jest-environment jsdom
 */

/**
 * Smoking-status code shown beside the tobacco field in History & Lifestyle.
 *
 * Run with: npm run test:js -- tests/js/smoking-status-code.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { initSmokingStatusCode } from '../../public/js/smoking_status_code.js';

function renderPage(codes, selected = '') {
    const script = document.createElement('script');
    script.dataset.smokingStatusCodes = JSON.stringify(codes);
    document.head.replaceChildren(script);
    document.body.innerHTML = `
        <select id="form_tobacco">
            <option value=""></option>
            ${Object.keys(codes).map((id) => `<option value="${id}">${id}</option>`).join('')}
        </select>
        <div id="smoke_code"></div>
    `;
    const select = document.getElementById('form_tobacco');
    select.value = selected;
    return { select, target: document.getElementById('smoke_code') };
}

function choose(select, optionId) {
    select.value = optionId;
    select.dispatchEvent(new Event('change'));
}

describe('smoking status code', () => {
    test('shows the saved option code on load', () => {
        const { target } = renderPage({ 1: 'SNOMED-CT:449868002' }, '1');
        initSmokingStatusCode();
        expect(target.textContent).toBe(' ( SNOMED-CT:449868002 )');
    });

    test('follows a change of option', () => {
        const { select, target } = renderPage({ 1: 'SNOMED-CT:449868002', 4: 'SNOMED-CT:266919005' }, '1');
        initSmokingStatusCode();
        choose(select, '4');
        expect(target.textContent).toBe(' ( SNOMED-CT:266919005 )');
    });

    test('clears for no option or an option without a code', () => {
        const { select, target } = renderPage({ 1: 'SNOMED-CT:449868002', 9: '' }, '1');
        initSmokingStatusCode();
        choose(select, '9');
        expect(target.textContent).toBe('');
        choose(select, '1');
        choose(select, '');
        expect(target.textContent).toBe('');
    });

    test('shows markup in a code as text', () => {
        const code = '<img src=x onerror="window.smokeMarker=1">';
        const { target } = renderPage({ 1: code }, '1');
        initSmokingStatusCode();
        expect(target.textContent).toBe(` ( ${code} )`);
        expect(target.children).toHaveLength(0);
    });

    test('does nothing on a page without the tobacco field', () => {
        document.head.replaceChildren();
        document.body.innerHTML = '<div id="smoke_code"></div>';
        expect(() => initSmokingStatusCode()).not.toThrow();
        expect(document.getElementById('smoke_code').textContent).toBe('');
    });
});
