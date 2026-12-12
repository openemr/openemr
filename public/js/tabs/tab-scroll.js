/**
 * Keeps each tab's scroll position while another tab is shown.
 *
 * The tabbed UI hides inactive tabs with display: none, and the browser
 * drops a hidden frame's scroll position, so a long page such as the
 * Billing Manager came back at the top after a visit to another tab.
 * This saves the frame's position just before its tab is hidden and puts
 * it back when the tab is shown again, if the frame still shows the same
 * document. A new page in the frame starts at its own top, as it would have anyway.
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
 * The tab's frame position and the document it is in, or null when the frame can't be read.
 *
 * @returns {{x: number, y: number, document: Document}|null}
 */
function readPosition(tab, frameFor) {
    const win = frameWindow(frameFor(tab.name()));
    return win ? { x: win.scrollX, y: win.scrollY, document: win.document } : null;
}

/**
 * Follows one tab: saves its frame's position when it is hidden, and restores it
 * when it is shown, if the frame still shows the same document.
 *
 * @param {{name: function(): string, visible: {subscribe: function}}} tab
 * @param {function(string): (HTMLIFrameElement|null)} frameFor finds a tab's frame by its name
 * @param {function(function): void} later runs a function once the tab is displayed again
 * @param {function(object): (object|null)} positionBeforeSwitch the tab's position before the current switch began
 */
function keepScrollOf(tab, frameFor, later, positionBeforeSwitch) {
    let saved = null;

    tab.visible.subscribe((wasVisible) => {
        // Any change starts a switch, so the visible tabs' positions are taken before it moves anything.
        const position = positionBeforeSwitch(tab);
        if (wasVisible) {
            saved = position && (position.x !== 0 || position.y !== 0) ? position : null;
        }
    }, null, 'beforeChange');

    tab.visible.subscribe((isVisible) => {
        if (!isVisible || saved === null) {
            return;
        }
        const position = saved;
        saved = null;
        later(() => {
            // Only the page the position was saved on gets it back: a new page in the
            // frame, loaded or still loading, starts at its own top.
            const win = frameWindow(frameFor(tab.name()));
            if (win && win.document === position.document) {
                win.scrollTo(position.x, position.y);
            }
        });
    });
}

/**
 * Follows every tab in the list, and each tab added to it later.
 *
 * A switch shows one tab and hides the others in list order, so the tab being
 * shown can be displayed beside the one being hidden for a moment; the browser
 * then shifts the shrunken frame's position to keep its content in view. The
 * positions are therefore taken once per switch, before its first change.
 *
 * @param {{(): Array, subscribe: function}} tabsList the tabs' observable array
 * @param {function(string): (HTMLIFrameElement|null)} frameFor finds a tab's frame by its name
 * @param {function(function): void} [later] defaults to the next animation frame
 * @param {function(function): void} [afterSwitch] defaults to the end of the current task
 */
export function keepTabScroll(
    tabsList,
    frameFor,
    later = (fn) => window.requestAnimationFrame(fn),
    afterSwitch = (fn) => queueMicrotask(fn)
) {
    let beforeSwitch = null;
    const positionBeforeSwitch = (tab) => {
        if (beforeSwitch === null) {
            beforeSwitch = new Map();
            for (const shown of tabsList()) {
                if (shown.visible()) {
                    beforeSwitch.set(shown, readPosition(shown, frameFor));
                }
            }
            afterSwitch(() => {
                beforeSwitch = null;
            });
        }
        return beforeSwitch.has(tab) ? beforeSwitch.get(tab) : readPosition(tab, frameFor);
    };

    const followed = new WeakSet();
    const follow = (tabs) => {
        for (const tab of tabs) {
            if (!followed.has(tab)) {
                followed.add(tab);
                keepScrollOf(tab, frameFor, later, positionBeforeSwitch);
            }
        }
    };
    follow(tabsList());
    tabsList.subscribe(follow);
}
