/**
 * Opens the User / Groups page's user links in a dialog instead of the page.
 *
 * The page renders one row per user, and each row runs several queries, so on
 * a site with many users the links are on screen long before the page finishes
 * loading. A handler bound to each link on DOMContentLoaded misses every click
 * made before then, and the browser follows the link into the tab instead.
 * Listening on the document catches clicks from the moment this script runs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const DIALOG_LINK_SELECTOR = 'a.medium_modal';

/**
 * Open each dialog link's page in an iframe dialog when it is clicked.
 *
 * @param {Document} [doc]
 * @param {Window} [win] provides dlgopen()
 */
export function initUsergroupAdminDialogs(doc = document, win = window) {
    doc.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest(DIALOG_LINK_SELECTOR) : null;
        if (link === null) {
            return;
        }
        event.preventDefault();
        win.dlgopen('', '', 'modal-mlg', 450, '', '', {
            type: 'iframe',
            url: link.getAttribute('href'),
        });
    });
}

if (typeof document !== 'undefined') {
    initUsergroupAdminDialogs();
}
