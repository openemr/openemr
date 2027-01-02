/**
 * Calendar hover box: details of an appointment, a Visit List patient or a Visit List block,
 * with buttons to edit the appointment and open the patient's chart. It replaces the plain-text
 * tooltip in the day, week and month views.
 *
 * Each element with a data-hover attribute (JSON that CalendarHoverCard builds) gets a box. It
 * opens when the pointer rests on the element, or at once when something in it gets keyboard
 * focus. It stays open while the pointer is over the box, so its buttons can be clicked. From
 * the keyboard, Tab moves into the box and out of it again; Escape closes it.
 *
 * The box is headed by the patient (or group): the icon before the name, and the name itself,
 * open the chart. A patient's single (non-repeating) appointment can be changed in the box:
 *   - its Date, Time, Provider, Facility and Category lines each open a list to pick from (a
 *     date picker for the date), which saves at once and comes back to the box;
 *   - Reschedule lists preset intervals (1 week, 2 weeks, 4 weeks, 2 months, each with the date
 *     it leads to) and Other date, which shows a date picker; a choice asks once before it
 *     moves the appointment;
 *   - the undo icon in the heading puts back the last change made in the box.
 * A list or picker takes the box's place, under a title and a back arrow, at the box's size and
 * where the box is, scrolling inside it. While one is open the box stays put: it closes on
 * Escape or a click elsewhere. After a change the calendar shows the
 * appointment where it now is (config.changed) without reloading the page.
 *
 * Values are set as text, never as HTML.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* exported pcHoverCardData, pcBuildHoverCard, pcBuildReschedule, pcBuildChoices, pcPlaceHoverCard, pcSetUpHoverCards */

// The order of a box's lines, by field key. A field with no label is shown as a note.
var PC_HOVER_FIELDS = [
    'visitList', 'order', 'stop', 'date', 'time', 'provider', 'facility', 'category', 'status',
    'room', 'reason', 'comment', 'followup', 'born', 'address', 'phoneCell', 'phoneHome', 'patients', 'repeats'
];

// The patient's own lines; a rule sets them apart from the appointment's lines above them.
var PC_HOVER_PATIENT_FIELDS = ['born', 'address', 'phoneCell', 'phoneHome'];

// The groups of lines a rule sets apart from the lines above them: the visit's state and notes
// under its when, where and what, then the patient's own lines.
var PC_HOVER_GROUPS = [['status', 'room', 'reason', 'comment', 'followup'], PC_HOVER_PATIENT_FIELDS];

// The lines a changeable appointment's box can change, besides the date. Each is picked from
// a list, except those in PC_HOVER_TYPED, which are typed in the line itself.
var PC_HOVER_CHANGEABLE = ['order', 'stop', 'time', 'provider', 'facility', 'category', 'status', 'reason', 'comment', 'followup'];

/**
 * Whether a refusal is the question asked before a Visit List block on a past date moves to
 * another date (past_block) or provider (past_block_provider): answered with sure, not anyway.
 */
function pcHoverAsksSure(reason) {
    return reason === 'past_block' || reason === 'past_block_provider';
}

// The typed lines, each with the longest text the box saves (ChangeField::maxLength()).
var PC_HOVER_TYPED = {comment: 1000, followup: 64, reason: 255};

// A typed line's text to edit: the comment without the :text: or :html: mark the calendar
// reads it by; the follow-up interval as stored, since it has no mark.
function pcHoverEditableText(field, stored) {
    var text = String(stored || '');
    return field === 'comment' ? text.replace(/^:(text|html):/, '') : text;
}

// A typed value as it is saved: one line, trimmed.
function pcHoverTypedValue(value) {
    return String(value || '').replace(/\s*[\r\n]+\s*/g, ' ').trim();
}

/**
 * The editor a typed line becomes, in its place: a text box and Save and Cancel. inline is
 * {field, draft, view: 'edit'|'saving'|'error', message}. The follow-up is a one-line box with
 * an arrow beside it that opens config.followupChoices (the Appointment Follow-ups list): a
 * choice fills the box, and any other text can still be typed. The reason is the field the
 * appointment dialog has (appointmentReasons.js), with config.reasonChoices to pick from;
 * choosing(open) is called when its list opens or closes.
 */
function pcBuildInlineEditor(detail, inline, label, config, choosing) {
    var doc = detail.ownerDocument;
    var text = config.text || {};
    var input;
    var choices = [];
    if (inline.field === 'reason') {
        var reasons = doc.createElement('div');
        reasons.className = 'pc-hover-reasons';
        detail.appendChild(reasons);
        reasons.pcReasons = setUpAppointmentReasons(reasons, {
            value: inline.draft,
            choices: config.reasonChoices,
            maxLength: PC_HOVER_TYPED.reason,
            label: label,
            disabled: inline.view === 'saving',
            text: config.reasonText,
            onMenu: choosing,
            onEnter: function () {
                save.click();
            }
        });
        input = reasons.querySelector('.appt-reasons-input');
    } else if (inline.field === 'comment') {
        input = doc.createElement('textarea');
        input.rows = 2;
    } else {
        input = doc.createElement('input');
        input.type = 'text';
        choices = Array.isArray(config.followupChoices) ? config.followupChoices : [];
    }
    if (inline.field !== 'reason') {
        input.className = 'pc-hover-inline-input';
        input.maxLength = PC_HOVER_TYPED[inline.field];
        input.value = inline.draft;
        input.setAttribute('aria-label', label);
        input.disabled = inline.view === 'saving';
    }
    input.setAttribute('data-inline-field', inline.field);
    if (choices.length) {
        var combo = doc.createElement('div');
        combo.className = 'pc-hover-combo';
        combo.appendChild(input);
        var toggle = pcHoverIconButton(doc, 'choices-toggle', text.chooseFollowup || 'Choose a follow-up', 'caret-down');
        toggle.className = 'pc-hover-combo-toggle';
        toggle.setAttribute('aria-haspopup', 'true');
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-controls', 'pc_hover_followup_choices');
        toggle.disabled = input.disabled;
        combo.appendChild(toggle);
        detail.appendChild(combo);
        var menu = doc.createElement('div');
        menu.className = 'pc-hover-combo-menu';
        menu.id = 'pc_hover_followup_choices';
        menu.hidden = true;
        choices.forEach(function (choice) {
            var item = pcHoverButton(doc, 'choice', String(choice), 'pc-hover-combo-item', '');
            item.setAttribute('data-value', String(choice));
            menu.appendChild(item);
        });
        detail.appendChild(menu);
    } else if (inline.field !== 'reason') {
        detail.appendChild(input);
    }
    if (inline.view === 'error') {
        // The reason is read with the text box, which is marked as refused.
        pcHoverMessage(detail, inline.message, 'pc-hover-error');
        var message = detail.lastChild;
        message.id = 'pc_hover_inline_error';
        message.setAttribute('role', 'alert');
        input.setAttribute('aria-describedby', message.id);
        input.setAttribute('aria-invalid', 'true');
    }
    var buttons = doc.createElement('div');
    buttons.className = 'pc-hover-inline-actions';
    var save = pcHoverButton(doc, 'inline-save', inline.view === 'saving' ? (text.saving || 'Saving...') : (text.save || 'Save'), 'pc-hover-btn pc-hover-btn-primary pc-hover-btn-small', 'check');
    save.disabled = inline.view === 'saving';
    var cancel = pcHoverButton(doc, 'inline-cancel', text.cancel || 'Cancel', 'pc-hover-btn pc-hover-btn-secondary pc-hover-btn-small', '');
    cancel.disabled = inline.view === 'saving';
    buttons.appendChild(save);
    buttons.appendChild(cancel);
    detail.appendChild(buttons);
}

// Empties the box, letting go of a reason editor in it first.
function pcHoverEmpty(card) {
    var reasons = card.querySelector('.pc-hover-reasons');
    if (reasons) {
        reasons.pcReasons.destroy();
    }
    card.textContent = '';
}

// The card data of an element, or null when it has none that can be read.
function pcHoverCardData(element) {
    var raw = element.getAttribute('data-hover');
    if (!raw) {
        return null;
    }
    try {
        var data = JSON.parse(raw);
        return data && typeof data === 'object' && typeof data.heading === 'string' ? data : null;
    } catch {
        return null;
    }
}

// The appointment a card can change, or 0.
function pcHoverCardEventId(data) {
    return data && data.reschedule && data.reschedule.eid > 0 ? data.reschedule.eid : 0;
}

// Whether the box can change this line of the card (date, or one of PC_HOVER_CHANGEABLE).
function pcHoverCardChangeable(data, key, config) {
    if (key === 'date') {
        return !!(data.reschedule && config.reschedule);
    }
    if (PC_HOVER_CHANGEABLE.indexOf(key) === -1 || !data.change || typeof data.change[key] !== 'string'
        || !config.change || !config.options) {
        return false;
    }
    return key !== 'time' || data.change.time !== '';
}

function pcHoverIcon(doc, name) {
    var icon = doc.createElement('i');
    icon.className = 'fa fa-' + name;
    icon.setAttribute('aria-hidden', 'true');
    return icon;
}

// A button of the box: data-pc-hover-action names what it does.
function pcHoverButton(doc, action, label, className, iconName) {
    var button = doc.createElement('button');
    button.type = 'button';
    button.className = className;
    button.setAttribute('data-pc-hover-action', action);
    if (iconName) {
        button.appendChild(pcHoverIcon(doc, iconName));
    }
    if (label) {
        var span = doc.createElement('span');
        span.textContent = label;
        button.appendChild(span);
    }
    return button;
}

// An icon-only button, named for screen readers and the pointer.
function pcHoverIconButton(doc, action, label, iconName) {
    var button = pcHoverButton(doc, action, '', 'pc-hover-icon', iconName);
    button.setAttribute('aria-label', label);
    button.title = label;
    return button;
}

/**
 * Fills the box with one card: a heading (with the chart icon and, when state.canUndo, the
 * undo icon), the card's fields as a list of labels and values (the changeable ones as
 * buttons; state.inline's line as its editor), and the buttons the card's kind allows:
 * Reschedule on the left, Edit Appointment (Edit Block on a Visit List block) on the right.
 */
function pcBuildHoverCard(card, data, config, state) {
    var doc = card.ownerDocument;
    var labels = config.labels || {};
    var text = config.text || {};
    var fields = data.fields || {};

    pcHoverEmpty(card);
    card.setAttribute('aria-label', data.heading || text.details || '');

    var header = doc.createElement('div');
    header.className = 'pc-hover-header';
    var opens = null;
    if (data.kind === 'patient' && data.pid > 0) {
        opens = {action: 'patient', label: text.openPatient || 'Open patient', icon: 'circle-user'};
    } else if (data.kind === 'group' && data.gid > 0) {
        opens = {action: 'group', label: text.openGroup || 'Open group', icon: 'users'};
    }
    var heading;
    if (opens) {
        header.appendChild(pcHoverIconButton(doc, opens.action, opens.label, opens.icon));
        heading = doc.createElement('button');
        heading.type = 'button';
        heading.className = 'pc-hover-heading pc-hover-heading-link';
        heading.setAttribute('data-pc-hover-action', opens.action);
        heading.title = opens.label;
    } else {
        heading = doc.createElement('div');
        heading.className = 'pc-hover-heading';
    }
    heading.textContent = data.heading || '';
    header.appendChild(heading);
    if (state && state.canUndo) {
        // A move cleared the status, which an undo doesn't put back: the button says so.
        var undoLabel = state.undoClearsStatus
            ? text.undoMove || 'Undo the move (the status is not put back)'
            : text.undo || 'Undo last change';
        header.appendChild(pcHoverIconButton(doc, 'undo', undoLabel, 'rotate-left'));
    }
    card.appendChild(header);

    var list = doc.createElement('dl');
    list.className = 'pc-hover-fields';
    var divided = [];
    PC_HOVER_FIELDS.forEach(function (key) {
        var value = fields[key];
        var changeable = !!labels[key] && pcHoverCardChangeable(data, key, config);
        if ((typeof value !== 'string' || value === '') && !changeable) {
            return;
        }
        if (!labels[key]) {
            var note = doc.createElement('div');
            note.className = 'pc-hover-note';
            note.textContent = value;
            list.appendChild(note);
            return;
        }
        var row = doc.createElement('div');
        row.className = 'pc-hover-field pc-hover-' + key;
        // The first line shown of a group is ruled off, unless nothing is above it.
        var group = PC_HOVER_GROUPS.find(function (fieldsOfGroup) {
            return fieldsOfGroup.indexOf(key) !== -1;
        });
        if (group && divided.indexOf(group) === -1) {
            divided.push(group);
            if (list.children.length) {
                row.classList.add('pc-hover-divider');
            }
        }
        var term = doc.createElement('dt');
        term.textContent = labels[key];
        var detail = doc.createElement('dd');
        if (changeable && state && state.inline && state.inline.field === key) {
            row.classList.add('pc-hover-editing');
            pcBuildInlineEditor(detail, state.inline, labels[key], config, state.choosing);
        } else if (changeable) {
            row.classList.add('pc-hover-changeable');
            var change = pcHoverButton(doc, 'change', value || '—', 'pc-hover-value', '');
            change.setAttribute('data-field', key);
            change.setAttribute('aria-label', (text.changeLine || 'Change %s').replace('%s', labels[key]) + ': ' + (value || ''));
            change.appendChild(pcHoverIcon(doc, 'pen'));
            detail.appendChild(change);
        } else {
            detail.textContent = value;
        }
        row.appendChild(term);
        row.appendChild(detail);
        list.appendChild(row);
    });
    card.appendChild(list);

    var actions = doc.createElement('div');
    actions.className = 'pc-hover-actions';
    // A Visit List block moves by its Date line; the Reschedule presets are for appointments.
    if (data.reschedule && config.reschedule && data.kind !== 'block') {
        actions.appendChild(pcHoverButton(doc, 'reschedule', text.reschedule || 'Reschedule', 'pc-hover-btn pc-hover-btn-primary', 'calendar-days'));
    }
    // Edit sits at the right, after Reschedule; a block's Edit Block, alone, starts at the left
    // like the lines above it.
    var editLabel = data.kind === 'block' ? (text.editBlock || 'Edit Block') : (text.edit || 'Edit Appointment');
    var editClass = 'pc-hover-btn pc-hover-btn-secondary' + (data.kind === 'block' ? '' : ' pc-hover-btn-end');
    actions.appendChild(pcHoverButton(doc, 'edit', editLabel, editClass, 'pen-to-square'));
    card.appendChild(actions);

    // While a line is being typed, the box's other buttons wait: each would drop what was typed.
    if (state && state.inline) {
        card.querySelectorAll('[data-pc-hover-action]').forEach(function (button) {
            if (!button.closest('.pc-hover-editing')) {
                button.disabled = true;
            }
        });
    }
}

// The back arrow and title above what takes the box's place.
function pcHoverPanelHeader(doc, title, config) {
    var text = config.text || {};
    var header = doc.createElement('div');
    header.className = 'pc-hover-header pc-hover-panel-header';
    header.appendChild(pcHoverIconButton(doc, 'back', text.back || 'Back', 'chevron-left'));
    var heading = doc.createElement('div');
    heading.className = 'pc-hover-panel-title';
    heading.textContent = title;
    header.appendChild(heading);
    return header;
}

/**
 * Puts a list or picker in the box's place: a back arrow and a title above it. Returns the
 * element to fill.
 */
function pcBuildHoverPanel(card, title, config) {
    var doc = card.ownerDocument;
    pcHoverEmpty(card);
    card.setAttribute('aria-label', title);
    card.appendChild(pcHoverPanelHeader(doc, title, config));

    var body = doc.createElement('div');
    body.className = 'pc-hover-panel';
    card.appendChild(body);
    return body;
}

function pcHoverMessage(panel, message, className) {
    var line = panel.ownerDocument.createElement('div');
    line.className = className;
    line.textContent = message;
    panel.appendChild(line);
    return line;
}

/**
 * A date picker (config.datePicker, else the browser's date field), opened on the month of
 * from (Y-m-d). onPick(date, dateText) is called when a date is picked.
 */
function pcBuildDatePicker(panel, from, config, onPick) {
    var doc = panel.ownerDocument;
    var text = config.text || {};
    var holder = doc.createElement('div');
    holder.className = 'pc-hover-picker';
    panel.appendChild(holder);
    if (config.datePicker) {
        config.datePicker(holder, onPick, from);
        return;
    }
    var input = doc.createElement('input');
    input.type = 'date';
    input.className = 'form-control form-control-sm';
    input.setAttribute('aria-label', text.pickDate || 'Pick a date');
    input.value = from;
    input.addEventListener('change', function () {
        if (/^\d{4}-\d{2}-\d{2}$/.test(input.value)) {
            onPick(input.value, input.value);
        }
    });
    holder.appendChild(input);
}

/**
 * Why a save was refused; when the calendar warned (a holiday, the provider not available) and
 * the change may be made anyway, with a button that makes it (step.anyway).
 */
function pcHoverRefusal(panel, step, text) {
    // Read out when it appears: focus stays on Back or the anyway button, not on the message.
    pcHoverMessage(panel, step.message, 'pc-hover-error').setAttribute('role', 'alert');
    if (typeof step.anyway !== 'function') {
        return;
    }
    var row = panel.ownerDocument.createElement('div');
    row.className = 'pc-hover-panel-actions';
    row.appendChild(pcHoverButton(panel.ownerDocument, 'anyway', text.anyway || 'Save anyway', 'pc-hover-btn pc-hover-btn-primary', 'check'));
    panel.appendChild(row);
}

/**
 * Fills the reschedule panel for one step:
 *   {view: 'menu'}: the preset dates and Other date;
 *   {view: 'picker'}: a date picker, opened on the appointment's month;
 *   {view: 'confirm', date, dateText}: "Move to ...?" with Move;
 *   {view: 'saving', ...}: the same, while the move is saved;
 *   {view: 'error', message, anyway}: why it didn't move (see pcHoverRefusal).
 * onPick(date, dateText) is called when a date is picked.
 */
function pcBuildReschedule(panel, offer, step, config, onPick) {
    var doc = panel.ownerDocument;
    var text = config.text || {};
    panel.textContent = '';

    if (step.view === 'menu') {
        var menu = doc.createElement('div');
        menu.className = 'pc-hover-menu';
        menu.setAttribute('role', 'group');
        menu.setAttribute('aria-label', text.rescheduleTitle || 'Reschedule Appointment');
        (offer.options || []).forEach(function (option) {
            var button = pcHoverButton(doc, 'rs-option', option.label, 'pc-hover-choice', '');
            button.setAttribute('data-date', option.date);
            button.setAttribute('data-date-text', option.dateText);
            var date = doc.createElement('span');
            date.className = 'pc-hover-choice-detail';
            date.textContent = option.dateText;
            button.appendChild(date);
            menu.appendChild(button);
        });
        menu.appendChild(pcHoverButton(doc, 'rs-other', text.rescheduleOther || 'Other date', 'pc-hover-choice', 'calendar-days'));
        panel.appendChild(menu);
        return;
    }

    if (step.view === 'picker') {
        pcBuildDatePicker(panel, offer.from, config, onPick);
        return;
    }

    if (step.view === 'error') {
        pcHoverRefusal(panel, step, text);
        return;
    }

    // confirm or saving
    var question = (text.moveTo || 'Move to %s?').replace('%s', step.dateText);
    pcHoverMessage(panel, step.view === 'saving' ? (text.moving || 'Moving...') : question, 'pc-hover-question');
    var row = doc.createElement('div');
    row.className = 'pc-hover-panel-actions';
    var move = pcHoverButton(doc, 'rs-move', text.move || 'Move', 'pc-hover-btn pc-hover-btn-primary', 'check');
    move.disabled = step.view === 'saving';
    row.appendChild(move);
    panel.appendChild(row);
}

/**
 * Fills a line's panel for one step:
 *   {view: 'loading'} while its choices are fetched;
 *   {view: 'list', options: [{value, label, text}], current}: the choices, the current one
 *     checked, with a search box when there are more than 10;
 *   {view: 'saving'} while a choice is saved;
 *   {view: 'error', message, anyway}: why it didn't change (see pcHoverRefusal).
 * onPick(option) is called with the option picked.
 */
function pcBuildChoices(panel, step, config, onPick) {
    var doc = panel.ownerDocument;
    var text = config.text || {};
    panel.textContent = '';

    if (step.view === 'loading' || step.view === 'saving') {
        pcHoverMessage(panel, step.view === 'saving' ? (text.saving || 'Saving...') : (text.loading || 'Loading...'), 'pc-hover-question');
        return;
    }
    if (step.view === 'error') {
        pcHoverRefusal(panel, step, text);
        return;
    }

    var options = step.options || [];
    var menu = doc.createElement('div');
    menu.className = 'pc-hover-menu pc-hover-choices';
    menu.setAttribute('role', 'group');
    var none = doc.createElement('div');
    none.className = 'pc-hover-none';
    none.textContent = text.noMatch || 'No matches';
    none.hidden = true;

    var buttons = options.map(function (option) {
        var current = option.value === step.current;
        var button = pcHoverButton(doc, 'pick', option.label, 'pc-hover-choice' + (current ? ' pc-hover-current' : ''), current ? 'check' : '');
        button.setAttribute('data-value', option.value);
        button.setAttribute('aria-pressed', current ? 'true' : 'false');
        button.addEventListener('click', function () {
            if (!current) {
                onPick(option);
            }
        });
        menu.appendChild(button);
        return button;
    });

    if (options.length > 10) {
        var search = doc.createElement('input');
        search.type = 'search';
        search.className = 'form-control form-control-sm pc-hover-search';
        search.setAttribute('aria-label', text.search || 'Search');
        search.placeholder = text.search || 'Search';
        search.addEventListener('input', function () {
            var needle = search.value.trim().toLowerCase();
            var shown = 0;
            options.forEach(function (option, i) {
                var match = needle === '' || option.label.toLowerCase().indexOf(needle) !== -1;
                buttons[i].hidden = !match;
                shown += match ? 1 : 0;
            });
            none.hidden = shown > 0;
        });
        search.addEventListener('keydown', function (e) {
            if (e.key === 'Enter' && !e.isComposing) {
                e.preventDefault();
                var first = buttons.filter(function (b) { return !b.hidden; })[0];
                if (first) {
                    first.click();
                }
            }
        });
        panel.appendChild(search);
    }
    panel.appendChild(menu);
    panel.appendChild(none);
}

/**
 * Places the box (position: fixed) beside its element: to the right, or to the left when
 * there is no room on the right, so it doesn't cover the rows below (the rest of a Visit
 * List). Level with the pointer (y), or the element's top when it opened from the keyboard.
 * An element too wide for either side gets the box below the pointer (or element) instead,
 * or above when there is no room below. The box is kept inside the window.
 *
 * rect: the element's getBoundingClientRect(); pointer: {x, y} or null.
 */
function pcPlaceHoverCard(card, rect, pointer) {
    var view = card.ownerDocument.defaultView;
    var margin = 8;
    var gap = 8;
    var width = card.offsetWidth;
    var height = card.offsetHeight;
    var left;
    var top;
    if (rect.right + gap + width <= view.innerWidth - margin) {
        left = rect.right + gap;
        top = (pointer ? pointer.y : rect.top) - 16;
    } else if (rect.left - gap - width >= margin) {
        left = rect.left - gap - width;
        top = (pointer ? pointer.y : rect.top) - 16;
    } else {
        left = pointer ? pointer.x + 12 : rect.left;
        var below = pointer ? pointer.y + 16 : rect.bottom + 4;
        var above = (pointer ? pointer.y - 8 : rect.top - 4) - height;
        top = below + height > view.innerHeight - margin ? above : below;
    }
    left = Math.min(left, view.innerWidth - width - margin);
    top = Math.min(top, view.innerHeight - height - margin);
    card.style.left = Math.max(margin, left) + 'px';
    card.style.top = Math.max(margin, top) + 'px';
}

/**
 * Sets up the boxes of every data-hover element under root.
 *
 * config: {
 *   labels: field labels by key (see PC_HOVER_FIELDS); a field with none is a note,
 *   text: {edit, editBlock, openPatient, openGroup, details, reschedule, rescheduleTitle, rescheduleOther,
 *          pickDate, moveTo, move, moving, back, undo, changeLine, changeTitle, loading, saving,
 *          search, noMatch, anyway, failed: {reason: message, ...}, failedOther},
 *   edit(element), openPatient(pid), openGroup(gid): what the buttons do,
 *   reschedule({eid, from, to, anyway, sure}): saves a move; returns a promise of {saved, reason,
 *     confirm}; confirm true offers to save anyway, which calls it again with anyway true, or
 *     with sure true when the reason is past_block. Without it
 *     there is no Reschedule button and the date can't be changed,
 *   options({eid, field}): a promise of a line's choices, {current, options: [{value, label,
 *     text}]}, or {saved: false, reason},
 *   change({eid, field, expect, value, anyway, sure}): saves a line; a promise of {saved, reason,
 *     confirm}, as reschedule (sure answers past_block_provider). Without
 *     options and change, the lines other than the date can't be changed,
 *   changed(): after a change, shows the calendar as it now is; may return a promise that
 *     settles once it does,
 *   datePicker(container, onPick(date, dateText), from): puts a date picker in the container,
 *     opened on the month of from (Y-m-d),
 *   delay: ms the pointer rests before the box opens (default 300); a tap opens it at once,
 *   hideDelay: ms before it closes once the pointer leaves (default 200)
 * }
 * Returns {show(element, pointer), hide(), adopt(root), card}: hide leaves a box with a line
 * being changed open; adopt sets up elements put in the page later (the calendar redrawn in
 * place).
 */
function pcSetUpHoverCards(root, config) {
    var doc = root.ownerDocument || root;
    var view = doc.defaultView;
    var delay = config.delay === undefined ? 300 : config.delay;
    var hideDelay = config.hideDelay === undefined ? 200 : config.hideDelay;
    var text = config.text || {};
    var labels = config.labels || {};

    // The plain tooltips would show beside the box. The + button keeps its own. An event with
    // nothing focusable in it (no patient link) becomes focusable itself, so the keyboard can
    // reach every box; Enter on it edits it, as a double click does.
    var adopt = function (within) {
        within.querySelectorAll('[data-hover]').forEach(function (element) {
            if (!element.matches('a[href], button, [tabindex]') && !element.querySelector('a[href], button, [tabindex]')) {
                element.setAttribute('tabindex', '0');
            }
            [element].concat(Array.prototype.slice.call(element.querySelectorAll('[title]'))).forEach(function (titled) {
                if (!titled.classList.contains('visit-list-add')) {
                    titled.removeAttribute('title');
                }
            });
        });
    };
    adopt(root);

    var card = doc.createElement('div');
    card.className = 'pc-hover-card';
    card.id = 'pc_hover_card';
    card.setAttribute('role', 'dialog');
    card.hidden = true;
    doc.body.appendChild(card);

    var current = null;     // the element whose box is open
    var shown = null;       // its card data, with the changes made in the box since it opened
    var opener = null;      // what had focus when the box opened from the keyboard
    var quiet = null;       // focus going back to this element doesn't open its box again
    var showTimer = null;
    var hideTimer = null;
    var panel = null;       // the list or picker in the box's place: {kind, field, step}; the box stays put
    var openedAt = null;    // where the pointer was when the box opened, to place it again
    var generation = 0;     // counts each box opened or closed; a save answers only its own box
    var lastChange = null;  // {eid, pid, field, before: {value, text}, after: {value, text}}: what undo puts back
    var lockedHeight = 0;   // the box's height when a list took its place; the list keeps it
    var byPointer = false;  // the box was last used with the pointer, not the keyboard
    var pointerIn = false;  // the pointer is on the box or its element
    var touch = false;      // the last pointer used was a finger or a pen, which has no hover
    var tap = null;         // a finger down on an element with a box: {element, x, y, id}
    var anchor = null;      // where the box's element was in the window, to scroll with it
    var moving = null;      // the header pressed to move the box: {x, y, left, top, id, on}
    var pinned = false;     // the user moved the box: it stays when the pointer leaves it
    var dropped = false;    // a move just ended: its click isn't a click on the header
    var swallow = null;     // the element a tap just opened the box of: its click is held back

    var clearTimers = function () {
        view.clearTimeout(showTimer);
        view.clearTimeout(hideTimer);
        showTimer = null;
        hideTimer = null;
    };

    // Closes the box. A box waiting to open for another element still opens.
    var hide = function () {
        view.clearTimeout(hideTimer);
        hideTimer = null;
        if (opener) {
            opener.removeAttribute('aria-describedby');
        }
        if (card.contains(doc.activeElement)) {
            doc.activeElement.blur(); // a hidden box keeps no focus
        }
        card.hidden = true;
        releaseSize();
        current = null;
        shown = null;
        opener = null;
        panel = null;
        pinned = false;
        moving = null;
        card.classList.remove('pc-hover-moving');
        generation += 1;
    };

    // Places the open box by its element. A box whose element left the page (the calendar was
    // redrawn) stays where it is.
    function place() {
        if (current && !card.hidden && current.isConnected) {
            pcPlaceHoverCard(card, current.getBoundingClientRect(), openedAt);
        }
    }

    // Notes where the box's element is in the window.
    var setAnchor = function () {
        anchor = current && current.isConnected ? current.getBoundingClientRect() : null;
    };

    // Moves the box as far as its element went, so it scrolls with the calendar. Scrolling
    // something else (the provider list) doesn't move the element, so nor the box.
    var followPage = function () {
        var before = anchor;
        setAnchor();
        if (before && anchor && !(moving && moving.on)) {
            card.style.top = (parseFloat(card.style.top) || 0) + anchor.top - before.top + 'px';
            card.style.left = (parseFloat(card.style.left) || 0) + anchor.left - before.left + 'px';
        }
    };

    // Moves the box only as far as it takes to keep it in the window, after its size changed.
    var keepOnScreen = function () {
        var margin = 8;
        var top = parseFloat(card.style.top) || margin;
        var left = parseFloat(card.style.left) || margin;
        card.style.top = Math.max(margin, Math.min(top, view.innerHeight - card.offsetHeight - margin)) + 'px';
        card.style.left = Math.max(margin, Math.min(left, view.innerWidth - card.offsetWidth - margin)) + 'px';
    };

    // A list takes the box's place at the box's size, so the box doesn't move or change size;
    // the list scrolls inside it. A date picker, taller than most boxes, may make it taller.
    var holdSize = function (growable) {
        if (!lockedHeight) {
            lockedHeight = Math.max(card.offsetHeight, 192);
            card.style.width = Math.max(card.offsetWidth, 272) + 'px';
        }
        card.classList.add('pc-hover-holding');
        card.style.height = growable ? '' : lockedHeight + 'px';
        card.style.minHeight = growable ? lockedHeight + 'px' : '';
    };

    var releaseSize = function () {
        lockedHeight = 0;
        card.classList.remove('pc-hover-holding', 'pc-hover-choosing');
        card.style.width = '';
        card.style.height = '';
        card.style.minHeight = '';
    };

    // The title of a list or picker that changes a line.
    var changeTitle = function (field) {
        return (text.changeTitle || 'Change %s').replace('%s', labels[field] || field);
    };

    // Scrolls a box held at its size to the line being changed.
    var showEditor = function () {
        var row = card.querySelector('.pc-hover-editing');
        if (row && row.scrollIntoView) {
            row.scrollIntoView({block: 'nearest'});
        }
    };

    // The reason's list takes the whole box, as the date picker does, with the reasons above it
    // and Save and Cancel below. Only the style changes, so what was typed stays.
    var choosing = function (open) {
        card.classList.toggle('pc-hover-choosing', open);
        if (open) {
            card.insertBefore(pcHoverPanelHeader(doc, changeTitle('reason'), config), card.firstChild);
        } else {
            card.removeChild(card.querySelector('.pc-hover-panel-header'));
            showEditor();
        }
    };

    // Closes the reason's list; false when it isn't open.
    var closeReasonList = function () {
        if (!card.classList.contains('pc-hover-choosing')) {
            return false;
        }
        card.querySelector('.pc-hover-reasons').pcReasons.close();
        return true;
    };

    var renderCard = function () {
        pcBuildHoverCard(card, shown, config, {
            canUndo: !!lastChange && lastChange.eid === pcHoverCardEventId(shown),
            undoClearsStatus: !!lastChange && lastChange.clearsStatus === true,
            inline: panel && panel.kind === 'inline' ? panel : null,
            choosing: choosing
        });
    };

    var show = function (element, at, focused) {
        var data = pcHoverCardData(element);
        if (!data) {
            return;
        }
        clearTimers();
        if (opener && opener !== focused) {
            opener.removeAttribute('aria-describedby');
        }
        current = element;
        shown = data;
        panel = null;
        opener = focused || null;
        byPointer = !focused;
        pointerIn = !focused;
        openedAt = at;
        pinned = false;
        moving = null;
        setAnchor();
        generation += 1;
        releaseSize();
        renderCard();
        card.hidden = false;
        place();
        if (opener) {
            opener.setAttribute('aria-describedby', card.id);
        }
    };

    // Closes the box and cancels one waiting to open.
    var close = function () {
        clearTimers();
        hide();
    };

    // Closes the box for something done outside it (a click, a scroll, focus elsewhere, a
    // drag). A box with a line being changed stays, so what was typed isn't lost: only its own
    // buttons and keys end the change.
    var closeFromOutside = function () {
        if (!panel) {
            close();
        }
    };

    // True while keyboard focus is in the box or on the element that opened it, and the box is
    // being used from the keyboard: focus left in the box by a click (on a line, after a save)
    // doesn't keep it open once the pointer leaves.
    var holdsFocus = function () {
        var active = doc.activeElement;
        if (!active || (byPointer && card.contains(active))) {
            return false;
        }
        return card.contains(active) || (opener !== null && active === opener);
    };

    // Closes the box a moment after the pointer leaves, unless it holds keyboard focus by then.
    var hideSoon = function () {
        view.clearTimeout(showTimer);
        showTimer = null;
        if (current && !hideTimer && !panel && !pinned) {
            hideTimer = view.setTimeout(function () {
                hideTimer = null;
                if (!holdsFocus()) {
                    hide();
                }
            }, hideDelay);
        }
    };

    // Moves focus back to the element that opened the box without opening it again.
    var focusQuietly = function (element) {
        quiet = element;
        element.focus();
        quiet = null;
    };

    var hoverTarget = function (node) {
        var element = node && node.closest ? node.closest('[data-hover]') : null;
        return element && root.contains(element) ? element : null;
    };

    root.addEventListener('mouseover', function (e) {
        // A tap's mouse events: the tap itself opens the box (see the touch handlers below).
        if (touch || card.contains(e.target)) {
            return;
        }
        var element = hoverTarget(e.target);
        if (!element || e.buttons) {
            return;
        }
        if (element === current) {
            pointerIn = true;
            view.clearTimeout(hideTimer);
            hideTimer = null;
            return;
        }
        view.clearTimeout(showTimer);
        var pointer = {x: e.clientX, y: e.clientY};
        showTimer = view.setTimeout(function () {
            // A box with keyboard focus in it, a list open in it, or put somewhere by the user
            // isn't replaced under the user's hands.
            if (!panel && !pinned && !card.contains(doc.activeElement)) {
                show(element, pointer, null);
            }
        }, delay);
    });

    root.addEventListener('mouseout', function (e) {
        if (touch) {
            return;
        }
        var element = hoverTarget(e.target);
        var to = e.relatedTarget;
        if (!element || (to && (element.contains(to) || card.contains(to)))) {
            return;
        }
        if (to && hoverTarget(to)) {
            // Moving onto another element with a box (a row inside a block): mouseover handles it.
            view.clearTimeout(showTimer);
            showTimer = null;
            if (element === current) {
                pointerIn = false;
                hideSoon();
            }
            return;
        }
        if (element === current) {
            pointerIn = false;
            hideSoon();
        } else {
            view.clearTimeout(showTimer);
            showTimer = null;
        }
    });

    card.addEventListener('mousedown', function (e) {
        byPointer = true;
        if (e.target.closest('.pc-hover-header')) {
            e.preventDefault(); // moving the box selects no text and leaves the cursor in its line
        }
    });

    // The box moves by its header, the patient's name included: a press that goes no further
    // than a few pixels is still a click. A moved box stays when the pointer leaves it, until a
    // click elsewhere, or until a line being changed in it is saved or canceled.
    card.addEventListener('pointerdown', function (e) {
        dropped = false;
        moving = null;
        if (e.button > 0 || !e.target.closest('.pc-hover-header')) {
            return;
        }
        var box = card.getBoundingClientRect();
        moving = {x: e.clientX, y: e.clientY, left: box.left, top: box.top, id: e.pointerId, on: false};
    });
    doc.addEventListener('pointermove', function (e) {
        if (!moving || e.pointerId !== moving.id) {
            return;
        }
        var x = e.clientX - moving.x;
        var y = e.clientY - moving.y;
        if (!moving.on) {
            if (Math.abs(x) <= 4 && Math.abs(y) <= 4) {
                return;
            }
            moving.on = true;
            pinned = true;
            clearTimers();
            card.classList.add('pc-hover-moving');
            if (card.setPointerCapture) {
                card.setPointerCapture(e.pointerId); // also follows the pointer out of the frame
            }
        }
        card.style.left = moving.left + x + 'px';
        card.style.top = moving.top + y + 'px';
        keepOnScreen();
    });
    var endMove = function (e) {
        if (!moving || e.pointerId !== moving.id) {
            return;
        }
        if (moving.on) {
            dropped = true;
            view.setTimeout(function () {
                dropped = false; // the click of this press, if any, has come by now
            }, 0);
        }
        moving = null;
        card.classList.remove('pc-hover-moving');
    };
    doc.addEventListener('pointerup', endMove);
    doc.addEventListener('pointercancel', endMove);
    card.addEventListener('click', function (e) {
        if (dropped) {
            dropped = false;
            e.preventDefault();
            e.stopImmediatePropagation();
        }
    }, true);

    card.addEventListener('mouseenter', function () {
        pointerIn = true;
        view.clearTimeout(hideTimer);
        hideTimer = null;
    });
    card.addEventListener('mouseleave', function (e) {
        if (touch || (current && e.relatedTarget && current.contains(e.relatedTarget))) {
            return;
        }
        pointerIn = false;
        hideSoon();
    });

    root.addEventListener('focusin', function (e) {
        // A tap may focus what it touches; the tap opens the box, not the focus.
        // Focus elsewhere leaves a line being changed open.
        if (touch || panel || card.contains(e.target) || e.target === quiet) {
            return;
        }
        var element = hoverTarget(e.target);
        if (element) {
            show(element, null, e.target);
        } else if (current) {
            close();
        }
    });

    root.addEventListener('focusout', function (e) {
        var to = e.relatedTarget;
        if (!current || !opener || (to && (card.contains(to) || hoverTarget(to) === current))) {
            return;
        }
        if (card.contains(e.target) || e.target === opener) {
            closeFromOutside();
        }
    });

    // Tab from the element that opened the box goes into the box. Tab past the box's last
    // control, or Shift+Tab before its first, goes back to that element.
    var onKeydown = function (e) {
        byPointer = false; // the keyboard is in use: focus in the box keeps it open
        var focusable = e.target.getAttribute && e.target.getAttribute('tabindex') === '0';
        if (e.key === 'Enter' && focusable && e.target.hasAttribute('data-hover') && config.edit) {
            e.preventDefault();
            closeFromOutside();
            config.edit(e.target);
            return;
        }
        if (card.hidden) {
            return;
        }
        // A key pressed elsewhere on the page (Escape, say) leaves a line being changed open.
        if (panel && !card.contains(e.target) && e.target !== opener) {
            return;
        }
        if (panel && panel.kind === 'inline' && card.contains(e.target)) {
            // Keys an input method is composing with are its own (Enter, arrows, Escape).
            if (e.isComposing) {
                return;
            }
            // Escape leaves the editor (the box stays); Enter saves (Shift+Enter is ignored:
            // typed text is one line).
            if (e.key === 'Escape') {
                e.preventDefault();
                if (closeReasonList()) {
                    return;
                }
                if (showChoices(false)) {
                    var typed = card.querySelector('.pc-hover-inline-input');
                    if (typed) {
                        typed.focus();
                    }
                    return;
                }
                if (panel.view !== 'saving') {
                    closePanel('[data-field="' + panel.field + '"]');
                }
                return;
            }
            // Down in the follow-up opens its choices; Up and Down move through them.
            var choiceMenu = card.querySelector('.pc-hover-combo-menu');
            if (choiceMenu && (e.key === 'ArrowDown' || e.key === 'ArrowUp')) {
                var items = Array.prototype.slice.call(choiceMenu.querySelectorAll('button'));
                var at = items.indexOf(e.target);
                if (at >= 0) {
                    e.preventDefault();
                    items[(at + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length].focus();
                    return;
                }
                if (e.key === 'ArrowDown' && e.target.classList.contains('pc-hover-inline-input')) {
                    e.preventDefault();
                    showChoices(true);
                    return;
                }
            }
            if (e.key === 'Enter' && e.target.classList.contains('pc-hover-inline-input')) {
                e.preventDefault();
                saveInline();
                return;
            }
        }
        if (e.key === 'Escape') {
            if (panel && !card.contains(e.target)) {
                return;
            }
            var back = opener;
            var inCard = card.contains(doc.activeElement);
            close();
            if (inCard && back) {
                focusQuietly(back);
            }
            return;
        }

        if (e.key !== 'Tab') {
            return;
        }
        var controls = Array.prototype.filter.call(card.querySelectorAll('button, input, textarea, .appt-reason'), function (control) {
            return control.tabIndex >= 0 && !control.disabled && !control.hidden && control.type !== 'hidden';
        });
        if (!controls.length) {
            return;
        }
        if (!card.contains(e.target)) {
            if (e.target === opener && !e.shiftKey) {
                e.preventDefault();
                controls[0].focus();
            }
            return;
        }
        var first = controls[0];
        var last = controls[controls.length - 1];
        if ((e.shiftKey && e.target === first) || (!e.shiftKey && e.target === last)) {
            e.preventDefault();
            if (panel) {
                // While a line is being changed, Tab goes around inside the box.
                (e.shiftKey ? last : first).focus();
                return;
            }
            var target = opener;
            if (e.shiftKey) {
                if (target) {
                    target.focus();
                }
                return;
            }
            close();
            if (target) {
                focusQuietly(target);
            }
        }
    };
    root.addEventListener('keydown', onKeydown);
    if (!root.contains(card)) {
        // The box is outside root (root isn't the whole document), so its keys don't reach root.
        card.addEventListener('keydown', onKeydown);
    }

    // The line a panel or editor changes ('date' for the reschedule menu), and its value and
    // text now, as {value, text}.
    var panelField = function (next) {
        return next.kind === 'reschedule' ? 'date' : next.field;
    };
    var currentLine = function (field) {
        return {
            value: field === 'date' ? (shown.reschedule || {}).from : (shown.change || {})[field],
            text: (shown.fields || {})[field] || ''
        };
    };

    // The line as the user saw it when the panel or editor opened, value and text together: a
    // redraw while it is open shows the calendar's values behind it, but a save still claims
    // only what the user saw (its expect), so a change made meanwhile by someone else refuses
    // it, and undo puts back that value with that text.
    // A panel or editor keeps the line it opened on, and the patient it showed then, as its
    // baseline: a redraw that relinks the box to another patient's appointment can't move its
    // save to that patient.
    var withBaseline = function (next) {
        if (next.baseline === undefined) {
            var same = panel && panel.baseline !== undefined && panelField(panel) === panelField(next);
            next.baseline = same ? panel.baseline : currentLine(panelField(next));
            next.basePid = same ? panel.basePid : (shown.pid || 0);
        }
        return next;
    };

    // What a save from the open panel or editor changes from: its baseline.
    var seenLine = function (field) {
        var line = panel && panel.baseline !== undefined && panelField(panel) === field ? panel.baseline : currentLine(field);
        return {value: line.value, text: line.text};
    };

    // The patient a save from the open panel or editor is for: the one it showed when it opened.
    var seenPid = function (field) {
        return panel && panel.baseline !== undefined && panelField(panel) === field ? panel.basePid : (shown.pid || 0);
    };

    var failureMessage = function (reason, moving) {
        var failed = text.failed || {};
        if (reason === 'seen' && shown && shown.kind === 'block' && failed.seen_block) {
            return failed.seen_block;
        }
        if (reason === 'too_long' && panel && failed['too_long_' + panel.field]) {
            return failed['too_long_' + panel.field];
        }
        return failed[reason] || (moving ? text.failedOther : text.failedChange)
            || (moving ? 'The appointment was not moved.' : 'The appointment was not changed.');
    };

    var focusFirst = function (selector) {
        var target = selector ? card.querySelector(selector) : null;
        target = target || card.querySelector('.pc-hover-current, .pc-hover-panel button:not([disabled]), .pc-hover-panel input');
        target = target || card.querySelector('button:not([disabled])');
        if (target) {
            target.focus();
        }
    };

    // Shows a list or picker in the box's place.
    var showPanel = function (next) {
        view.clearTimeout(hideTimer);
        hideTimer = null;
        holdSize(next.step.view === 'picker');
        panel = withBaseline(next);
        var title = next.kind === 'reschedule'
            ? (text.rescheduleTitle || 'Reschedule Appointment')
            : changeTitle(next.field);
        var body = pcBuildHoverPanel(card, title, config);
        if (next.kind === 'reschedule') {
            pcBuildReschedule(body, shown.reschedule, next.step, config, function (date, dateText) {
                showPanel({kind: 'reschedule', step: {view: 'confirm', date: date, dateText: dateText}});
            });
        } else if (next.field === 'date') {
            if (next.step.view === 'picker') {
                pcBuildDatePicker(body, shown.reschedule.from, config, function (date, dateText) {
                    saveDate(date, dateText);
                });
            } else {
                pcBuildChoices(body, next.step, config, function () {});
            }
        } else {
            pcBuildChoices(body, next.step, config, function (option) {
                saveLine(next.field, option);
            });
        }
        keepOnScreen();
        if (next.step.view !== 'saving' && next.step.view !== 'loading') {
            focusFirst(null);
        } else if (!card.contains(doc.activeElement) && !byPointer) {
            // The control that had focus is gone while the request runs: Back keeps it in the box.
            focusFirst('[data-pc-hover-action="back"]');
        }
    };

    // Back to the box from a list or picker, focus on what opened it.
    var closePanel = function (focusSelector) {
        panel = null;
        pinned = false;
        releaseSize();
        renderCard();
        keepOnScreen();
        focusFirst(focusSelector);
        if (byPointer && !pointerIn) {
            hideSoon(); // the pointer left while the list was open (a save running, say)
        }
    };

    // Shows the line's new value in the box until the calendar redraws it.
    var patch = function (data, field, value, valueText) {
        data.fields = data.fields || {};
        data.fields[field] = valueText;
        if (field === 'date') {
            // The preset dates were counted from the old date; Other date still works.
            data.reschedule.from = value;
            data.reschedule.options = [];
            // A move starts it again with no status, which shows as none; a redrawn grid that
            // still has the appointment brings the calendar's own value.
            if (data.change && Object.prototype.hasOwnProperty.call(data.change, 'status')) {
                data.change.status = '-';
                data.fields.status = '';
            }
        } else {
            data.change[field] = value;
        }
    };

    // Somewhere on the calendar for keyboard focus to go back to: the first appointment, else
    // the first other control, outside the box.
    var calendarControl = function () {
        var selectors = [
            '[data-hover][tabindex], [data-hover] a[href], [data-hover] button, [data-hover] [tabindex]',
            'a[href], button, [tabindex]'
        ];
        for (var i = 0; i < selectors.length; i++) {
            var controls = root.querySelectorAll(selectors[i]);
            for (var j = 0; j < controls.length; j++) {
                if (!card.contains(controls[j]) && controls[j].getAttribute('tabindex') !== '-1') {
                    return controls[j];
                }
            }
        }
        return null;
    };

    // After any redraw, whichever save it followed: finds the redrawn element of the
    // appointment whose box is open, to keep the box open on it.
    var relink = function () {
        var eid = pcHoverCardEventId(shown);
        if (!current || card.hidden || eid <= 0) {
            return;
        }
        var found = null;
        root.querySelectorAll('[data-hover]').forEach(function (element) {
            if (!found && element !== card && pcHoverCardEventId(pcHoverCardData(element)) === eid) {
                found = element;
            }
        });
        if (!found) {
            // Gone from the grid (moved to a date it doesn't show): the box keeps the values it
            // was given, and Escape goes back to the calendar rather than to nothing.
            if (opener && !opener.isConnected) {
                opener = calendarControl();
            }
            return;
        }
        if (found === current) {
            return; // not redrawn: the box keeps the values it was given
        }
        if (opener && !opener.isConnected) {
            // The keyboard opened the box from the old element: Escape goes back to the new one.
            opener = found.matches('a[href], button, [tabindex]') ? found : found.querySelector('a[href], button, [tabindex]');
            if (opener) {
                opener.setAttribute('aria-describedby', card.id);
            }
        }
        current = found;
        setAnchor();
        // The calendar's own values, also under an open list, so closing it shows them.
        shown = pcHoverCardData(found) || shown;
        if (!panel) {
            // The box stays where it is, under the pointer.
            var active = card.contains(doc.activeElement) ? doc.activeElement : null;
            var focused = null;
            if (active && active.hasAttribute('data-field')) {
                focused = '[data-field="' + active.getAttribute('data-field') + '"]';
            } else if (active && active.hasAttribute('data-pc-hover-action')) {
                focused = '[data-pc-hover-action="' + active.getAttribute('data-pc-hover-action') + '"]';
            }
            renderCard();
            if (focused) {
                focusFirst(focused);
            }
        }
    };

    /**
     * Saves a change made in the box: request(answers) returns a promise of {saved, reason,
     * confirm}. While it runs the panel shows step 'saving'. A refusal with confirm (a holiday,
     * the provider not available) offers to save anyway, which asks again with answers.anyway
     * true; a past Visit List block's question (past_block, past_block_provider) sets
     * answers.sure instead, so a yes
     * to it does not also pass the calendar's other warnings. On success the box comes back with the new value, undo
     * remembers it (or forgets it, for an undo), and the calendar is redrawn; a box that has
     * moved on to another appointment is left alone.
     */
    var commit = function (request, record, isUndo, moving, focusSelector, answers) {
        var given = answers || {anyway: false, sure: false};
        var owner = generation;
        var waiting = panel;
        var ours = function () {
            return owner === generation && panel === waiting;
        };
        // An error thrown by the save, not only a rejected promise, ends in the message.
        new Promise(function (resolve) {
            resolve(request(given));
        })
            .then(function (result) {
                if (!(result && result.saved)) {
                    if (ours()) {
                        var anyway = result && result.confirm === true ? function () {
                            var next = {anyway: given.anyway, sure: given.sure};
                            next[pcHoverAsksSure(result.reason) ? 'sure' : 'anyway'] = true;
                            showPanel(waiting);
                            commit(request, record, isUndo, moving, focusSelector, next);
                        } : null;
                        failed(waiting, record, failureMessage(result && result.reason, moving), anyway);
                    }
                    return;
                }
                // An undo forgets its change only if no later save replaced it meanwhile. A
                // patient given its first Order # can't be unnumbered again: nothing to undo.
                if (!isUndo) {
                    lastChange = record.field === 'order' && record.before.value === '' ? null : record;
                } else if (lastChange === record) {
                    lastChange = null;
                }
                if (owner === generation && shown) {
                    var put = isUndo ? record.before : record.after;
                    // Not onto another patient's appointment a redraw relinked the box to; the
                    // redraw after this save shows its own value. A move has no patient.
                    if (record.pid === undefined || record.pid === (shown.pid || 0)) {
                        patch(shown, record.field, put.value, put.text);
                    }
                    if (ours()) {
                        closePanel(focusSelector);
                    }
                }
                if (config.changed) {
                    Promise.resolve(config.changed()).then(relink, function () {});
                }
            }, function () {
                if (ours()) {
                    failed(waiting, record, failureMessage('', moving));
                }
            });
    };

    // A refused save says why where it was made: in a typed line's editor, keeping what was
    // typed, or in the panel.
    var failed = function (waiting, record, message, anyway) {
        if (waiting && waiting.kind === 'inline') {
            showInline({kind: 'inline', field: waiting.field, draft: waiting.draft, view: 'error', message: message}, true);
            return;
        }
        showPanel({kind: waiting ? waiting.kind : 'change', field: record.field, step: {view: 'error', message: message, anyway: anyway}});
    };

    var dateRecord = function (date, dateText) {
        return {
            eid: shown.reschedule.eid,
            field: 'date',
            before: seenLine('date'),
            after: {value: date, text: dateText},
            // A move starts the appointment again with no status ('-').
            clearsStatus: !!(shown.change && shown.change.status && shown.change.status !== '-')
        };
    };

    var moveTo = function (record) {
        return function (answers) {
            return config.reschedule({eid: record.eid, from: record.before.value, to: record.after.value, anyway: answers.anyway, sure: answers.sure});
        };
    };

    var saveDate = function (date, dateText) {
        var record = dateRecord(date, dateText);
        showPanel({kind: 'change', field: 'date', step: {view: 'saving'}});
        commit(moveTo(record), record, false, true, '[data-field="date"]');
    };

    var saveReschedule = function () {
        var step = panel && panel.step;
        if (!shown || !shown.reschedule || !step || step.view !== 'confirm') {
            return;
        }
        var record = dateRecord(step.date, step.dateText);
        showPanel({kind: 'reschedule', step: {view: 'saving', date: step.date, dateText: step.dateText}});
        commit(moveTo(record), record, false, true, '[data-pc-hover-action="reschedule"]');
    };

    var saveLine = function (field, option) {
        var record = {
            eid: pcHoverCardEventId(shown),
            pid: seenPid(field),
            field: field,
            before: seenLine(field),
            after: {value: option.value, text: option.text}
        };
        showPanel({kind: 'change', field: field, step: {view: 'saving'}});
        commit(function (answers) {
            return config.change({eid: record.eid, pid: record.pid, field: field, expect: record.before.value, value: record.after.value, anyway: answers.anyway, sure: answers.sure});
        }, record, false, false, '[data-field="' + field + '"]');
    };

    // A typed line becomes its editor in place; the box keeps its place and stays open.
    var showInline = function (next, focusEditor) {
        view.clearTimeout(hideTimer);
        hideTimer = null;
        panel = withBaseline(next);
        if (next.field === 'reason') {
            // Its field is taller than its line: the lines scroll, and the box keeps its size.
            holdSize(false);
            card.classList.remove('pc-hover-choosing');
        } else {
            releaseSize();
        }
        renderCard();
        keepOnScreen();
        showEditor();
        var input = card.querySelector('[data-inline-field]');
        if (input && focusEditor) {
            input.focus();
            input.setSelectionRange(input.value.length, input.value.length);
        }
    };

    var saveInline = function () {
        if (!panel || panel.kind !== 'inline' || panel.view === 'saving') {
            return;
        }
        var field = panel.field;
        var input = card.querySelector('.pc-hover-inline-input');
        var reasons = card.querySelector('.pc-hover-reasons');
        var typed = reasons ? reasons.pcReasons.value() : (input ? input.value : panel.draft);
        var value = pcHoverTypedValue(typed);
        var before = seenLine(field);
        var stored = before.value;
        var unedited = pcHoverEditableText(field, stored);
        // A follow-up is compared as stored, so taking out only the spaces around it is saved;
        // one left as it was isn't, even if it has such spaces.
        if (typed === unedited || value === (field === 'followup' ? unedited : pcHoverTypedValue(unedited))) {
            closePanel('[data-field="' + field + '"]');
            return;
        }
        var record = {
            eid: pcHoverCardEventId(shown),
            pid: seenPid(field),
            field: field,
            before: before,
            after: {value: value, text: value}
        };
        showInline({kind: 'inline', field: field, draft: value, view: 'saving'}, false);
        commit(function () {
            return config.change({eid: record.eid, pid: record.pid, field: field, expect: record.before.value, value: record.after.value});
        }, record, false, false, '[data-field="' + field + '"]');
    };

    var openLine = function (field) {
        if (field in PC_HOVER_TYPED) {
            showInline({kind: 'inline', field: field, draft: pcHoverEditableText(field, shown.change[field]), view: 'edit'}, true);
            return;
        }
        if (field === 'date') {
            showPanel({kind: 'change', field: 'date', step: {view: 'picker'}});
            return;
        }
        var eid = pcHoverCardEventId(shown);
        var waiting = {kind: 'change', field: field, step: {view: 'loading'}};
        showPanel(waiting);
        var owner = generation;
        new Promise(function (resolve) {
            resolve(config.options({eid: eid, field: field}));
        }).then(function (result) {
            if (owner !== generation || panel !== waiting) {
                return;
            }
            if (result && Array.isArray(result.options)) {
                showPanel({kind: 'change', field: field, step: {view: 'list', options: result.options, current: shown.change[field]}});
            } else {
                showPanel({kind: 'change', field: field, step: {view: 'error', message: failureMessage(result && result.reason, false)}});
            }
        }, function () {
            if (owner === generation && panel === waiting) {
                showPanel({kind: 'change', field: field, step: {view: 'error', message: failureMessage('', false)}});
            }
        });
    };

    var undo = function () {
        var record = lastChange;
        if (!record || record.eid !== pcHoverCardEventId(shown)) {
            return;
        }
        // Undo puts back what was there, so it doesn't ask again whether the provider is free;
        // it still asks before moving a block on a date that has passed to another date or
        // provider, which leaves its patients behind.
        var request = record.field === 'date'
            ? function (answers) {
                return config.reschedule({eid: record.eid, from: record.after.value, to: record.before.value, anyway: true, sure: answers.sure});
            }
            : function (answers) {
                return config.change({eid: record.eid, pid: record.pid, field: record.field, expect: record.after.value, value: record.before.value, anyway: true, sure: answers.sure});
            };
        showPanel({kind: 'change', field: record.field, step: {view: 'saving'}});
        commit(request, record, true, record.field === 'date', '[data-field="' + record.field + '"]');
    };

    // Opens or closes the follow-up's list of choices; true when it was open and is now closed.
    var showChoices = function (open) {
        var menu = card.querySelector('.pc-hover-combo-menu');
        var toggle = card.querySelector('.pc-hover-combo-toggle');
        if (!menu || !toggle) {
            return false;
        }
        var wasOpen = !menu.hidden;
        menu.hidden = !open;
        toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        if (open) {
            var first = menu.querySelector('button');
            if (first) {
                first.focus();
            }
        }
        return wasOpen && !open;
    };

    card.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('[data-pc-hover-action]') : null;
        if (!button || !current || button.disabled) {
            return;
        }
        var action = button.getAttribute('data-pc-hover-action');
        if (action === 'choices-toggle') {
            var menu = card.querySelector('.pc-hover-combo-menu');
            showChoices(!!menu && menu.hidden);
            return;
        }
        if (action === 'choice') {
            var box = card.querySelector('.pc-hover-inline-input');
            showChoices(false);
            if (box) {
                box.value = button.getAttribute('data-value') || '';
                box.focus();
            }
            return;
        }
        showChoices(false);
        if (action === 'pick') {
            return; // the list's own handler saves the choice
        }
        if (action === 'reschedule') {
            showPanel({kind: 'reschedule', step: {view: 'menu'}});
            return;
        }
        if (action === 'anyway') {
            if (panel && panel.step && typeof panel.step.anyway === 'function') {
                panel.step.anyway();
            }
            return;
        }
        if (action === 'change') {
            openLine(button.getAttribute('data-field'));
            return;
        }
        if (action === 'undo') {
            undo();
            return;
        }
        if (action === 'inline-save') {
            saveInline();
            return;
        }
        if (action === 'inline-cancel') {
            if (panel && panel.kind === 'inline') {
                closePanel('[data-field="' + panel.field + '"]');
            }
            return;
        }
        if (action === 'back') {
            if (closeReasonList()) {
                return;
            }
            if (panel && panel.kind === 'reschedule' && panel.step.view !== 'menu') {
                showPanel({kind: 'reschedule', step: {view: 'menu'}});
            } else if (panel) {
                closePanel(panel.kind === 'reschedule' ? '[data-pc-hover-action="reschedule"]' : '[data-field="' + panel.field + '"]');
            }
            return;
        }
        if (action === 'rs-option') {
            showPanel({kind: 'reschedule', step: {view: 'confirm', date: button.getAttribute('data-date'), dateText: button.getAttribute('data-date-text')}});
            return;
        }
        if (action === 'rs-other') {
            showPanel({kind: 'reschedule', step: {view: 'picker'}});
            return;
        }
        if (action === 'rs-move') {
            saveReschedule();
            return;
        }
        var element = current;
        var data = shown || {};
        close();
        if (action === 'edit' && config.edit) {
            // moved: the box kept the element of an appointment it moved off the calendar,
            // whose date is the old one.
            config.edit(element, {moved: !element.isConnected});
        } else if (action === 'patient' && config.openPatient) {
            config.openPatient(data.pid);
        } else if (action === 'group' && config.openGroup) {
            config.openGroup(data.gid);
        }
    });

    // A click elsewhere, or scrolling the calendar, closes the box (it is placed in the window
    // and would no longer sit by its element) and cancels one waiting to open. A box with a
    // line being changed, or that the user moved, scrolls with the calendar instead.
    doc.addEventListener('mousedown', function (e) {
        // A tap's own mousedown comes after the tap opened the box: it doesn't close it.
        if (!card.contains(e.target) && !(touch && current && hoverTarget(e.target) === current)) {
            closeFromOutside();
        }
    }, true);

    // Touch: a finger has nothing to rest, so a tap on an element opens its box, and that tap's
    // own action (a link, an edit) is held back. A second tap on it does what a tap always did;
    // a tap elsewhere or a scroll closes the box, as for the mouse. A finger that moves is
    // scrolling, not tapping. The + of a Visit List adds a patient on the first tap.
    doc.addEventListener('pointerdown', function (e) {
        touch = e.pointerType === 'touch' || e.pointerType === 'pen';
        swallow = null;
        tap = null;
        if (!touch || card.contains(e.target)) {
            return;
        }
        var element = hoverTarget(e.target);
        if (element && !(e.target.closest && e.target.closest('.visit-list-add'))) {
            tap = {element: element, x: e.clientX, y: e.clientY, id: e.pointerId};
        }
    }, true);
    doc.addEventListener('pointercancel', function () {
        tap = null; // the browser took the finger to scroll or zoom
    }, true);
    doc.addEventListener('pointerup', function (e) {
        var down = tap;
        tap = null;
        if (!down || Math.abs(e.clientX - down.x) > 10 || Math.abs(e.clientY - down.y) > 10) {
            return;
        }
        if (down.element === current && !card.hidden) {
            return; // its box is open: the tap does what it always did
        }
        swallow = down.element;
        if (panel) {
            return; // a line is being changed in the open box: it stays
        }
        show(down.element, {x: e.clientX, y: e.clientY}, null);
    }, true);
    doc.addEventListener('click', function (e) {
        if (swallow && swallow.contains(e.target)) {
            e.preventDefault();
            e.stopPropagation();
        }
        swallow = null;
    }, true);
    // A mouse or the keyboard back in use: hover and focus open the box again. pointerover
    // comes before the mouseover of a mouse arriving on an element, so that one opens it too.
    var mouseBack = function (e) {
        if (e.pointerType === 'mouse') {
            touch = false;
        }
    };
    doc.addEventListener('pointerover', mouseBack, true);
    doc.addEventListener('pointermove', function (e) {
        mouseBack(e);
        // A finger that went further than a tap allows is not tapping, even if it comes back.
        if (tap && e.pointerId === tap.id && (Math.abs(e.clientX - tap.x) > 10 || Math.abs(e.clientY - tap.y) > 10)) {
            tap = null;
        }
    }, true);
    doc.addEventListener('keydown', function () {
        touch = false;
    }, true);
    doc.addEventListener('scroll', function (e) {
        if (card.contains(e.target)) {
            return;
        }
        if (panel || pinned) {
            followPage();
        } else {
            close();
        }
    }, true);

    return {show: show, hide: closeFromOutside, adopt: adopt, card: card};
}
