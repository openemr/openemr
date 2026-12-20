/**
 * @jest-environment jsdom
 */

/**
 * The handshake that keeps one OpenEMR window per login
 * (public/js/patient-tabs/window-lock.js).
 *
 * Run with: npm run test:js -- tests/js/patient-tabs-window-lock.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import { createWindowLock, showLockScreen } from '../../public/js/patient-tabs/window-lock.js';

function windowLock(id = 'me', claimed = true, login = undefined) {
    const sent = [];
    const locks = [];
    const states = [];
    const claim = jest.fn(() => Promise.resolve(claimed));
    let timer = null;
    const handshake = createWindowLock({
        id,
        post: (message) => sent.push(message),
        claim,
        lock: (reason) => locks.push(reason),
        onState: (state) => states.push(state),
        login,
    });
    return {
        handshake, sent, locks, states, claim,
        start: () => handshake.start((then) => {
            timer = then;
        }),
        waitEnds: () => timer(),
    };
}

test('the first window asks, hears nothing, and becomes the one in use', async () => {
    const w = windowLock();
    w.start();
    expect(w.sent).toEqual([{ type: 'hello', from: 'me' }]);
    w.waitEnds();
    await Promise.resolve();
    expect(w.claim).toHaveBeenCalledTimes(1);
    expect(w.handshake.state).toBe('active');
    expect(w.locks).toEqual([]);
});

test('a second window that hears the first one locks, and does not claim', () => {
    const w = windowLock();
    w.start();
    w.handshake.receive({ type: 'here', from: 'other' });
    w.waitEnds();
    expect(w.handshake.state).toBe('locked');
    expect(w.locks).toEqual(['already-open']);
    expect(w.claim).not.toHaveBeenCalled();
});

test('an answer that comes while this window is already claiming does not lock it', async () => {
    const w = windowLock();
    let answerClaim;
    w.claim.mockImplementation(() => new Promise((resolve) => {
        answerClaim = resolve;
    }));
    w.start();
    w.waitEnds();
    w.handshake.receive({ type: 'here', from: 'other' });
    answerClaim(true);
    await Promise.resolve();
    expect(w.handshake.state).toBe('active');
    expect(w.locks).toEqual([]);
});

test('windows of another login are not heard, and messages name the login', async () => {
    const w = windowLock('me', true, 'login-2');
    w.start();
    expect(w.sent).toEqual([{ type: 'hello', from: 'me', login: 'login-2' }]);
    w.handshake.receive({ type: 'here', from: 'old', login: 'login-1' });
    w.waitEnds();
    await Promise.resolve();
    expect(w.handshake.state).toBe('active');
    expect(w.locks).toEqual([]);
    w.handshake.receive({ type: 'hello', from: 'other', login: 'login-2' });
    expect(w.sent).toContainEqual({ type: 'here', from: 'me', login: 'login-2' });
});

test('the window in use answers a new window', async () => {
    const w = windowLock();
    await w.handshake.claimHere();
    w.handshake.receive({ type: 'hello', from: 'other' });
    expect(w.sent).toEqual([{ type: 'here', from: 'me' }]);
});

test('the window in use locks when another takes over', async () => {
    const w = windowLock();
    await w.handshake.claimHere();
    w.handshake.receive({ type: 'took_over', from: 'other' });
    expect(w.handshake.state).toBe('locked');
    expect(w.locks).toEqual(['taken-over']);
});

test('taking over claims the window, then tells the others', async () => {
    const w = windowLock();
    w.handshake.receive({ type: 'here', from: 'other' });
    await w.handshake.takeOver();
    expect(w.claim).toHaveBeenCalledTimes(1);
    expect(w.handshake.state).toBe('active');
    expect(w.sent).toEqual([{ type: 'took_over', from: 'me' }]);
});

test('a window that cannot tell the server it is in use locks with a retry instead of carrying on', async () => {
    const w = windowLock('me', false);
    w.start();
    w.waitEnds();
    await Promise.resolve();
    expect(w.handshake.state).toBe('locked');
    expect(w.locks).toEqual(['claim-failed']);
});

test('a failed take-over does not tell the other windows', async () => {
    const w = windowLock('me', false);
    w.handshake.receive({ type: 'here', from: 'other' });
    expect(await w.handshake.takeOver()).toBe(false);
    expect(w.sent).toEqual([]);
});

test('a window the server says is not in use locks, once', async () => {
    const w = windowLock();
    await w.handshake.claimHere();
    w.handshake.notInUse();
    w.handshake.notInUse();
    expect(w.handshake.state).toBe('locked');
    expect(w.locks).toEqual(['taken-over']);
});

test('a refused form tells the lock screen it was not saved, even when already locked', async () => {
    const w = windowLock();
    await w.handshake.claimHere();
    w.handshake.notInUse();
    w.handshake.notInUse(true);
    expect(w.locks).toEqual(['taken-over', 'taken-over-not-saved']);
});

test('two windows started together: the one the server refuses locks', async () => {
    const first = windowLock('first');
    const second = windowLock('second');
    first.start();
    second.start();
    first.waitEnds();
    second.waitEnds();
    await Promise.resolve();
    // Both claimed; the server keeps the later claim and refuses the other's requests.
    first.handshake.notInUse();
    expect(first.handshake.state).toBe('locked');
    expect(second.handshake.state).toBe('active');
});

test('a locked or pending window does not answer, and a window ignores its own messages', () => {
    const w = windowLock();
    w.handshake.receive({ type: 'hello', from: 'other' });
    w.handshake.receive({ type: 'here', from: 'me' });
    w.handshake.receive(null);
    expect(w.sent).toEqual([]);
    expect(w.handshake.state).toBe('pending');
});

describe('the lock screen', () => {
    function page() {
        const doc = document;
        doc.body.innerHTML = `<div id="app"><button id="behind">Behind</button></div>
            <template id="oe-window-lock-template"><div id="oe-window-lock">
                <p class="oe-window-lock-message" data-already-open="Already open." data-taken-over="In use elsewhere." data-taken-over-not-saved="In use elsewhere; not saved." data-claim-failed="Could not start."></p>
                <button type="button">Use OpenEMR here</button>
            </div></template>`;
        return doc;
    }

    test.each([
        ['already-open', 'Already open.'],
        ['taken-over', 'In use elsewhere.'],
        ['claim-failed', 'Could not start.'],
        ['taken-over-not-saved', 'In use elsewhere; not saved.'],
    ])('says why for %s', (reason, text) => {
        const doc = page();
        showLockScreen(reason, () => {}, doc);
        expect(doc.querySelector('.oe-window-lock-message').textContent).toBe(text);
    });

    test('takes focus and makes the page behind it inert', () => {
        const doc = page();
        showLockScreen('taken-over', () => {}, doc);
        const screen = doc.getElementById('oe-window-lock');
        expect(doc.activeElement).toBe(screen.querySelector('button'));
        expect(doc.getElementById('app').inert).toBe(true);
        expect(screen.inert).toBe(false);
    });

    test('its button takes over', () => {
        const doc = page();
        const takeOver = jest.fn();
        showLockScreen('already-open', takeOver, doc);
        showLockScreen('taken-over', takeOver, doc);
        doc.querySelector('#oe-window-lock button').click();
        expect(takeOver).toHaveBeenCalledTimes(1);
        expect(doc.querySelectorAll('#oe-window-lock')).toHaveLength(1);
    });
});
