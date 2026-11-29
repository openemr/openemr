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
 * A patient's single (non-repeating) appointment also gets a Reschedule menu: R/S 1 week,
 * 2 weeks, 4 weeks, 2 months, each with the date it leads to, and R/S other, which shows a date
 * picker. A choice asks once ("Move to ...?") before it moves the appointment. While the menu
 * is open the box stays put: it closes on Escape, a click elsewhere, or after the move.
 *
 * Values are set as text, never as HTML.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* exported pcHoverCardData, pcBuildHoverCard, pcBuildReschedule, pcPlaceHoverCard, pcSetUpHoverCards */

// The order of a box's lines, by field key. A field with no label is shown as a note.
var PC_HOVER_FIELDS = [
    'visitList', 'order', 'stop', 'date', 'time', 'provider', 'facility', 'category', 'status',
    'room', 'born', 'phoneCell', 'phoneHome', 'address', 'patients', 'comment', 'repeats'
];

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

/**
 * Fills the box with one card: a heading, the card's fields as a list of labels and values,
 * and the buttons the card's kind allows (Edit for all; Open patient or Open group).
 */
function pcBuildHoverCard(card, data, config) {
    var doc = card.ownerDocument;
    var labels = config.labels || {};
    var text = config.text || {};
    var fields = data.fields || {};

    card.textContent = '';
    card.setAttribute('aria-label', data.heading || text.details || '');

    var heading = doc.createElement('div');
    heading.className = 'pc-hover-heading';
    heading.textContent = data.heading || '';
    card.appendChild(heading);

    var list = doc.createElement('dl');
    list.className = 'pc-hover-fields';
    PC_HOVER_FIELDS.forEach(function (key) {
        var value = fields[key];
        if (typeof value !== 'string' || value === '') {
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
        var term = doc.createElement('dt');
        term.textContent = labels[key];
        var detail = doc.createElement('dd');
        detail.textContent = value;
        row.appendChild(term);
        row.appendChild(detail);
        list.appendChild(row);
    });
    card.appendChild(list);

    var actions = doc.createElement('div');
    actions.className = 'pc-hover-actions';
    var addButton = function (action, label, primary) {
        var button = doc.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm ' + (primary ? 'btn-primary' : 'btn-secondary');
        button.setAttribute('data-pc-hover-action', action);
        button.textContent = label;
        actions.appendChild(button);
    };
    addButton('edit', text.edit || 'Edit', true);
    if (data.kind === 'patient' && data.pid > 0) {
        addButton('patient', text.openPatient || 'Open patient', false);
    } else if (data.kind === 'group' && data.gid > 0) {
        addButton('group', text.openGroup || 'Open group', false);
    }
    if (data.reschedule && config.reschedule) {
        addButton('reschedule', text.reschedule || 'Reschedule', false);
        var toggle = actions.lastChild;
        toggle.setAttribute('aria-expanded', 'false');
        toggle.setAttribute('aria-controls', 'pc_hover_reschedule');
    }
    card.appendChild(actions);
}

/**
 * Fills the box's reschedule panel for one step:
 *   {view: 'menu'}: the preset dates and R/S other;
 *   {view: 'picker'}: a date picker (config.datePicker, else the browser's date field), opened
 *     on the appointment's month;
 *   {view: 'confirm', date, dateText}: "Move to ...?" with Move and Back;
 *   {view: 'saving', ...}: the same, while the move is saved;
 *   {view: 'error', message}: why it didn't move, with Back.
 * onPick(date, dateText) is called when a date is picked.
 */
function pcBuildReschedule(panel, offer, step, config, onPick) {
    var doc = panel.ownerDocument;
    var text = config.text || {};
    panel.textContent = '';

    var addButton = function (parent, action, label, primary) {
        var button = doc.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm ' + (primary ? 'btn-primary' : 'btn-secondary');
        button.setAttribute('data-pc-hover-action', action);
        button.textContent = label;
        parent.appendChild(button);
        return button;
    };
    var addMessage = function (message, className) {
        var line = doc.createElement('div');
        line.className = className;
        line.textContent = message;
        panel.appendChild(line);
    };
    var addRow = function () {
        var row = doc.createElement('div');
        row.className = 'pc-hover-reschedule-actions';
        panel.appendChild(row);
        return row;
    };

    if (step.view === 'menu') {
        var menu = doc.createElement('div');
        menu.className = 'pc-hover-reschedule-menu';
        menu.setAttribute('role', 'group');
        menu.setAttribute('aria-label', text.reschedule || 'Reschedule');
        (offer.options || []).forEach(function (option) {
            var button = addButton(menu, 'rs-option', '', false);
            button.className = 'btn btn-sm btn-light pc-hover-reschedule-option';
            button.setAttribute('data-date', option.date);
            button.setAttribute('data-date-text', option.dateText);
            var label = doc.createElement('span');
            label.textContent = option.label;
            var date = doc.createElement('span');
            date.className = 'pc-hover-reschedule-date';
            date.textContent = option.dateText;
            button.appendChild(label);
            button.appendChild(date);
        });
        var other = addButton(menu, 'rs-other', text.rescheduleOther || 'R/S other', false);
        other.className = 'btn btn-sm btn-light pc-hover-reschedule-option';
        panel.appendChild(menu);
        return;
    }

    if (step.view === 'picker') {
        var holder = doc.createElement('div');
        holder.className = 'pc-hover-reschedule-picker';
        panel.appendChild(holder);
        if (config.datePicker) {
            config.datePicker(holder, onPick, offer.from);
        } else {
            var input = doc.createElement('input');
            input.type = 'date';
            input.className = 'form-control form-control-sm';
            input.setAttribute('aria-label', text.pickDate || 'Pick a date');
            input.value = offer.from;
            input.addEventListener('change', function () {
                if (/^\d{4}-\d{2}-\d{2}$/.test(input.value)) {
                    onPick(input.value, input.value);
                }
            });
            holder.appendChild(input);
        }
        addButton(addRow(), 'rs-back', text.back || 'Back', false);
        return;
    }

    if (step.view === 'error') {
        addMessage(step.message, 'pc-hover-reschedule-error');
        addButton(addRow(), 'rs-back', text.back || 'Back', false);
        return;
    }

    // confirm or saving
    var question = (text.moveTo || 'Move to %s?').replace('%s', step.dateText);
    addMessage(step.view === 'saving' ? (text.moving || 'Moving...') : question, 'pc-hover-reschedule-question');
    var row = addRow();
    var move = addButton(row, 'rs-move', text.move || 'Move', true);
    var back = addButton(row, 'rs-back', text.back || 'Back', false);
    if (step.view === 'saving') {
        move.disabled = true;
        back.disabled = true;
    }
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
 *   text: {edit, openPatient, openGroup, details, reschedule, rescheduleOther, pickDate, moveTo,
 *          move, moving, back, failed: {reason: message, ...}, failedOther},
 *   edit(element), openPatient(pid), openGroup(gid): what the buttons do,
 *   reschedule({eid, from, to}): saves a move; returns a promise of {saved, reason}. Without it
 *     there is no Reschedule button,
 *   rescheduled(): after a move (the calendar reloads),
 *   datePicker(container, onPick(date, dateText), from): puts a date picker in the container,
 *     opened on the month of from (Y-m-d),
 *   delay: ms the pointer rests before the box opens (default 300),
 *   hideDelay: ms before it closes once the pointer leaves (default 200)
 * }
 * Returns {show(element, pointer), hide(), card} for tests.
 */
function pcSetUpHoverCards(root, config) {
    var doc = root.ownerDocument || root;
    var view = doc.defaultView;
    var delay = config.delay === undefined ? 300 : config.delay;
    var hideDelay = config.hideDelay === undefined ? 200 : config.hideDelay;

    // The plain tooltips would show beside the box. The + button keeps its own. An event with
    // nothing focusable in it (no patient link) becomes focusable itself, so the keyboard can
    // reach every box; Enter on it edits it, as a double click does.
    root.querySelectorAll('[data-hover]').forEach(function (element) {
        if (!element.matches('a[href], button, [tabindex]') && !element.querySelector('a[href], button, [tabindex]')) {
            element.setAttribute('tabindex', '0');
        }
        [element].concat(Array.prototype.slice.call(element.querySelectorAll('[title]'))).forEach(function (titled) {
            if (!titled.classList.contains('visit-list-add')) {
                titled.removeAttribute('title');
            }
        });
    });

    var card = doc.createElement('div');
    card.className = 'pc-hover-card';
    card.id = 'pc_hover_card';
    card.setAttribute('role', 'dialog');
    card.hidden = true;
    doc.body.appendChild(card);

    var current = null;     // the element whose box is open
    var opener = null;      // what had focus when the box opened from the keyboard
    var quiet = null;       // focus going back to this element doesn't open its box again
    var showTimer = null;
    var hideTimer = null;
    var rescheduling = null; // the reschedule panel's step while it is open; the box stays put
    var openedAt = null;    // where the pointer was when the box opened, to place it again
    var generation = 0;     // counts each box opened or closed; a save answers only its own box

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
        card.hidden = true;
        current = null;
        opener = null;
        rescheduling = null;
        generation += 1;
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
        opener = focused || null;
        openedAt = at;
        generation += 1;
        pcBuildHoverCard(card, data, config);
        card.hidden = false;
        place();
        if (opener) {
            opener.setAttribute('aria-describedby', card.id);
        }
    };

    // Places the open box by its element again, after its height changed.
    function place() {
        if (current && !card.hidden) {
            pcPlaceHoverCard(card, current.getBoundingClientRect(), openedAt);
        }
    }

    // Closes the box and cancels one waiting to open.
    var close = function () {
        clearTimers();
        hide();
    };

    // True while keyboard focus is in the box or on the element that opened it.
    var holdsFocus = function () {
        var active = doc.activeElement;
        return !!active && (card.contains(active) || (opener !== null && active === opener));
    };

    // Closes the box a moment after the pointer leaves, unless it holds keyboard focus by then.
    var hideSoon = function () {
        view.clearTimeout(showTimer);
        showTimer = null;
        if (current && !hideTimer && !rescheduling) {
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
        if (card.contains(e.target)) {
            return;
        }
        var element = hoverTarget(e.target);
        if (!element || e.buttons) {
            return;
        }
        if (element === current) {
            view.clearTimeout(hideTimer);
            hideTimer = null;
            return;
        }
        view.clearTimeout(showTimer);
        var pointer = {x: e.clientX, y: e.clientY};
        showTimer = view.setTimeout(function () {
            // A box with keyboard focus in it, or its reschedule menu open, isn't replaced
            // under the user's hands.
            if (!rescheduling && !card.contains(doc.activeElement)) {
                show(element, pointer, null);
            }
        }, delay);
    });

    root.addEventListener('mouseout', function (e) {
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
                hideSoon();
            }
            return;
        }
        if (element === current) {
            hideSoon();
        } else {
            view.clearTimeout(showTimer);
            showTimer = null;
        }
    });

    card.addEventListener('mouseenter', function () {
        view.clearTimeout(hideTimer);
        hideTimer = null;
    });
    card.addEventListener('mouseleave', function (e) {
        if (current && e.relatedTarget && current.contains(e.relatedTarget)) {
            return;
        }
        hideSoon();
    });

    root.addEventListener('focusin', function (e) {
        if (card.contains(e.target) || e.target === quiet) {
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
            close();
        }
    });

    // Tab from the element that opened the box goes into the box. Tab past the box's last
    // button, or Shift+Tab before its first, goes back to that element.
    var onKeydown = function (e) {
        var focusable = e.target.getAttribute && e.target.getAttribute('tabindex') === '0';
        if (e.key === 'Enter' && focusable && e.target.hasAttribute('data-hover') && config.edit) {
            e.preventDefault();
            close();
            config.edit(e.target);
            return;
        }
        if (card.hidden) {
            return;
        }
        if (e.key === 'Escape') {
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
        var buttons = card.querySelectorAll('button');
        if (!buttons.length) {
            return;
        }
        if (!card.contains(e.target)) {
            if (e.target === opener && !e.shiftKey) {
                e.preventDefault();
                buttons[0].focus();
            }
            return;
        }
        var first = buttons[0];
        var last = buttons[buttons.length - 1];
        if ((e.shiftKey && e.target === first) || (!e.shiftKey && e.target === last)) {
            e.preventDefault();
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

    // Shows a step of the reschedule panel, below the buttons, and moves focus into it.
    var showReschedule = function (step) {
        var data = current ? pcHoverCardData(current) : null;
        if (!data || !data.reschedule) {
            return;
        }
        view.clearTimeout(hideTimer);
        hideTimer = null;
        rescheduling = step;
        var panel = card.querySelector('.pc-hover-reschedule');
        if (!panel) {
            panel = doc.createElement('div');
            panel.className = 'pc-hover-reschedule';
            panel.id = 'pc_hover_reschedule';
            card.appendChild(panel);
        }
        pcBuildReschedule(panel, data.reschedule, step, config, function (date, dateText) {
            showReschedule({view: 'confirm', date: date, dateText: dateText});
        });
        var toggle = card.querySelector('[data-pc-hover-action="reschedule"]');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'true');
        }
        place();
        var first = panel.querySelector('button:not([disabled]), input');
        if (first && step.view !== 'saving') {
            first.focus();
        }
    };

    var closeReschedule = function () {
        rescheduling = null;
        var panel = card.querySelector('.pc-hover-reschedule');
        if (panel) {
            panel.remove();
        }
        place();
        var toggle = card.querySelector('[data-pc-hover-action="reschedule"]');
        if (toggle) {
            toggle.setAttribute('aria-expanded', 'false');
            toggle.focus();
        }
    };

    var failureMessage = function (reason) {
        var text = config.text || {};
        var failed = text.failed || {};
        return failed[reason] || text.failedOther || 'The appointment was not moved.';
    };

    var saveReschedule = function () {
        var data = current ? pcHoverCardData(current) : null;
        var step = rescheduling;
        if (!data || !data.reschedule || !step || step.view !== 'confirm') {
            return;
        }
        var move = {eid: data.reschedule.eid, from: data.reschedule.from, to: step.date};
        showReschedule({view: 'saving', date: step.date, dateText: step.dateText});
        var owner = generation;
        // The box may have closed, or opened for another appointment, while the save ran.
        var stillSaving = function () {
            return owner === generation && rescheduling !== null && rescheduling.view === 'saving';
        };
        var failed = function (reason) {
            if (stillSaving()) {
                showReschedule({view: 'error', message: failureMessage(reason)});
            }
        };
        // An error thrown by the save, not only a rejected promise, ends in the message.
        new Promise(function (resolve) {
            resolve(config.reschedule(move));
        })
            .then(function (result) {
                if (!(result && result.saved)) {
                    failed(result && result.reason);
                    return;
                }
                if (stillSaving()) {
                    close();
                }
                // The appointment moved whatever the box shows now, so the calendar refreshes.
                if (config.rescheduled) {
                    config.rescheduled();
                }
            }, function () {
                failed('');
            });
    };

    card.addEventListener('click', function (e) {
        var button = e.target.closest ? e.target.closest('[data-pc-hover-action]') : null;
        if (!button || !current) {
            return;
        }
        var action = button.getAttribute('data-pc-hover-action');
        if (action === 'reschedule') {
            if (rescheduling) {
                closeReschedule();
            } else {
                showReschedule({view: 'menu'});
            }
            return;
        }
        if (action === 'rs-option') {
            showReschedule({view: 'confirm', date: button.getAttribute('data-date'), dateText: button.getAttribute('data-date-text')});
            return;
        }
        if (action === 'rs-other') {
            showReschedule({view: 'picker'});
            return;
        }
        if (action === 'rs-back') {
            showReschedule({view: 'menu'});
            return;
        }
        if (action === 'rs-move') {
            saveReschedule();
            return;
        }
        var element = current;
        var data = pcHoverCardData(element) || {};
        close();
        if (action === 'edit' && config.edit) {
            config.edit(element);
        } else if (action === 'patient' && config.openPatient) {
            config.openPatient(data.pid);
        } else if (action === 'group' && config.openGroup) {
            config.openGroup(data.gid);
        }
    });

    // A click elsewhere, or scrolling the calendar, closes the box (it is placed in the window
    // and would no longer sit by its element) and cancels one waiting to open.
    doc.addEventListener('mousedown', function (e) {
        if (!card.contains(e.target)) {
            close();
        }
    }, true);
    doc.addEventListener('scroll', function (e) {
        if (!card.contains(e.target)) {
            close();
        }
    }, true);

    return {show: show, hide: close, card: card};
}
