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

let frames;
let tabsList;
const now = (fn) => fn();
const frameFor = (name) => frames[name] ?? null;

function show(name) {
    for (const tab of tabsList()) {
        tab.visible(tab.name() === name);
    }
}

beforeEach(() => {
    frames = { bil0: fakeFrame(), pat: fakeFrame() };
    tabsList = ko.observableArray([fakeTab('bil0', true), fakeTab('pat', false)]);
    keepTabScroll(tabsList, frameFor, now);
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

    test('a frame gets one load listener however often its tab is hidden', () => {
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

        expect(listeners).toBe(1);
        expect(frames.bil0.contentWindow.scrollY).toBe(500);
    });

    test('a page loaded after the tab is shown, before the restore runs, keeps its own top', () => {
        const queued = [];
        frames = { bil0: fakeFrame(), pat: fakeFrame() };
        tabsList = ko.observableArray([fakeTab('bil0', true), fakeTab('pat', false)]);
        keepTabScroll(tabsList, frameFor, (fn) => queued.push(fn));
        frames.bil0.contentWindow.scrollTo(0, 11801);

        show('pat');
        show('bil0');
        frames.bil0.dispatchEvent(new Event('load'));
        queued.forEach((fn) => fn());

        expect(frames.bil0.contentWindow.scrollY).toBe(0);
    });
});
