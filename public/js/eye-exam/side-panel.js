/**
 * The eye exam form's sliding side panel. The stylesheet does the sliding.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const OPEN_CLASS = 'panel_side_open';

/**
 * @param {HTMLElement} panel
 * @param {HTMLElement} toggle Opens the panel, or closes it when it is open.
 * @param {HTMLElement} close
 */
export function wireSidePanel(panel, toggle, close) {
    toggle.addEventListener('click', (event) => {
        // The toggle is a link to the panel's anchor; don't jump there.
        event.preventDefault();
        panel.classList.toggle(OPEN_CLASS);
    });
    close.addEventListener('click', () => panel.classList.remove(OPEN_CLASS));
}
