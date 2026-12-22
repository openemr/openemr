/**
 * @jest-environment jsdom
 */

/**
 * The Total Schedule's form (public/js/calendar-schedule/total-schedule.js): a click on a provider
 * adds or takes away only that one, the range menu fills the dates and sends the form, and the
 * All / Selected picker opens its list and sends no providers for All.
 *
 * Run with: npm run test:js -- tests/js/total-schedule.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import { initTotalSchedule } from '../../public/js/calendar-schedule/total-schedule.js';

function page() {
    document.body.innerHTML = `
        <form>
            <select data-oe-range-menu>
                <option value="" selected>Choose a range</option>
                <option value="last3d" data-from="2026-12-18" data-to="2026-12-20">Last 3 days</option>
            </select>
            <input type="date" name="from" value="2026-12-01" data-oe-range="from">
            <input type="date" name="to" value="2026-12-02" data-oe-range="to">
            <div data-oe-provider-picker data-text-none-selected="Choose one">
                <select data-oe-provider-mode>
                    <option value="all">All</option>
                    <option value="selected" selected>Selected</option>
                </select>
                <button type="button" data-oe-provider-toggle aria-expanded="false">
                    <span data-oe-provider-count>1</span><i class="fa fa-chevron-down"></i>
                </button>
                <div data-oe-provider-list hidden>
                    <select name="provider[]" multiple data-oe-toggle-select>
                        <option value="7" selected>Pat</option>
                        <option value="8">Sam</option>
                        <option value="9" disabled>Lee</option>
                    </select>
                </div>
            </div>
        </form>
        <p id="elsewhere">elsewhere</p>`;
    initTotalSchedule(document);
}

const press = (option) => {
    const event = new MouseEvent('mousedown', { bubbles: true, cancelable: true });
    option.dispatchEvent(event);
    return event;
};

describe('total schedule form', () => {
    test('a click on a name adds it and keeps the others', () => {
        page();
        const [pat, sam] = document.querySelectorAll('option[value="7"], option[value="8"]');

        expect(press(sam).defaultPrevented).toBe(true);
        expect(pat.selected).toBe(true);
        expect(sam.selected).toBe(true);
    });

    test('a click on a chosen name takes it away', () => {
        page();
        const pat = document.querySelector('option[value="7"]');

        press(pat);
        expect(pat.selected).toBe(false);
        expect([...document.querySelector('[data-oe-toggle-select]').selectedOptions]).toEqual([]);
    });

    test('a disabled name is left alone', () => {
        page();
        const lee = document.querySelector('option[value="9"]');

        expect(press(lee).defaultPrevented).toBe(false);
        expect(lee.selected).toBe(false);
    });

    test('a range from the menu fills the dates and sends the form', () => {
        page();
        const form = document.querySelector('form');
        form.requestSubmit = jest.fn();
        const menu = document.querySelector('[data-oe-range-menu]');

        menu.value = 'last3d';
        menu.dispatchEvent(new Event('change'));

        expect(document.querySelector('[data-oe-range="from"]').value).toBe('2026-12-18');
        expect(document.querySelector('[data-oe-range="to"]').value).toBe('2026-12-20');
        expect(form.requestSubmit).toHaveBeenCalled();
    });

    test('the menu\'s first choice changes nothing', () => {
        page();
        const form = document.querySelector('form');
        form.requestSubmit = jest.fn();
        const menu = document.querySelector('[data-oe-range-menu]');
        menu.value = 'last3d';
        menu.value = '';

        menu.dispatchEvent(new Event('change'));

        expect(document.querySelector('[data-oe-range="from"]').value).toBe('2026-12-01');
        expect(form.requestSubmit).not.toHaveBeenCalled();
    });

    test('the arrow opens and closes the list', () => {
        page();
        const toggle = document.querySelector('[data-oe-provider-toggle]');
        const panel = document.querySelector('[data-oe-provider-list]');

        toggle.click();
        expect(panel.hidden).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(toggle.querySelector('.fa').classList.contains('fa-chevron-up')).toBe(true);

        toggle.click();
        expect(panel.hidden).toBe(true);
    });

    test('a click elsewhere closes the list, and so does Escape', () => {
        page();
        const panel = document.querySelector('[data-oe-provider-list]');
        document.querySelector('[data-oe-provider-toggle]').click();

        document.getElementById('elsewhere').dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        expect(panel.hidden).toBe(true);

        document.querySelector('[data-oe-provider-toggle]').click();
        panel.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(panel.hidden).toBe(true);
    });

    test('the count follows the clicks', () => {
        page();
        press(document.querySelector('option[value="8"]'));

        expect(document.querySelector('[data-oe-provider-count]').textContent).toBe('2');
    });

    test('All hides the arrow and sends no providers', () => {
        page();
        const mode = document.querySelector('[data-oe-provider-mode]');
        const form = document.querySelector('form');

        mode.value = 'all';
        mode.dispatchEvent(new Event('change'));
        expect(document.querySelector('[data-oe-provider-toggle]').hidden).toBe(true);
        expect(document.querySelector('[data-oe-provider-list]').hidden).toBe(true);

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        expect(new FormData(form).getAll('provider[]')).toEqual([]);
    });

    test('Selected opens the list, starting with none when every name was chosen', () => {
        page();
        const mode = document.querySelector('[data-oe-provider-mode]');
        document.querySelectorAll('option[value="8"], option[value="9"]').forEach((o) => {
            o.selected = true;
        });
        mode.value = 'all';
        mode.dispatchEvent(new Event('change'));

        mode.value = 'selected';
        mode.dispatchEvent(new Event('change'));

        expect(document.querySelector('[data-oe-provider-list]').hidden).toBe(false);
        expect(document.querySelector('[data-oe-provider-toggle]').hidden).toBe(false);
        expect(document.querySelector('[data-oe-toggle-select]').selectedOptions.length).toBe(0);
        expect(document.querySelector('[data-oe-provider-count]').textContent).toBe('0');
    });

    test('Selected with no one chosen is not sent, since it would be read as All', () => {
        page();
        const form = document.querySelector('form');
        const list = document.querySelector('[data-oe-toggle-select]');
        list.querySelector('option[value="7"]').selected = false;

        const event = new Event('submit', { cancelable: true });
        form.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
        expect(document.querySelector('[data-oe-provider-list]').hidden).toBe(false);
        expect(list.validationMessage).toBe('Choose one');

        list.querySelector('option[value="8"]').selected = true;
        list.dispatchEvent(new Event('change'));
        expect(list.validationMessage).toBe('');
        const again = new Event('submit', { cancelable: true });
        form.dispatchEvent(again);
        expect(again.defaultPrevented).toBe(false);
    });
});
