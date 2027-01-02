/**
 * Keeps the first column of a wide table in view on a narrow window while the other columns scroll.
 *
 * The layout comes from zend_modules/public/css/responsive-tables.css, which hides the first column of a
 * table.responsive and styles the .pinned copy that this script puts beside it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** The same breakpoint as the stylesheet. */
const NARROW_WINDOW = '(max-width: 767px)';

function wrap(doc, element, className) {
    const wrapper = doc.createElement('div');
    wrapper.className = className;
    element.replaceWith(wrapper);
    wrapper.append(element);
    return wrapper;
}

function split(doc, table) {
    const pinned = table.cloneNode(true);
    pinned.classList.remove('responsive');
    for (const cell of pinned.querySelectorAll('td:not(:first-child), th:not(:first-child)')) {
        // A hidden copy of a checked patient would still be sent after the user clears the visible box.
        cell.replaceChildren();
        cell.style.display = 'none';
    }

    const scrollable = wrap(doc, table, 'scrollable');
    wrap(doc, scrollable, 'table-wrapper').append(pinned);
    wrap(doc, pinned, 'pinned');

    const pinnedRows = pinned.querySelectorAll('tr');
    const heights = [...table.querySelectorAll('tr')].map(
        (row) => Math.max(0, ...[...row.querySelectorAll('th, td')].map((cell) => cell.offsetHeight))
    );
    heights.forEach((height, index) => {
        pinnedRows[index].style.height = `${height}px`;
    });
}

function join(table) {
    table.closest('.table-wrapper').replaceWith(table);
}

/**
 * @param {Document} [doc]
 * @param {Window} [win]
 */
export function initResponsiveTables(doc = document, win = window) {
    const narrow = win.matchMedia(NARROW_WINDOW);
    const update = () => {
        for (const table of doc.querySelectorAll('table.responsive')) {
            const isSplit = table.parentElement.classList.contains('scrollable');
            if (narrow.matches && !isSplit) {
                split(doc, table);
            } else if (!narrow.matches && isSplit) {
                join(table);
            }
        }
    };

    narrow.addEventListener('change', update);
    // Row heights are final once the stylesheets and images are in.
    if (doc.readyState === 'complete') {
        update();
    } else {
        win.addEventListener('load', update, { once: true });
    }
}

initResponsiveTables();
