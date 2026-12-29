/**
 * Pick the rules of a clinical decision rules plan with select2.
 *
 * The container's data attributes carry the translated labels: `data-add-all`,
 * `data-remove-all` and `data-count-label`. Each option's `defaultSelected`
 * holds whether the saved plan has the rule, so the changes are the options
 * whose `selected` differs from it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * @typedef {{rule_id: string, rule_title: string, selected: string}} PlanRule
 */

/** @type {WeakMap<HTMLElement, object>} each container's most recent load */
const latestLoads = new WeakMap();

/**
 * Empty the container and start a load that replaces any earlier one.
 *
 * Responses can arrive out of order, so check the returned function before
 * using one: a late response would replace another plan's unsaved changes.
 *
 * @param {HTMLElement} container
 * @returns {() => boolean} whether this is still the container's latest load
 */
export function startLoad(container) {
    const load = {};
    latestLoads.set(container, load);
    container.replaceChildren();
    return () => latestLoads.get(container) === load;
}

/**
 * @param {Document} doc
 * @param {string} label
 * @param {() => void} onClick
 * @returns {HTMLButtonElement}
 */
function createButton(doc, label, onClick) {
    const button = doc.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-sm btn-secondary ml-2';
    button.textContent = label;
    button.addEventListener('click', onClick);
    return button;
}

/**
 * Replace the container's content with a picker for the given rules.
 *
 * @param {HTMLElement} container
 * @param {PlanRule[]} rules every rule; `selected` is 'true' for those in the plan
 * @param {Window} [win] provides jQuery and select2Translated()
 * @returns {void}
 */
export function mountRulePicker(container, rules, win = window) {
    const doc = container.ownerDocument;
    const select = doc.createElement('select');
    select.multiple = true;
    select.id = 'cdr_rules_select';
    for (const rule of rules) {
        const inPlan = rule.selected === 'true';
        const option = doc.createElement('option');
        option.value = rule.rule_id;
        option.textContent = rule.rule_title;
        option.defaultSelected = inPlan;
        option.selected = inPlan;
        select.append(option);
    }

    const count = doc.createElement('span');
    const showCount = () => {
        count.textContent = `${select.selectedOptions.length} ${container.dataset.countLabel}`;
    };
    const selectAll = (selected) => {
        for (const option of select.options) {
            option.selected = selected;
        }
        win.jQuery(select).trigger('change');
    };

    const toolbar = doc.createElement('div');
    toolbar.className = 'mb-2';
    toolbar.append(
        count,
        createButton(doc, container.dataset.addAll, () => selectAll(true)),
        createButton(doc, container.dataset.removeAll, () => selectAll(false)),
    );
    container.replaceChildren(toolbar, select);

    // select2 announces changes through jQuery, which native listeners miss.
    win.jQuery(select).on('change', showCount);
    showCount();
    win.select2Translated(select, win.getComputedStyle(container).direction || 'ltr', {
        closeOnSelect: false,
        // The theme floats the chosen rules; keep them inside the box.
        selectionCssClass: 'clearfix pb-1',
        theme: 'bootstrap4',
        width: '100%',
    });
}

/**
 * List the rules whose membership differs from the saved plan.
 *
 * @param {HTMLElement} container
 * @returns {{added: string[], removed: string[]}} rule IDs
 */
export function getRuleChanges(container) {
    const changed = Array.from(container.querySelectorAll('#cdr_rules_select option'))
        .filter((option) => option.selected !== option.defaultSelected);
    return {
        added: changed.filter((option) => option.selected).map((option) => option.value),
        removed: changed.filter((option) => !option.selected).map((option) => option.value),
    };
}

if (typeof window !== 'undefined') {
    // The plan page's classic script can't import a module.
    window.cdrRulePicker = { startLoad, mount: mountRulePicker, getChanges: getRuleChanges };
}
