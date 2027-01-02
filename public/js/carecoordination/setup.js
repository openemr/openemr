/**
 * Pages through the lists on the Care Coordination setup page, and sends the mapping the user built.
 *
 * Each pager names the class of its lists in a data-paged-lists attribute and holds one previous and one next link;
 * see setup/index.phtml.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const LISTS_PER_PAGE = 2;

function initPager(pager, doc) {
    const lists = [...doc.getElementsByClassName(pager.dataset.pagedLists)];
    if (lists.length <= LISTS_PER_PAGE) {
        pager.style.display = 'none';
        return;
    }

    const previous = pager.querySelector('a[rel="previous"]');
    const next = pager.querySelector('a[rel="next"]');
    const lastPage = Math.ceil(lists.length / LISTS_PER_PAGE) - 1;
    let currentPage = 0;

    const show = (page) => {
        currentPage = Math.min(Math.max(page, 0), lastPage);
        lists.forEach((list, index) => {
            list.style.display = Math.floor(index / LISTS_PER_PAGE) === currentPage ? '' : 'none';
        });
        previous.classList.toggle('disabled', currentPage === 0);
        next.classList.toggle('disabled', currentPage === lastPage);
    };

    previous.addEventListener('click', (event) => {
        event.preventDefault();
        show(currentPage - 1);
    });
    next.addEventListener('click', (event) => {
        event.preventDefault();
        show(currentPage + 1);
    });
    show(0);
}

/** Dropping an item below a section gives it the sub_ class of the component of the section. */
const isBelowSection = (item) => [...item.classList].some((name) => name.startsWith('sub_'));

/**
 * Reads the mapping from the list of C-CDA components, in the format SetupController::savedataAction() parses.
 *
 * Data attributes say what each item is: a component, a section of one, or a source (<type>|<name>) for a form, table,
 * field or folder.
 *
 * @param {Element} list
 * @returns {string}
 */
export function readMapping(list) {
    let mapping = '';
    // Only the items themselves: a table also holds a nested list of all its fields, which the user did not map.
    for (const item of list.children) {
        const { component, section, source } = item.dataset;
        if (component !== undefined) {
            mapping += `|***|${component}`;
        } else if (section !== undefined) {
            mapping += `|**|${section}`;
        } else if (source !== undefined && isBelowSection(item)) {
            mapping += `|*|${source}`;
        }
    }
    return mapping;
}

/**
 * @param {Document} [doc]
 */
export function initSetup(doc = document) {
    doc.querySelectorAll('[data-paged-lists]').forEach((pager) => initPager(pager, doc));

    const mapping = doc.getElementById('tosave');
    if (mapping === null) {
        return;
    }
    mapping.form.addEventListener('submit', () => {
        mapping.value = readMapping(doc.getElementById('sortabledrop'));
    });
    // The page renders Save disabled, because saving without this script would clear every mapping.
    mapping.form.elements.save.disabled = false;
}

if (typeof document !== 'undefined') {
    // A module script runs after the page is parsed.
    initSetup();
}
