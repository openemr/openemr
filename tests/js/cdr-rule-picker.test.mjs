/**
 * @jest-environment jsdom
 */

/**
 * Rule picker on the clinical decision rules plan page.
 *
 * Runs against the real jQuery and select2 packages.
 *
 * Run with: npm run test:js -- tests/js/cdr-rule-picker.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { readFileSync } from 'node:fs';
import jQuery from 'jquery';
import select2 from 'select2';
import { getRuleChanges, mountRulePicker, startLoad } from '../../public/js/cdr_rule_picker.js';

const translatedSource = readFileSync(
    new URL('../../library/js/xl/select2-translated.js', import.meta.url),
    'utf8',
);

const RULES = [
    { rule_id: 'rule_a', rule_title: 'Rule A', selected: 'true' },
    { rule_id: 'rule_b', rule_title: 'Rule B', selected: 'true' },
    { rule_id: 'rule_c', rule_title: '<b>Rule C</b>', selected: 'false' },
];

let container;

beforeAll(() => {
    window.jQuery = jQuery;
    window.$ = jQuery;
    if (jQuery.fn.select2 === undefined) {
        select2(window, jQuery);
    }
    window.xl = (text) => text;
    window.eval(`${translatedSource}; window.select2Translated = select2Translated;`);
});

beforeEach(() => {
    document.body.innerHTML =
        '<div id="cdr_rules" data-add-all="Add all" data-remove-all="Remove all" data-count-label="in plan"></div>';
    container = document.getElementById('cdr_rules');
    mountRulePicker(container, RULES);
});

function chooseRules(ids) {
    jQuery('#cdr_rules_select').val(ids).trigger('change');
}

function button(label) {
    return Array.from(container.querySelectorAll('button')).find((el) => el.textContent === label);
}

function chosenTitles() {
    return Array.from(container.querySelectorAll('.select2-selection__choice'), (el) => el.title);
}

describe('CDR rule picker', () => {
    test('shows the rules of the saved plan with no changes', () => {
        expect(chosenTitles()).toEqual(['Rule A', 'Rule B']);
        expect(container.textContent).toContain('2 in plan');
        expect(getRuleChanges(container)).toEqual({ added: [], removed: [] });
    });

    test('reports added and removed rules', () => {
        chooseRules(['rule_b', 'rule_c']);
        expect(getRuleChanges(container)).toEqual({ added: ['rule_c'], removed: ['rule_a'] });
    });

    test('reports nothing for a rule removed and added back', () => {
        chooseRules(['rule_b']);
        chooseRules(['rule_a', 'rule_b']);
        expect(getRuleChanges(container)).toEqual({ added: [], removed: [] });
    });

    test('add all and remove all update the choices, the count and the changes', () => {
        button('Add all').click();
        expect(chosenTitles()).toHaveLength(3);
        expect(container.textContent).toContain('3 in plan');
        expect(getRuleChanges(container)).toEqual({ added: ['rule_c'], removed: [] });

        button('Remove all').click();
        expect(chosenTitles()).toEqual([]);
        expect(container.textContent).toContain('0 in plan');
        expect(getRuleChanges(container)).toEqual({ added: [], removed: ['rule_a', 'rule_b'] });
    });

    test('shows rule titles as text', () => {
        button('Add all').click();
        expect(chosenTitles()).toContain('<b>Rule C</b>');
        expect(container.querySelector('b')).toBeNull();
    });

    test('mounting again replaces the previous picker', () => {
        mountRulePicker(container, RULES.slice(0, 1));
        expect(container.querySelectorAll('select')).toHaveLength(1);
        expect(chosenTitles()).toEqual(['Rule A']);
    });

    test('starting a load empties the picker and supersedes the earlier load', () => {
        const isFirstLatest = startLoad(container);
        expect(container.childElementCount).toBe(0);
        expect(isFirstLatest()).toBe(true);

        const isSecondLatest = startLoad(container);
        expect(isFirstLatest()).toBe(false);
        expect(isSecondLatest()).toBe(true);
    });

    test('loads of different containers are independent', () => {
        const isLatest = startLoad(container);
        startLoad(document.createElement('div'));
        expect(isLatest()).toBe(true);
    });
});
