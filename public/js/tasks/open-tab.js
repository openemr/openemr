/**
 * Opens task pages' links to other OpenEMR pages (a result, the portal dashboard, the patient app
 * submissions) in a tab of the tabbed layout, as the menu does, rather than in a new browser tab.
 * Outside the tabbed layout the link opens as its markup says.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Opens a URL in the named tab of the tabbed layout and brings that tab forward.
 *
 * @param {string} url the page to open
 * @param {string} name the tab's name, as the menu names it (por for the portal dashboard, say)
 * @param {Window} win the page's window
 * @returns {boolean} whether it opened in a tab; false outside the tabbed layout
 */
export function openInTab(url, name, win) {
    const top = win.top;
    if (!top || typeof top.navigateTab !== 'function') {
        return false;
    }
    if (typeof top.restoreSession === 'function') {
        top.restoreSession();
    }
    top.navigateTab(url, name, () => {
        if (typeof top.activateTabByName === 'function') {
            top.activateTabByName(name, true);
        }
    });
    return true;
}

/**
 * Makes links marked data-task-tab="<tab name>" inside root open in that tab.
 *
 * @param {Element} root what holds the links, now and after it is redrawn
 * @param {Window} win the page's window
 */
export function wireTabLinks(root, win) {
    root.addEventListener('click', (event) => {
        const target = event.target;
        const link = target && typeof target.closest === 'function' ? target.closest('a[data-task-tab]') : null;
        if (link && openInTab(link.href, link.dataset.taskTab, win)) {
            event.preventDefault();
        }
    });
}
