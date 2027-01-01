/**
 * @jest-environment jsdom
 */

/**
 * The Care Coordination setup page shows its lists two at a time and sends the mapping the user built.
 *
 * Run with: npm run test:js -- tests/js/carecoordination-setup.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { initSetup, readMapping } from '../../public/js/carecoordination/setup.js';

function section(name, listCount) {
    const lists = Array.from({ length: listCount }, () => `<ul class="virtualpage_${name} sortable_div"></ul>`).join('');
    return `
        <div id="${name}">
            <div class="paginationstyle" data-paged-lists="virtualpage_${name}">
                <a href="#" rel="previous"></a><a href="#" rel="next"></a>
            </div>
            ${lists}
        </div>`;
}

function render(listCounts) {
    document.body.innerHTML = Object.entries(listCounts).map(([name, count]) => section(name, count)).join('');
    initSetup(document);
}

const pager = (name) => document.querySelector(`#${name} [data-paged-lists]`);
const link = (name, rel) => pager(name).querySelector(`[rel="${rel}"]`);
const isDisabled = (name, rel) => link(name, rel).classList.contains('disabled');

/** Clicks a link. Returns whether the browser would still follow it. */
const click = (name, rel) => link(name, rel).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));

/** Returns the positions of the visible lists. */
const shown = (name) => [...document.querySelectorAll(`#${name} ul`)]
    .flatMap((list, index) => (list.style.display === 'none' ? [] : [index]));

describe('Care Coordination setup pager', () => {
    test.each([0, 1, 2])('hides the pager when all %i lists fit on one page', (count) => {
        render({ forms: count });

        expect(pager('forms').style.display).toBe('none');
        expect(shown('forms')).toHaveLength(count);
    });

    test('starts on the first page', () => {
        render({ forms: 5 });

        expect(pager('forms').style.display).toBe('');
        expect(shown('forms')).toEqual([0, 1]);
        expect(isDisabled('forms', 'previous')).toBe(true);
        expect(isDisabled('forms', 'next')).toBe(false);
    });

    test('moves through the pages and back', () => {
        render({ forms: 5 });

        click('forms', 'next');
        expect(shown('forms')).toEqual([2, 3]);
        expect(isDisabled('forms', 'previous')).toBe(false);
        expect(isDisabled('forms', 'next')).toBe(false);

        click('forms', 'next');
        expect(shown('forms')).toEqual([4]);
        expect(isDisabled('forms', 'next')).toBe(true);

        click('forms', 'previous');
        expect(shown('forms')).toEqual([2, 3]);
        expect(isDisabled('forms', 'next')).toBe(false);
    });

    test('stops at the first and last pages', () => {
        render({ forms: 3 });

        click('forms', 'previous');
        expect(shown('forms')).toEqual([0, 1]);

        click('forms', 'next');
        click('forms', 'next');
        expect(shown('forms')).toEqual([2]);

        click('forms', 'previous');
        expect(shown('forms')).toEqual([0, 1]);
    });

    test('does not follow the links', () => {
        render({ forms: 3 });

        expect(click('forms', 'next')).toBe(false);
        expect(click('forms', 'previous')).toBe(false);
    });

    test('pages each section on its own', () => {
        render({ forms: 3, folders: 4 });

        click('folders', 'next');

        expect(shown('forms')).toEqual([0, 1]);
        expect(shown('folders')).toEqual([2, 3]);
    });
});

const COMPONENT = '<li class="ui-state-default ui-state-disabled ui-sortable-handle" id="IDprogress_note"></li>';
const SECTION = '<li class="ui-state-disabled sub_progress_note FIELDplan child-drop-area ui-sortable-handle"></li>';

function mappingOf(items) {
    document.body.innerHTML = `<ul id="sortabledrop">${items}</ul>`;
    return readMapping(document.getElementById('sortabledrop'));
}

describe('Care Coordination setup mapping', () => {
    test.each([
        ['a form', '1|care_plan'],
        ['a layout based form', '2|LBF1'],
        ['a layout based form field', '2|LBF1|weight'],
        ['a table', '3|form_vitals'],
        ['a table field', '3|form_vitals|bps'],
        ['several table fields', '3|form_vitals|bps,bpd'],
        ['several table fields with spaces', '3|form_vitals|bps, bpd , pulse'],
        ['a document folder', '4|12'],
    ])('reads %s next to the classes jQuery UI adds', (_, source) => {
        const item = `<li class="ui-state-default sortable_li ${source} ui-sortable-handle sub_progress_note"></li>`;

        expect(mappingOf(COMPONENT + SECTION + item)).toBe(`|***|progress_note|**|plan|*|${source}`);
    });

    test('reads a component without sections', () => {
        const noSection = '<li class="sub_goals FIELD child-drop-area"></li>';

        expect(mappingOf(`<li id="IDgoals"></li>${noSection}`)).toBe('|***|goals|**|');
    });

    test('maps a dropped table, not each of its fields', () => {
        const table = `
            <li class="sortable_li 3|form_vitals sub_progress_note" id="form_vitals">
                <ul><li class="3|form_vitals|bps ui-sortable-handle"></li></ul>
            </li>`;

        expect(mappingOf(COMPONENT + SECTION + table)).toBe('|***|progress_note|**|plan|*|3|form_vitals');
    });

    test('does not take a form for a component because of its name', () => {
        const form = '<li class="sortable_li 1|id_check sub_progress_note" id="ID_Check"></li>';

        expect(mappingOf(COMPONENT + SECTION + form)).toBe('|***|progress_note|**|plan|*|1|id_check');
    });

    test('skips an item that is not below a section, and the spacers', () => {
        const spacer = '<li class="ui-state-default ui-state-disabled sortable_li"></li>';

        expect(mappingOf(`${spacer}${COMPONENT}<li class="sortable_li 1|care_plan"></li>${SECTION}`))
            .toBe('|***|progress_note|**|plan');
    });

    test('sends the mapping as it is when the user saves', () => {
        document.body.innerHTML = `
            <ul id="sortabledrop">${COMPONENT}${SECTION}<li class="1|care_plan sub_progress_note"></li></ul>
            <form>
                <input type="submit" name="save" value="Save" disabled>
                <input type="hidden" id="tosave" name="tosave" value="">
            </form>`;
        initSetup(document);
        expect(document.querySelector('[name="save"]').disabled).toBe(false);

        document.querySelector('#sortabledrop li:last-child').remove();
        document.querySelector('form').dispatchEvent(new Event('submit', { cancelable: true }));

        expect(document.getElementById('tosave').value).toBe('|***|progress_note|**|plan');
    });
});
