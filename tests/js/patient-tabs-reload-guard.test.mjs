/**
 * @jest-environment jsdom
 */

/**
 * Reload shortcuts in the OpenEMR window (public/js/patient-tabs/reload-guard.js).
 *
 * Run with: npm run test:js -- tests/js/patient-tabs-reload-guard.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { isReloadShortcut } from '../../public/js/patient-tabs/reload-guard.js';

function press(keys) {
    const event = new KeyboardEvent('keydown', { cancelable: true, bubbles: true, ...keys });
    document.body.dispatchEvent(event);
    return event.defaultPrevented;
}

describe('isReloadShortcut', () => {
    test.each([
        [{ key: 'F5' }, true],
        [{ key: 'F5', ctrlKey: true }, true],
        [{ key: 'r', ctrlKey: true }, true],
        [{ key: 'r', metaKey: true }, true],
        [{ key: 'R', ctrlKey: true, shiftKey: true }, true],
        [{ key: 'r' }, false],
        [{ key: 's', ctrlKey: true }, false],
        [{ key: 'r', ctrlKey: true, altKey: true }, false],
    ])('%o is %s', (keys, expected) => {
        expect(isReloadShortcut(keys)).toBe(expected);
    });
});

describe('the guard installed on import', () => {
    afterEach(() => {
        delete window.oeWindowId;
    });

    test('cancels reload shortcuts inside the main window', () => {
        window.oeWindowId = 'w1';
        expect(press({ key: 'F5' })).toBe(true);
        expect(press({ key: 'r', ctrlKey: true })).toBe(true);
    });

    test('leaves other keys alone', () => {
        window.oeWindowId = 'w1';
        expect(press({ key: 's', ctrlKey: true })).toBe(false);
        expect(press({ key: 'r' })).toBe(false);
    });

    test('leaves reload alone outside the main window', () => {
        expect(press({ key: 'F5' })).toBe(false);
    });
});
