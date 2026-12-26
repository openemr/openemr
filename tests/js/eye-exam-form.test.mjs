/**
 * @jest-environment jsdom
 */

/**
 * The eye exam form's keyboard shortcuts and side panel.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import hotkeys from 'hotkeys-js';

const showFunctions = ['show_TEXT', 'show_DRAW', 'show_QP', 'show_KB'];
const priorVisit = jest.fn();

function press(key, modifiers, target = document.body) {
    const event = new KeyboardEvent('keydown', {
        key,
        keyCode: key.toUpperCase().charCodeAt(0),
        bubbles: true,
        cancelable: true,
        ...modifiers,
    });
    target.dispatchEvent(event);
    target.dispatchEvent(new KeyboardEvent('keyup', { key, keyCode: event.keyCode, bubbles: true }));
    return event;
}

beforeAll(async () => {
    document.body.innerHTML = `
        <textarea id="notes"></textarea>
        <span id="PRIORS_ALL_minus_one"></span>
        <a id="right-panel-link" href="#right-panel"></a>
        <div id="right-panel" class="panel_side"><span id="close-panel-bt"></span></div>`;
    document.getElementById('PRIORS_ALL_minus_one').addEventListener('click', priorVisit);
    window.hotkeys = hotkeys;
    for (const name of showFunctions) {
        window[name] = jest.fn();
    }
    await import('../../public/js/eye-exam/exam-form.js');
});

beforeEach(() => jest.clearAllMocks());

describe.each([
    ['Ctrl', { ctrlKey: true }],
    ['Command', { metaKey: true }],
])('with %s held', (_name, modifiers) => {
    test.each([
        ['t', 'show_TEXT'],
        ['d', 'show_DRAW'],
        ['b', 'show_QP'],
        ['k', 'show_KB'],
    ])('%s calls only %s, instead of the browser shortcut', (key, expected) => {
        const event = press(key, modifiers);

        expect(showFunctions.filter((name) => window[name].mock.calls.length > 0)).toEqual([expected]);
        expect(window[expected]).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(true);
    });

    test('p opens the previous visit instead of printing', () => {
        const event = press('p', modifiers);

        expect(priorVisit).toHaveBeenCalledTimes(1);
        expect(event.defaultPrevented).toBe(true);
    });
});

test('shortcuts work while typing in a field', () => {
    press('b', { ctrlKey: true }, document.getElementById('notes'));

    expect(window.show_QP).toHaveBeenCalledTimes(1);
});

test('typing a letter without a modifier does nothing', () => {
    const event = press('b', {}, document.getElementById('notes'));

    expect(window.show_QP).not.toHaveBeenCalled();
    expect(event.defaultPrevented).toBe(false);
});

test('the link toggles the panel and the close button closes it', () => {
    const panel = document.getElementById('right-panel');
    const link = document.getElementById('right-panel-link');
    const isOpen = () => panel.classList.contains('panel_side_open');

    link.click();
    expect(isOpen()).toBe(true);
    link.click();
    expect(isOpen()).toBe(false);

    link.click();
    document.getElementById('close-panel-bt').click();
    expect(isOpen()).toBe(false);
});

test('the panel still closes when hotkeys-js did not load', async () => {
    document.body.innerHTML = `
        <a id="right-panel-link" href="#right-panel"></a>
        <div id="right-panel" class="panel_side panel_side_open"><span id="close-panel-bt"></span></div>`;
    delete window.hotkeys;
    jest.resetModules();
    await expect(import('../../public/js/eye-exam/exam-form.js')).rejects.toThrow(TypeError);

    document.getElementById('close-panel-bt').click();

    expect(document.getElementById('right-panel').classList.contains('panel_side_open')).toBe(false);
});
