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
 * The tab requests in flight, kept on the top window so every frame's copy of this module shares
 * them. requests holds the latest request for each tab, by name: an earlier one's callback, still
 * waiting for its page, is dropped once a newer request for the same tab is made. loading holds
 * the tabs sent to a page that hasn't loaded yet; such a tab still shows its old page, so it isn't
 * reused, and a newer request replaces the load in progress instead.
 *
 * @param {Window} top the tabbed layout's window
 * @returns {{requests: Map<string, number>, loading: Set<string>}}
 */
function tabRequests(top) {
    top.oeTaskTabRequests ??= { requests: new Map(), loading: new Set() };
    return top.oeTaskTabRequests;
}

/**
 * Opens a URL in the named tab of the tabbed layout and brings that tab forward.
 *
 * @param {string} url the page to open
 * @param {string} name the tab's name, as the menu names it (por for the portal dashboard, say)
 * @param {Window} win the page's window
 * @param {(reused: boolean) => void} [afterShown] called once the tab is forward: reused true when
 *   it already showed the page, false once the page it was sent to has loaded (or, for a tab just
 *   made, right away, before its page loads)
 * @param {boolean} [reuse] whether a tab already showing the page is brought forward as it is,
 *   for pages holding what the user is typing (portal mail, a denial note, a new task); otherwise
 *   it is reloaded, so a page such as a result shows what was filed since
 * @returns {boolean} whether it opened in a tab; false outside the tabbed layout
 */
export function openInTab(url, name, win, afterShown, reuse = false) {
    const top = win.top;
    if (!top || typeof top.navigateTab !== 'function') {
        return false;
    }
    const { requests, loading } = tabRequests(top);
    const request = (requests.get(name) ?? 0) + 1;
    requests.set(name, request);
    const latest = () => requests.get(name) === request;
    if (typeof top.restoreSession === 'function') {
        top.restoreSession();
    }
    // Already showing that page, where the user may be typing: bring the tab forward as it is.
    // Reloading it would drop what they have open there, such as a portal message.
    if (reuse && !loading.has(name) && showsPage(top, name, url, win) && typeof top.activateTabByName === 'function') {
        top.activateTabByName(name, true);
        if (afterShown) {
            afterShown(true);
        }
        return true;
    }
    loading.add(name);
    top.navigateTab(url, name, () => {
        // An earlier request's load listener also fires on a newer page's load: only the latest
        // request clears the load, brings the tab forward, and acts on it.
        if (!latest()) {
            return;
        }
        loading.delete(name);
        if (typeof top.activateTabByName === 'function') {
            top.activateTabByName(name, true);
        }
        if (afterShown) {
            afterShown(false);
        }
    });
    return true;
}

/**
 * Whether the named tab is open on the page a link goes to (the same address, apart from any #).
 *
 * @param {Window} top the tabbed layout's window
 * @param {string} name the tab's name
 * @param {string} url the link's address
 * @param {Window} win the page's window, to resolve a relative address
 * @returns {boolean} false when there's no such tab, or its page can't be read
 */
export function showsPage(top, name, url, win) {
    try {
        const frame = top.frames ? top.frames[name] : undefined;
        if (!frame || !frame.location || !frame.location.href) {
            return false;
        }
        const base = (win.location && win.location.href) || undefined;
        const wanted = new URL(url, base);
        const shown = new URL(frame.location.href, base);
        return shown.origin === wanted.origin && shown.pathname === wanted.pathname && shown.search === wanted.search;
    } catch (e) {
        // A page from another origin can't be read, and an address that won't parse isn't the same page.
        if (e instanceof TypeError || (e && e.name === 'SecurityError')) {
            return false;
        }
        throw e;
    }
}

/**
 * Whether a click is a plain one the page may take over: the main button, no Ctrl, Cmd, Shift or
 * Alt, and not already handled. A modified or middle click is left to the browser, which opens the
 * link in a new browser tab or window as the user asked.
 *
 * @param {MouseEvent} event the click
 * @returns {boolean}
 */
export function isPlainClick(event) {
    return !event.defaultPrevented
        && (event.button === undefined || event.button === 0)
        && !event.ctrlKey && !event.metaKey && !event.shiftKey && !event.altKey;
}

/**
 * Makes links marked data-task-tab="<tab name>" inside root open in that tab.
 *
 * @param {Element} root what holds the links, now and after it is redrawn
 * @param {Window} win the page's window
 */
export function wireTabLinks(root, win) {
    root.addEventListener('click', (event) => {
        if (!isPlainClick(event)) {
            return;
        }
        const target = event.target;
        const link = target && typeof target.closest === 'function' ? target.closest('a[data-task-tab]') : null;
        if (link && openInTab(link.href, link.dataset.taskTab, win, undefined, link.hasAttribute('data-task-reuse'))) {
            event.preventDefault();
        }
    });
}
