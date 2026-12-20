/**
 * The Total Schedule's form (templates/calendar/schedule/total.html.twig). The rest of the page is
 * wired by daily-schedule.js.
 *
 * - A list with data-oe-toggle-select picks several without Ctrl or Shift: a click on a name adds
 *   it and keeps the others, and a click on a chosen name takes it away. The keyboard works as in
 *   any list.
 * - A menu with data-oe-range-menu puts the chosen option's data-from and data-to (Y-m-d) into the
 *   form's data-oe-range="from" and "to" boxes and shows that range.
 * - A data-oe-provider-picker holds a data-oe-provider-mode menu (all or selected), an arrow button
 *   (data-oe-provider-toggle) shown only for selected, and the list (data-oe-provider-list) the
 *   arrow opens and closes. Choosing Selected opens it (with no names chosen, when all were); a click elsewhere or
 *   Escape closes it. With
 *   All, the form sends no providers, which means every one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Lets a click on an option add or take it away, leaving the others as they are.
 *
 * @param {HTMLSelectElement} list a list that allows several choices
 */
export function toggleOnClick(list) {
    list.addEventListener('mousedown', (event) => {
        const option = event.target instanceof Element ? event.target.closest('option') : null;
        if (!option || option.disabled) {
            return;
        }
        // The browser would otherwise choose only this option.
        event.preventDefault();
        const top = list.scrollTop;
        option.selected = !option.selected;
        list.focus();
        list.scrollTop = top;
        list.dispatchEvent(new Event('change', { bubbles: true }));
    });
}

/**
 * Fills the form's dates from the range menu's choice and sends the form.
 *
 * @param {HTMLSelectElement} menu the range menu
 */
export function rangeMenu(menu) {
    menu.addEventListener('change', () => {
        const option = menu.selectedOptions[0];
        const form = menu.form;
        if (!option || !option.dataset.from || !option.dataset.to || !form) {
            return;
        }
        const from = form.querySelector('[data-oe-range="from"]');
        const to = form.querySelector('[data-oe-range="to"]');
        if (!from || !to) {
            return;
        }
        from.value = option.dataset.from;
        to.value = option.dataset.to;
        if (typeof form.requestSubmit === 'function') {
            form.requestSubmit();
        } else {
            form.submit();
        }
    });
}

/**
 * The All / Selected providers picker.
 *
 * @param {HTMLElement} picker the element holding the mode menu, arrow button and list
 */
export function providerPicker(picker) {
    const mode = picker.querySelector('select[data-oe-provider-mode]');
    const toggle = picker.querySelector('[data-oe-provider-toggle]');
    const panel = picker.querySelector('[data-oe-provider-list]');
    const list = panel ? panel.querySelector('select[multiple]') : null;
    if (!mode || !toggle || !panel || !list) {
        return;
    }
    const count = toggle.querySelector('[data-oe-provider-count]');
    const icon = toggle.querySelector('.fa');

    const open = (show) => {
        panel.hidden = !show;
        toggle.setAttribute('aria-expanded', show ? 'true' : 'false');
        if (icon) {
            icon.classList.toggle('fa-chevron-down', !show);
            icon.classList.toggle('fa-chevron-up', show);
        }
    };
    const showCount = () => {
        if (count) {
            count.textContent = String(list.selectedOptions.length);
        }
    };

    mode.addEventListener('change', () => {
        const selected = mode.value === 'selected';
        toggle.hidden = !selected;
        open(selected);
        if (!selected) {
            list.setCustomValidity('');
        }
        if (selected) {
            // Coming from All, every name is chosen: start from none so a click picks one.
            if (list.selectedOptions.length === list.options.length) {
                Array.from(list.options).forEach((option) => {
                    option.selected = false;
                });
                showCount();
            }
            list.focus();
        }
    });
    toggle.addEventListener('click', () => open(panel.hidden));
    list.addEventListener('change', () => {
        list.setCustomValidity('');
        showCount();
    });
    picker.ownerDocument.addEventListener('mousedown', (event) => {
        if (!panel.hidden && event.target instanceof Node && !picker.contains(event.target)) {
            open(false);
        }
    });
    picker.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && !panel.hidden) {
            open(false);
            toggle.focus();
        }
    });
    if (mode.form) {
        mode.form.addEventListener('submit', (event) => {
            // All sends no providers; the page then shows every one.
            if (mode.value === 'all') {
                list.setCustomValidity('');
                Array.from(list.options).forEach((option) => {
                    option.selected = false;
                });
            } else if (list.selectedOptions.length === 0) {
                // Selected with no one chosen would also send no providers, and be read as All.
                event.preventDefault();
                open(true);
                list.setCustomValidity(picker.dataset.textNoneSelected || '');
                list.reportValidity();
                list.focus();
            }
        });
    }
}

/**
 * Wires up the form.
 *
 * @param {Document} doc the Total Schedule page
 */
export function initTotalSchedule(doc) {
    doc.querySelectorAll('select[multiple][data-oe-toggle-select]').forEach((list) => toggleOnClick(list));
    doc.querySelectorAll('select[data-oe-range-menu]').forEach((menu) => rangeMenu(menu));
    doc.querySelectorAll('[data-oe-provider-picker]').forEach((picker) => providerPicker(picker));
}

if (typeof document !== 'undefined') {
    initTotalSchedule(document);
}
