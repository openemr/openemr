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
    // A New task link opens the form and puts the cursor in it once the tab is forward (a hidden
    // tab can't take focus): in a Tasks tab already on the list, even after the user closed the
    // form; in one sent to the list, once it has loaded with its form open.
    // A form there whose patient was changed isn't this dashboard's: a fresh one is loaded instead.
    const newTask = /[?&]new=1(?:&|$)/.test(path);
    const afterShown = (reused) => {
        if (!showNewTaskForm(win) && reused) {
            win.top.navigateTab(url, TASKS_TAB, () => {
                if (typeof win.top.activateTabByName === 'function') {
                    win.top.activateTabByName(TASKS_TAB, true);
                }
            });
        }
    };
    // Only a New task link reuses the tab, for the form; the lists reload to show what changed.
    if (!openInTab(url, TASKS_TAB, win, newTask ? afterShown : undefined, newTask)) {
        win.location.href = url;
    }
}

/**
 * Opens the new task form in the Tasks tab and puts the cursor in it, through the task list's own
 * openNewTaskForm(); nothing when the tab isn't showing the task list (yet).
 *
 * @param {Window} win the dashboard's window
 * @returns {boolean} whether the form was opened for the patient its page was opened for
 */
export function showNewTaskForm(win) {
    try {
        const frame = win.top && win.top.frames ? win.top.frames[TASKS_TAB] : undefined;
        if (frame && typeof frame.openNewTaskForm === 'function') {
            return frame.openNewTaskForm() === true;
        }
    } catch (e) {
        // A tab still loading another origin's page can't be reached; the page it loads opens the form.
        if (e instanceof TypeError || (e && e.name === 'SecurityError')) {
            return false;
        }
        throw e;
    }
    return false;
}

/**
 * Shows or hides a task's details, as the Patient Flags card's arrows do: the button says whether
 * they're showing, and its arrow points the way they'll go. Not data-toggle="collapse": the
 * dashboard saves every collapse toggle as a card setting.
 *
 * @param {HTMLElement} card the card's list
 * @param {HTMLElement} button the arrow clicked
 */
export function toggleDetails(card, button) {
    const target = card.querySelector(button.getAttribute('data-task-toggle'));
    if (!target) {
        return;
    }
    const shown = !target.classList.toggle('d-none');
    button.setAttribute('aria-expanded', shown ? 'true' : 'false');
    const icon = button.querySelector('.fa');
    if (icon) {
        icon.classList.toggle('fa-chevron-down', !shown);
        icon.classList.toggle('fa-chevron-up', shown);
    }
}

/**
 * Wires up the card's links and arrows, in its header and its list.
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
        card.addEventListener('click', (event) => {
            const button = event.target.closest('[data-task-toggle]');
            if (button && card.contains(button)) {
                toggleDetails(card, button);
            }
        });
    });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initTasksCard(document, window);
}
