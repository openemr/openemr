/**
 * @jest-environment jsdom
 */

/**
 * Calendar Visit Lists, appointment editor (library/js/calendarVisitListBlock.js): asking
 * before a Visit List block with patients is deleted or given another category.
 *
 * Run with: npm run test:js -- tests/js/calendar-visit-list-block.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const block = new Function(
    fs.readFileSync(path.resolve(__dirname, '../../library/js/calendarVisitListBlock.js'), 'utf8') +
    '\nreturn { pcVisitListBlockAsksLater, pcVisitListBlockConfirm, pcVisitListPastBlockConfirm };'
)();

const CONFIG = {
    categoryId: 21,
    messages: { all: '2 patients from today on.', future: '1 patient on 3/9 and later.' },
    deleteText: 'Deleting this event cannot be undone.',
};

function form(action, category, scope) {
    document.body.innerHTML = `
        <form>
            <input name="form_action" value="${action}">
            <select name="form_category"><option value="21">Visit List</option><option value="9">Office</option></select>
            <input name="recurr_affect" value="${scope}">
            <input name="form_save" type="button" disabled>
        </form>`;
    const f = document.forms[0];
    f.elements.form_category.value = category;
    return f;
}

describe('pcVisitListBlockConfirm', () => {
    let confirmSpy;

    beforeEach(() => {
        confirmSpy = jest.spyOn(window, 'confirm');
    });

    afterEach(() => {
        confirmSpy.mockRestore();
    });

    test('a block with no patients goes on without asking', () => {
        expect(block.pcVisitListBlockConfirm([], form('delete', '21', ''))).toBe(true);
        expect(block.pcVisitListBlockConfirm(undefined, form('delete', '21', ''))).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    test('a save that keeps the category goes on without asking', () => {
        expect(block.pcVisitListBlockConfirm(CONFIG, form('save', '21', 'all'))).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    test('a duplicate with another category goes on without asking', () => {
        expect(block.pcVisitListBlockConfirm(CONFIG, form('duplicate', '9', ''))).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    test('a delete of a block that does not repeat asks with the message for all dates', () => {
        confirmSpy.mockReturnValue(true);

        expect(block.pcVisitListBlockConfirm(CONFIG, form('delete', '21', ''))).toBe(true);
        expect(confirmSpy).toHaveBeenCalledWith('2 patients from today on.');
    });

    test('a category change asks with the message for the chosen scope', () => {
        confirmSpy.mockReturnValue(true);

        expect(block.pcVisitListBlockConfirm(CONFIG, form('save', '9', 'future'))).toBe(true);
        expect(confirmSpy).toHaveBeenCalledWith('1 patient on 3/9 and later.');
    });

    test('a delete of a scope with no patients asks the usual question', () => {
        confirmSpy.mockReturnValue(true);

        expect(block.pcVisitListBlockConfirm(CONFIG, form('delete', '21', 'current'))).toBe(true);
        expect(confirmSpy).toHaveBeenCalledWith('Deleting this event cannot be undone.');
    });

    test('a category change of a scope with no patients goes on without asking', () => {
        expect(block.pcVisitListBlockConfirm(CONFIG, form('save', '9', 'current'))).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    test('cancelling sets the form back', () => {
        confirmSpy.mockReturnValue(false);
        window.EnableForm = jest.fn();
        window.HideRecurrPopup = jest.fn();
        const f = form('delete', '21', 'future');

        expect(block.pcVisitListBlockConfirm(CONFIG, f)).toBe(false);
        expect(f.elements.recurr_affect.value).toBe('');
        expect(f.elements.form_action.value).toBe('');
        expect(f.elements.form_save.disabled).toBe(false);
        expect(window.EnableForm).toHaveBeenCalled();
        expect(window.HideRecurrPopup).toHaveBeenCalled();
        delete window.EnableForm;
        delete window.HideRecurrPopup;
    });

    test('cancelling works without the editor functions', () => {
        confirmSpy.mockReturnValue(false);

        expect(block.pcVisitListBlockConfirm(CONFIG, form('delete', '21', ''))).toBe(false);
    });
});

describe('pcVisitListBlockAsksLater', () => {
    test('only a block with patients asks later', () => {
        expect(block.pcVisitListBlockAsksLater(CONFIG)).toBe(true);
        expect(block.pcVisitListBlockAsksLater([])).toBe(false);
        expect(block.pcVisitListBlockAsksLater({ messages: {} })).toBe(false);
    });
});

describe('pcVisitListPastBlockConfirm', () => {
    const PAST = { date: '2026-03-09', message: 'This Visit List is on 03/09/2026, a date that has passed.' };
    let confirmSpy;

    beforeEach(() => {
        confirmSpy = jest.spyOn(window, 'confirm');
    });

    afterEach(() => {
        confirmSpy.mockRestore();
    });

    test('a block not on a past date goes on without asking', () => {
        expect(block.pcVisitListPastBlockConfirm([], form('save', '21', ''), '2026-03-16')).toBe(true);
        expect(block.pcVisitListPastBlockConfirm(undefined, form('save', '21', ''), '2026-03-16')).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    test('a past block saved on its own date, or deleted, goes on without asking', () => {
        expect(block.pcVisitListPastBlockConfirm(PAST, form('save', '21', ''), '2026-03-09')).toBe(true);
        expect(block.pcVisitListPastBlockConfirm(PAST, form('delete', '21', ''), '2026-03-16')).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    test('a past block saved on another date asks, and goes on when the user agrees', () => {
        confirmSpy.mockReturnValue(true);

        expect(block.pcVisitListPastBlockConfirm(PAST, form('save', '21', ''), '2026-03-16')).toBe(true);
        expect(confirmSpy).toHaveBeenCalledWith(PAST.message);
    });

    test('a past block saved on its own date with another provider asks too', () => {
        confirmSpy.mockReturnValue(true);
        const withProvider = Object.assign({}, PAST, { providers: ['7'] });
        const f = form('save', '21', '');
        f.insertAdjacentHTML('beforeend', '<select name="form_provider"><option value="7">Rivera</option><option value="8">Lee</option></select>');

        f.elements.form_provider.value = '7';
        expect(block.pcVisitListPastBlockConfirm(withProvider, f, '2026-03-09')).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();

        f.elements.form_provider.value = '8';
        expect(block.pcVisitListPastBlockConfirm(withProvider, f, '2026-03-09')).toBe(true);
        expect(confirmSpy).toHaveBeenCalledWith(PAST.message);
    });

    test('several providers are compared as a set', () => {
        confirmSpy.mockReturnValue(true);
        const f = form('save', '21', '');
        f.insertAdjacentHTML('beforeend', '<select name="form_provider[]" multiple><option value="7" selected>Rivera</option><option value="8" selected>Lee</option></select>');

        expect(block.pcVisitListPastBlockConfirm(Object.assign({}, PAST, { providers: ['8', '7'] }), f, '2026-03-09')).toBe(true);
        expect(confirmSpy).not.toHaveBeenCalled();
    });

    test('a cancel sets the form back', () => {
        confirmSpy.mockReturnValue(false);
        const f = form('save', '21', 'all');

        expect(block.pcVisitListPastBlockConfirm(PAST, f, '2026-03-16')).toBe(false);
        expect(f.elements.form_action.value).toBe('');
        expect(f.elements.recurr_affect.value).toBe('');
        expect(f.elements.form_save.disabled).toBe(false);
    });
});
