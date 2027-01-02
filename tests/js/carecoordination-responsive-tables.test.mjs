/**
 * @jest-environment jsdom
 */

/**
 * The Care Coordination page keeps the first column of its list in view on a narrow window.
 *
 * Run with: npm run test:js -- tests/js/carecoordination-responsive-tables.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';

/** Stands in for the media query, which jsdom does not evaluate. */
function mediaQuery(matches) {
    const query = new EventTarget();
    query.matches = matches;
    query.resize = (narrow) => {
        query.matches = narrow;
        query.dispatchEvent(new Event('change'));
    };
    return query;
}

let initResponsiveTables;

beforeAll(async () => {
    window.matchMedia = jest.fn(() => mediaQuery(false));
    ({ initResponsiveTables } = await import('../../public/js/carecoordination/responsive-tables.js'));
});

function render(narrow) {
    document.body.innerHTML = `
        <section>
            <table class="responsive">
                <tr><th data-height="20">PID</th><th data-height="45">Name</th></tr>
                <tr><td data-height="30">1</td><td data-height="25">Ada</td></tr>
                <tr><td>details</td></tr>
            </table>
        </section>`;
    for (const cell of document.querySelectorAll('[data-height]')) {
        Object.defineProperty(cell, 'offsetHeight', { value: Number(cell.dataset.height) });
    }
    const query = mediaQuery(narrow);
    window.matchMedia.mockReturnValue(query);
    initResponsiveTables();
    return query;
}

const original = () => document.querySelector('table.responsive');
const pinned = () => document.querySelector('.table-wrapper > .pinned > table');

test('a wide window leaves the table alone', () => {
    render(false);

    expect(original().parentElement.tagName).toBe('SECTION');
    expect(pinned()).toBeNull();
});

test('a narrow window pins a copy that shows only the first column', () => {
    render(true);

    expect(original().parentElement.className).toBe('scrollable');
    expect(original().parentElement.parentElement.className).toBe('table-wrapper');
    expect(pinned().classList.contains('responsive')).toBe(false);
    const visible = [...pinned().querySelectorAll('th, td')].filter((cell) => cell.style.display !== 'none');
    expect(visible.map((cell) => cell.textContent)).toEqual(['PID', '1', 'details']);
});

test('each pinned row is as tall as the tallest cell of its row, and a hidden row takes no space', () => {
    render(true);

    expect([...pinned().querySelectorAll('tr')].map((row) => row.style.height)).toEqual(['45px', '30px', '0px']);
});

test('the pinned copy holds no second copy of a checked patient', () => {
    const query = render(false);
    document.querySelector('td:last-child').innerHTML = '<input type="checkbox" name="pid[]" value="1" checked>';
    query.resize(true);

    expect(document.querySelectorAll('input')).toHaveLength(1);
    expect(original().querySelector('input').checked).toBe(true);
});

test('resizing splits the table once and puts the same table back', () => {
    const query = render(false);
    const table = original();

    query.resize(true);
    query.resize(true);
    expect(document.querySelectorAll('.pinned')).toHaveLength(1);

    query.resize(false);
    expect(original()).toBe(table);
    expect(table.parentElement.tagName).toBe('SECTION');
    expect(document.querySelector('.table-wrapper, .scrollable, .pinned')).toBeNull();
});

test('the table waits for the page to finish loading', () => {
    const readyState = jest.spyOn(document, 'readyState', 'get').mockReturnValue('interactive');
    render(true);
    readyState.mockRestore();
    expect(pinned()).toBeNull();

    window.dispatchEvent(new Event('load'));
    expect(pinned()).not.toBeNull();
});
