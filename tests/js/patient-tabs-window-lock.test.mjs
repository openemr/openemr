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
import { createWindowLock } from '../../public/js/patient-tabs/window-lock.js';

function windowLock(id = 'me') {
    const sent = [];
    const locks = [];
    const states = [];
    const claim = jest.fn(() => Promise.resolve());
    let timer = null;
    const handshake = createWindowLock({
        id,
        post: (message) => sent.push(message),
        claim,
        lock: (reason) => locks.push(reason),
        onState: (state) => states.push(state),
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

test('a locked or pending window does not answer, and a window ignores its own messages', () => {
    const w = windowLock();
    w.handshake.receive({ type: 'hello', from: 'other' });
    w.handshake.receive({ type: 'here', from: 'me' });
    w.handshake.receive(null);
    expect(w.sent).toEqual([]);
    expect(w.handshake.state).toBe('pending');
});
