/**
 * @jest-environment jsdom
 */

/**
 * A tab's scroll position survives a visit to another tab (public/js/tabs/tab-scroll.js).
 *
 * Run with: npm run test:js -- tests/js/tab-scroll.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import ko from 'knockout';
import { keepTabScroll } from '../../public/js/tabs/tab-scroll.js';

/** A frame whose window scrolls like a page; hiding it puts it back at the top, as Chrome does. */
function fakeFrame() {
    const frame = new EventTarget();
    frame.contentWindow = {
        document: {},
        scrollX: 0,
        scrollY: 0,
        scrollTo(x, y) {
            this.scrollX = x;
            this.scrollY = y;
        },
    };
    return frame;
}

function fakeTab(name, visible) {
    const tab = { name: () => name, visible: ko.observable(visible) };
    // The display: none the tab template binds to visible drops the frame's position.
    tab.visible.subscribe((isVisible) => {
        if (!isVisible && frames[name] && !frames[name].crossOrigin) {
            frames[name].contentWindow.scrollTo(0, 0);
        }
    });
    return tab;
}

/** The frame shows a new document at its top, as a navigation does (its load comes later, if at all). */
function navigate(frame) {
    frame.contentWindow.document = {};
    frame.contentWindow.scrollTo(0, 0);
}

let frames;
let tabsList;
let switchEnds;
const now = (fn) => fn();
const frameFor = (name) => frames[name] ?? null;
const atSwitchEnd = (fn) => switchEnds.push(fn);

/** One switch, as activateTab() does it: each tab in list order, then the end of the task. */
function show(name) {
    for (const tab of tabsList()) {
        tab.visible(tab.name() === name);
    }
    switchEnds.splice(0).forEach((fn) => fn());
}

beforeEach(() => {
    switchEnds = [];
    frames = { bil0: fakeFrame(), pat: fakeFrame() };
    tabsList = ko.observableArray([fakeTab('bil0', true), fakeTab('pat', false)]);
    keepTabScroll(tabsList, frameFor, now, atSwitchEnd);
});

describe('tab scroll positions', () => {
    test('a tab comes back where it was left', () => {
        frames.bil0.contentWindow.scrollTo(0, 11801);

        show('pat');
        expect(frames.bil0.contentWindow.scrollY).toBe(0);
        show('bil0');

        expect(frames.bil0.contentWindow.scrollY).toBe(11801);
    });

    test('a tab added later is followed too', () => {
        frames.rep = fakeFrame();
        tabsList.push(fakeTab('rep', false));
        show('rep');
        frames.rep.contentWindow.scrollTo(40, 900);

        show('bil0');
        show('rep');

        expect(frames.rep.contentWindow.scrollX).toBe(40);
        expect(frames.rep.contentWindow.scrollY).toBe(900);
    });

    test('a new page loaded while hidden starts at its top', () => {
        frames.bil0.contentWindow.scrollTo(0, 11801);

        show('pat');
        navigate(frames.bil0);
        frames.bil0.dispatchEvent(new Event('load'));
        show('bil0');

        expect(frames.bil0.contentWindow.scrollY).toBe(0);
    });

    test('a position is restored once, not again after the user scrolls to the top', () => {
        frames.bil0.contentWindow.scrollTo(0, 500);
        show('pat');
        show('bil0');
        frames.bil0.contentWindow.scrollTo(0, 0);

        show('pat');
        show('bil0');

        expect(frames.bil0.contentWindow.scrollY).toBe(0);
    });

    test('a tab without a frame, or with a frame it cannot read, is left alone', () => {
        frames.bil0 = null;
        expect(() => {
            show('pat');
            show('bil0');
        }).not.toThrow();

        const crossOrigin = new EventTarget();
        crossOrigin.crossOrigin = true;
        Object.defineProperty(crossOrigin, 'contentWindow', {
            get() {
                throw new DOMException('Blocked a frame', 'SecurityError');
            },
        });
        frames.bil0 = crossOrigin;
        expect(() => {
            show('pat');
            show('bil0');
        }).not.toThrow();
    });

    test('no load listeners are left on a frame however often its tab is hidden', () => {
        let listeners = 0;
        const add = frames.bil0.addEventListener.bind(frames.bil0);
        frames.bil0.addEventListener = (...args) => {
            listeners++;
            add(...args);
        };

        for (let i = 1; i <= 5; i++) {
            frames.bil0.contentWindow.scrollTo(0, 100 * i);
            show('pat');
            show('bil0');
        }

        expect(listeners).toBe(0);
        expect(frames.bil0.contentWindow.scrollY).toBe(500);
    });

    test('a new page shown before the restore runs keeps its own top, loaded or not', () => {
        const queued = [];
        frames = { bil0: fakeFrame(), pat: fakeFrame() };
        tabsList = ko.observableArray([fakeTab('bil0', true), fakeTab('pat', false)]);
        keepTabScroll(tabsList, frameFor, (fn) => queued.push(fn), atSwitchEnd);
        frames.bil0.contentWindow.scrollTo(0, 11801);

        show('pat');
        show('bil0');
        navigate(frames.bil0);
        queued.forEach((fn) => fn());

        expect(frames.bil0.contentWindow.scrollY).toBe(0);
    });

    test('a tab shown before the hidden one in the list does not shift the saved position', () => {
        // The calendar comes first, so it is displayed beside the Billing Manager for a moment,
        // and the browser moves the shrunken Billing Manager frame down to keep its content in view.
        frames.cal = fakeFrame();
        const cal = fakeTab('cal', false);
        cal.visible.subscribe((isVisible) => {
            if (isVisible && frames.bil0.contentWindow.scrollY > 0) {
                frames.bil0.contentWindow.scrollTo(0, frames.bil0.contentWindow.scrollY + 563);
            }
        }, null, 'change');
        tabsList.unshift(cal);
        frames.bil0.contentWindow.scrollTo(0, 11801);

        show('cal');
        show('bil0');

        expect(frames.bil0.contentWindow.scrollY).toBe(11801);
    });
});
