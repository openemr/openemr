/**
 * Keeps each tab's scroll position while another tab is shown.
 *
 * The tabbed UI hides inactive tabs with display: none, and the browser
 * drops a hidden frame's scroll position, so a long page such as the
 * Billing Manager came back at the top after a visit to another tab.
 * This saves the frame's position just before its tab is hidden and puts
 * it back when the tab is shown again. A frame that loads a new page while
 * hidden starts at the top of that page, as it would have anyway.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * The frame's window, or null when it has none or belongs to another origin.
 *
 * @param {HTMLIFrameElement|null} frame
 * @returns {Window|null}
 */
function frameWindow(frame) {
    if (!frame) {
        return null;
    }
    try {
        const win = frame.contentWindow;
        // Reading a cross-origin frame's scroll position throws.
        return win && typeof win.scrollY === 'number' ? win : null;
    } catch (e) {
        if (e instanceof DOMException) {
            return null;
        }
        throw e;
    }
}

/**
 * Follows one tab: saves its frame's scroll position when it is hidden,
 * and restores it when it is shown.
 *
 * @param {{name: function(): string, visible: {subscribe: function}}} tab
 * @param {function(string): (HTMLIFrameElement|null)} frameFor finds a tab's frame by its name
 * @param {function(function): void} later runs a function once the tab is displayed again
 */
export function keepScrollOf(tab, frameFor, later) {
    // The position saved when the tab was hidden, with the page it belongs to.
    let saved = null;
    // How many pages the frame has loaded; one listener per frame keeps the count.
    let page = 0;
    let watched = null;
    const watch = (frame) => {
        if (frame !== watched) {
            frame.addEventListener('load', () => {
                page++;
            });
            watched = frame;
        }
    };

    tab.visible.subscribe((wasVisible) => {
        if (!wasVisible) {
            return;
        }
        const frame = frameFor(tab.name());
        const win = frameWindow(frame);
        if (!win) {
            return;
        }
        watch(frame);
        saved = win.scrollX === 0 && win.scrollY === 0 ? null : { x: win.scrollX, y: win.scrollY, page };
    }, null, 'beforeChange');

    tab.visible.subscribe((isVisible) => {
        if (!isVisible || saved === null) {
            return;
        }
        const position = saved;
        saved = null;
        later(() => {
            // A new page in the frame (loaded while hidden, or since it was shown) starts at its own top.
            if (position.page !== page) {
                return;
            }
            const win = frameWindow(frameFor(tab.name()));
            if (win) {
                win.scrollTo(position.x, position.y);
            }
        });
    });
}

/**
 * Follows every tab in the list, and each tab added to it later.
 *
 * @param {{(): Array, subscribe: function}} tabsList the tabs' observable array
 * @param {function(string): (HTMLIFrameElement|null)} frameFor finds a tab's frame by its name
 * @param {function(function): void} [later] defaults to the next animation frame
 */
export function keepTabScroll(tabsList, frameFor, later = (fn) => window.requestAnimationFrame(fn)) {
    const followed = new WeakSet();
    const follow = (tabs) => {
        for (const tab of tabs) {
            if (!followed.has(tab)) {
                followed.add(tab);
                keepScrollOf(tab, frameFor, later);
            }
        }
    };
    follow(tabsList());
    tabsList.subscribe(follow);
}
