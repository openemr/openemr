/**
 * @jest-environment jsdom
 */

/**
 * The appointment's Reason field (library/js/appointmentReasons.js): reasons as tags in the order
 * staff put them in, typed or picked from a menu with a search box once it is long.
 *
 * Run with: npm run test:js -- tests/js/appointment-reasons.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2027 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const setUpAppointmentReasons = new Function(
    fs.readFileSync(path.resolve(__dirname, '../../library/js/appointmentReasons.js'), 'utf8') +
    '\nreturn setUpAppointmentReasons;'
)();

const CHOICES = [
    { title: 'Follow-up', code: '390906007', group: 'Visits' },
    { title: 'Lab test', code: '15220000', group: 'Tests' },
    { title: 'Fever', code: '386661006', group: 'General' },
    { title: 'Form review', code: '', group: 'General' }
];
const many = (count) => CHOICES.concat(Array.from({ length: count - CHOICES.length }, (_, i) => ({ title: 'Extra ' + i, code: String(9000 + i), group: 'Extras' })));

let root;
let values;

function setUp(options) {
    document.body.innerHTML = '<form><div id="root"></div><button id="elsewhere" type="button">x</button></form>';
    root = document.getElementById('root');
    values = [];
    return setUpAppointmentReasons(root, { maxLength: 255, choices: CHOICES, onChange: (value) => values.push(value), ...options });
}
const tags = () => Array.from(root.querySelectorAll('.appt-reason-title')).map((tag) => tag.textContent);
const input = () => root.querySelector('.appt-reasons-input');
const menu = () => root.querySelector('.appt-reasons-menu');
const choice = (title) => Array.from(root.querySelectorAll('.appt-reasons-choice')).find((button) => button.querySelector('.appt-reasons-choice-title').textContent === title);
const shown = () => Array.from(root.querySelectorAll('.appt-reasons-choice:not([hidden]) .appt-reasons-choice-title')).map((title) => title.textContent);
function key(target, name, extra) {
    const event = new KeyboardEvent('keydown', { key: name, bubbles: true, cancelable: true, ...extra });
    target.dispatchEvent(event);
    return event;
}
function type(box, text) {
    box.value = text;
    box.dispatchEvent(new Event('input', { bubbles: true }));
}

afterEach(() => {
    jest.useRealTimers();
    delete window.Sortable;
});

describe('tags', () => {
    test('saved reasons show in their order, as text', () => {
        const field = setUp({ value: 'Lab test; <b>knee</b>; Fever' });
        expect(tags()).toEqual(['Lab test', '<b>knee</b>', 'Fever']);
        expect(field.value()).toBe('Lab test; <b>knee</b>; Fever');
        expect(values).toEqual([]);
    });

    test('Enter makes typed text a tag at the end without submitting the form', () => {
        const field = setUp({ value: 'Lab test' });
        type(input(), '  knee   gave way ');
        expect(key(input(), 'Enter').defaultPrevented).toBe(true);
        expect(tags()).toEqual(['Lab test', 'knee gave way']);
        expect(input().value).toBe('');
        expect(field.value()).toBe('Lab test; knee gave way');
        expect(values.pop()).toBe('Lab test; knee gave way');
        expect(key(input(), 'Enter').defaultPrevented).toBe(true);
    });

    test('a semicolon ends a reason, and a pasted list gives one tag each', () => {
        setUp();
        type(input(), 'knee;');
        type(input(), 'back; neck');
        expect(tags()).toEqual(['knee', 'back', 'neck']);
    });

    test('typed text is in the value at once and becomes a tag after leaving the box', () => {
        jest.useFakeTimers();
        const field = setUp({ value: 'Fever' });
        input().focus();
        type(input(), 'knee');
        expect(values.pop()).toBe('Fever; knee');
        document.getElementById('elsewhere').focus();
        expect(tags()).toEqual(['Fever']);
        jest.runAllTimers();
        expect(tags()).toEqual(['Fever', 'knee']);
        expect(field.value()).toBe('Fever; knee');
    });

    test('a reason is added once, written as the list has it', () => {
        setUp();
        type(input(), 'fever; FEVER; Fever');
        key(input(), 'Enter');
        expect(tags()).toEqual(['Fever']);
    });

    test('reasons too long to save are refused and the text stays', () => {
        setUp({ maxLength: 20, value: 'Lab test', text: { tooLong: 'Too long.' } });
        type(input(), 'much too long for it');
        key(input(), 'Enter');
        expect(tags()).toEqual(['Lab test']);
        expect(input().value).toBe('much too long for it');
        expect(root.querySelector('[role="alert"]').textContent).toBe('Too long.');
    });

    test('a pasted list too long to save is in the value, so the save is refused, not made without it', () => {
        const field = setUp({ maxLength: 20, value: 'Fever' });
        type(input(), 'much too long for it;b');
        expect(tags()).toEqual(['Fever']);
        expect(field.value()).toBe('Fever; much too long for it; b');
        expect(values.pop()).toBe(field.value());
    });

    test('length is counted in characters, as the server counts it', () => {
        setUp({ maxLength: 5, choices: [{ title: 'abcd\u{1F600}', code: '', group: '' }] });
        choice('abcd\u{1F600}').click();
        expect(tags()).toEqual(['abcd\u{1F600}']);
    });

    test('the x and Delete remove a tag', () => {
        setUp({ value: 'a; b; c', text: { remove: 'Remove %s' } });
        expect(root.querySelector('.appt-reason-remove').getAttribute('aria-label')).toBe('Remove a');
        root.querySelectorAll('.appt-reason-remove')[1].click();
        expect(tags()).toEqual(['a', 'c']);
        key(root.querySelectorAll('.appt-reason')[0], 'Delete');
        expect(tags()).toEqual(['c']);
        expect(document.activeElement.textContent).toBe('c');
        expect(values.pop()).toBe('c');
    });

    test('Alt and an arrow move a tag, keep it focused and say where it is', () => {
        setUp({ value: 'a; b; c' });
        expect(key(root.querySelectorAll('.appt-reason')[0], 'ArrowRight', { altKey: true }).defaultPrevented).toBe(true);
        expect(tags()).toEqual(['b', 'a', 'c']);
        expect(document.activeElement.textContent).toBe('a');
        expect(root.querySelector('[aria-live]').textContent).toBe('a, 2/3');
        key(root.querySelectorAll('.appt-reason')[0], 'ArrowLeft', { altKey: true });
        expect(tags()).toEqual(['b', 'a', 'c']);
        expect(values).toEqual(['b; a; c']);
    });

    test('a drag saves the new order', () => {
        let options;
        window.Sortable = { create: (element, given) => { options = given; } };
        const field = setUp({ value: 'a; b; c' });
        options.onEnd({ oldDraggableIndex: 2, newDraggableIndex: 0 });
        expect(tags()).toEqual(['c', 'a', 'b']);
        expect(field.value()).toBe('c; a; b');
    });

    test('destroy lets go of the drag and drop, once', () => {
        const destroy = jest.fn();
        window.Sortable = { create: () => ({ destroy }) };
        const field = setUp({ value: 'a' });
        field.destroy();
        field.destroy();
        expect(destroy).toHaveBeenCalledTimes(1);
    });

    test('set replaces the reasons and drops typed text', () => {
        const field = setUp({ value: 'a; b' });
        type(input(), 'typed');
        field.set('');
        expect(tags()).toEqual([]);
        expect(values.pop()).toBe('');
    });

    test('while it saves, nothing can be changed', () => {
        window.Sortable = { create: jest.fn() };
        setUp({ value: 'a', disabled: true });
        expect(window.Sortable.create).not.toHaveBeenCalled();
        expect(Array.from(root.querySelectorAll('button, input')).every((control) => control.disabled || menu().contains(control))).toBe(true);
    });
});

describe('menu', () => {
    test('up to ten reasons: no search box and no headings', () => {
        setUp({ choices: many(10) });
        root.querySelector('.appt-reasons-toggle').click();
        expect(root.querySelector('.appt-reasons-search')).toBeNull();
        expect(root.querySelector('.appt-reasons-heading')).toBeNull();
        expect(document.activeElement).toBe(choice('Follow-up'));
    });

    test('more than ten: a focused search box and headings in the order given', () => {
        setUp({ choices: many(11) });
        root.querySelector('.appt-reasons-toggle').click();
        expect(document.activeElement).toBe(root.querySelector('.appt-reasons-search'));
        expect(Array.from(root.querySelectorAll('.appt-reasons-heading')).map((heading) => heading.textContent)).toEqual(['Visits', 'Tests', 'General', 'Extras']);
    });

    test('a row has its code, if any, and picking it adds only the title', () => {
        setUp();
        expect(choice('Fever').querySelector('.appt-reasons-code').textContent).toBe('386661006');
        expect(choice('Form review').querySelector('.appt-reasons-code')).toBeNull();
        root.querySelector('.appt-reasons-toggle').click();
        choice('Lab test').click();
        choice('Fever').click();
        expect(menu().hidden).toBe(false);
        expect(tags()).toEqual(['Lab test', 'Fever']);
        expect(choice('Fever').getAttribute('aria-pressed')).toBe('true');
        choice('Lab test').click();
        expect(tags()).toEqual(['Fever']);
        expect(choice('Lab test').getAttribute('aria-pressed')).toBe('false');
    });

    test('picking the reason that is typed in the box adds it; text too long stops the pick', () => {
        setUp({ maxLength: 20, text: { tooLong: 'Too long.' } });
        type(input(), 'fever');
        choice('Fever').click();
        expect(tags()).toEqual(['Fever']);
        expect(input().value).toBe('');
        type(input(), 'much too long for it');
        choice('Lab test').click();
        expect(tags()).toEqual(['Fever']);
        expect(input().value).toBe('much too long for it');
        expect(root.querySelector('[role="alert"]').textContent).toBe('Too long.');
    });

    test('search finds a title, a code or a group and hides empty groups', () => {
        setUp({ choices: many(11) });
        root.querySelector('.appt-reasons-toggle').click();
        const search = root.querySelector('.appt-reasons-search');
        type(search, 'LAB');
        expect(shown()).toEqual(['Lab test']);
        expect(Array.from(root.querySelectorAll('.appt-reasons-group:not([hidden])')).length).toBe(1);
        type(search, '38666');
        expect(shown()).toEqual(['Fever']);
        type(search, 'general');
        expect(shown()).toEqual(['Fever', 'Form review']);
        type(search, 'zzz');
        expect(root.querySelector('.appt-reasons-none').hidden).toBe(false);
        expect(key(search, 'Enter').defaultPrevented).toBe(true);
        expect(tags()).toEqual([]);
        type(search, 'fev');
        key(search, 'Enter');
        expect(tags()).toEqual(['Fever']);
    });

    // top and bottom: where the field is in a window 700 high; the menu is 300 high, 240 of it the list.
    function layOut(top, bottom) {
        const size = (element, name, value) => Object.defineProperty(element, name, { configurable: true, value });
        root.getBoundingClientRect = () => ({ top, bottom });
        size(document.documentElement, 'clientHeight', 700);
        size(menu(), 'offsetHeight', 300);
        const list = menu().querySelector('.appt-reasons-list');
        size(list, 'offsetHeight', 240);
        list.style.maxHeight = '';
        return list;
    }
    afterEach(() => {
        delete document.documentElement.clientHeight;
    });

    test.each([
        ['below when it fits there', 100, 140, false, '492px'],
        ['above when it only fits there', 400, 600, true, '332px'],
        ['below and shorter when neither side fits it and below has more room', 200, 440, false, '192px']
    ])('floats %s', (name, top, bottom, above, height) => {
        setUp();
        const list = layOut(top, bottom);
        root.querySelector('.appt-reasons-toggle').click();
        expect(root.classList.contains('appt-reasons-floating')).toBe(true);
        expect(root.classList.contains('appt-reasons-above')).toBe(above);
        expect(list.style.maxHeight).toBe(height); // no style sheet here to cap it lower
    });

    test('stays on its side while reasons are picked, and fits itself again when the window changes', () => {
        setUp();
        layOut(300, 340);
        root.querySelector('.appt-reasons-toggle').click();
        expect(root.classList.contains('appt-reasons-above')).toBe(false);
        const list = layOut(350, 500);
        choice('Fever').click();
        expect(root.classList.contains('appt-reasons-above')).toBe(false);
        expect(list.style.maxHeight).toBe('132px');
        window.dispatchEvent(new Event('resize'));
        expect(root.classList.contains('appt-reasons-above')).toBe(true);
    });

    test('takes its place in the page when the caller makes room for it', () => {
        setUp({ onMenu: () => {} });
        root.querySelector('.appt-reasons-toggle').click();
        expect(root.classList.contains('appt-reasons-floating')).toBe(false);
    });

    test('arrows move through the rows and Escape closes only the menu', () => {
        setUp({ choices: many(11) });
        const outer = jest.fn();
        document.body.addEventListener('keydown', outer);
        key(input(), 'ArrowDown');
        const search = root.querySelector('.appt-reasons-search');
        type(search, 'general');
        key(search, 'ArrowDown');
        key(document.activeElement, 'ArrowDown');
        expect(document.activeElement).toBe(choice('Form review'));
        key(document.activeElement, 'ArrowUp');
        key(document.activeElement, 'ArrowUp');
        expect(document.activeElement).toBe(search);
        outer.mockClear();
        key(search, 'Escape');
        expect(outer).not.toHaveBeenCalled();
        expect(menu().hidden).toBe(true);
        expect(document.activeElement).toBe(input());
        document.body.removeEventListener('keydown', outer);
    });

    test('a click elsewhere closes it, and an empty list has no arrow', () => {
        setUp();
        root.querySelector('.appt-reasons-toggle').click();
        document.getElementById('elsewhere').dispatchEvent(new MouseEvent('mousedown', { bubbles: true }));
        expect(menu().hidden).toBe(true);
        setUp({ choices: [] });
        expect(root.querySelector('.appt-reasons-toggle')).toBeNull();
        type(input(), 'typed');
        key(input(), 'Enter');
        expect(tags()).toEqual(['typed']);
    });
});
