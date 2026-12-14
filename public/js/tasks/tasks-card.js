/**
 * The patient dashboard's Tasks card (templates/patient/card/tasks.html.twig): its links open
 * the task list in the Tasks tab, as the menu item and the tab bar button do, rather than in
 * place of the dashboard; a task's link to a result, the portal dashboard or the app
 * submissions opens in that page's own tab.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { openInTab, wireTabLinks } from './open-tab.js';

/** The tabbed layout's name for the Tasks tab, as the menu item names it. */
export const TASKS_TAB = 'tsk';

/**
 * Opens a task list URL in the Tasks tab, or in this window outside the tabbed layout.
 *
 * @param {string} path the URL under the web root, such as /interface/main/tasks/tasks.php?pid=1
 * @param {string} webroot OpenEMR's web root
 * @param {Window} win the dashboard's window
 */
export function openTasksTab(path, webroot, win) {
    const url = webroot + path;
    if (!openInTab(url, TASKS_TAB, win)) {
        win.location.href = url;
    }
}

/**
 * Wires up the card's links.
 *
 * @param {Document} doc the dashboard
 * @param {Window} win its window
 */
export function initTasksCard(doc, win) {
    doc.querySelectorAll('[data-tasks-card]').forEach((card) => {
        const webroot = card.dataset.webroot || '';
        wireTabLinks(card, win);
        card.querySelectorAll('[data-task-open]').forEach((link) => {
            link.addEventListener('click', (event) => {
                event.preventDefault();
                openTasksTab(link.dataset.taskOpen, webroot, win);
            });
        });
    });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initTasksCard(document, window);
}
