/**
 * Swallows the browser's reload shortcuts inside the OpenEMR window.
 *
 * Loaded on every page (config/config.yaml, autoload). Reloading the main
 * window (interface/main/tabs) closes every open patient's pages, including
 * unsaved work. A key press goes to whichever frame has focus, so each frame
 * of the main window cancels F5, Ctrl+F5, Ctrl+R / Cmd+R and Ctrl+Shift+R
 * itself. The reload button and menu cannot be blocked; for those the main
 * window always shows the browser's leave-page prompt.
 * See docs/multi-patient-tabs.md.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * @param {KeyboardEvent} event
 * @returns {boolean}
 */
export function isReloadShortcut(event) {
    if (event.key === 'F5') {
        return true;
    }
    return Boolean(event.ctrlKey || event.metaKey) && !event.altKey && (event.key === 'r' || event.key === 'R');
}

/**
 * Whether win is inside the main window: its top document names the window
 * (window-lock.js). Other pages (login, portal, a page opened on its own)
 * keep normal reload.
 *
 * @param {Window} win
 * @returns {boolean}
 */
export function inMainWindow(win) {
    try {
        return typeof win.top.oeWindowId === 'string';
    } catch (e) {
        // A top window from another origin: not ours.
        return false;
    }
}

/**
 * @param {Window} win
 */
export function guardReloads(win) {
    win.addEventListener('keydown', function (event) {
        if (isReloadShortcut(event) && inMainWindow(win)) {
            event.preventDefault();
            event.stopPropagation();
        }
    }, true);
}

if (typeof window !== 'undefined') {
    guardReloads(window);
}
