/**
 * Calendar Visit Lists, appointment editor: before a Visit List block with patients is
 * deleted or given another category, say how many patients are scheduled in it and that
 * they will stay on the schedule as timed appointments, and let the user cancel. Before a
 * Visit List block on a date that has passed is saved on another date, ask too: its patients
 * stay on that date (pcVisitListPastBlockConfirm()).
 *
 * The server sends, for an existing block with patients from today on (else nothing):
 * { categoryId, messages: { current, future, all }, deleteText }, where a repeat scope with
 * no such patients is left out of messages. A block that doesn't repeat uses "all".
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* exported pcVisitListBlockAsksLater, pcVisitListBlockConfirm, pcVisitListPastBlockConfirm */

function pcVisitListBlockHasPatients(config) {
    return !!(config && config.messages && Object.keys(config.messages).length > 0);
}

/**
 * Whether the delete button can skip its usual "are you sure": the block has patients, so
 * pcVisitListBlockConfirm() asks once the repeat scope is known.
 */
function pcVisitListBlockAsksLater(config) {
    return pcVisitListBlockHasPatients(config);
}

/**
 * Asks before the form is submitted, when the submit deletes the block or saves it with
 * another category and patients are in the scope it affects. Returns whether to go on. On cancel
 * the form is set back as it was before the save or delete was started.
 */
function pcVisitListBlockConfirm(config, form) {
    if (!pcVisitListBlockHasPatients(config)) {
        return true;
    }
    var fields = form.elements;
    var action = fields.form_action.value;
    if (action !== 'save' && action !== 'delete') {
        // A duplicate is a new event: the block and its patients stay as they are.
        return true;
    }
    var deleting = action === 'delete';
    if (!deleting && String(fields.form_category.value) === String(config.categoryId)) {
        return true;
    }

    var scope = fields.recurr_affect.value || 'all';
    var message = config.messages[scope];
    if (message === undefined) {
        // No patients on the dates this affects: a delete still asks as it always has.
        if (!deleting || window.confirm(config.deleteText)) {
            return true;
        }
    } else if (window.confirm(message)) {
        return true;
    }

    pcVisitListBlockCancel(fields);
    return false;
}

/**
 * Asks before a Visit List block on a date that has passed is saved on another date or with
 * other providers: the server sends, for such a block, { date (Y-m-d), providers (sorted
 * users.id strings), message }, else nothing. newDate is the form's date as Y-m-d. Returns
 * whether to go on; on cancel the form is set back as it was.
 */
function pcVisitListPastBlockConfirm(config, form, newDate) {
    if (!config || !config.date) {
        return true;
    }
    var fields = form.elements;
    var sameProviders = !Array.isArray(config.providers)
        || pcVisitListSelectedProviders(fields).join(',') === config.providers.slice().sort().join(',');
    if (fields.form_action.value !== 'save' || (newDate === config.date && sameProviders) || window.confirm(config.message)) {
        return true;
    }
    pcVisitListBlockCancel(fields);
    return false;
}

/**
 * The providers picked in the form (form_provider, or form_provider[] when several may be
 * picked), as sorted users.id strings.
 */
function pcVisitListSelectedProviders(fields) {
    var field = fields['form_provider[]'] || fields.form_provider;
    if (!field) {
        return [];
    }
    if (!field.options) {
        return field.value ? [String(field.value)] : [];
    }
    return Array.prototype.filter.call(field.options, function (option) {
        return option.selected;
    }).map(function (option) {
        return String(option.value);
    }).sort();
}

/**
 * Sets the form back as it was before the save or delete was started.
 */
function pcVisitListBlockCancel(fields) {
    fields.recurr_affect.value = '';
    fields.form_action.value = '';
    if (typeof window.EnableForm === 'function') {
        window.EnableForm();
    }
    if (typeof window.HideRecurrPopup === 'function') {
        window.HideRecurrPopup();
    }
    if (fields.form_save) {
        fields.form_save.disabled = false;
    }
}
