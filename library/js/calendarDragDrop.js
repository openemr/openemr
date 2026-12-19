/**
 * Calendar drag and drop: move an appointment by dragging it.
 *
 * In the day and week views a patient's appointment is dragged to another time, day or
 * provider; dropped on a Visit List it joins the list at that place. A Visit List patient is
 * dragged to another place on its list, onto another list, or onto the grid, where it gets a
 * time. A Visit List block is dragged by its header (or any part that isn't a patient), and
 * its patients go with it. In the month view an appointment or a block is dragged to another
 * day, keeping its time.
 *
 * What can be dragged is what the hover box can move (its card has a reschedule offer): a
 * single, non-repeating appointment of one patient, or a single block. The server checks again.
 *
 * A drag starts when the mouse moves a few pixels with its button held a moment (so a click
 * that wobbles stays a click), or after a finger or pen rests on the appointment for a moment
 * (so a swipe still scrolls). While dragging, the place it would go is marked and a label by
 * the pointer says where; the hover box is closed. Escape, or a drop where it was, cancels.
 *
 * A drop saves at once, or first asks "Move ... to ...?" when the user's setting
 * (calendar_drag_confirm) says to: always, or when the date or provider changes. A message
 * then says where it went, with Undo, until the next move. A drop the calendar would warn
 * about (a holiday, the provider not in) asks too, as the hover box does; when the drop asks
 * anyway, the warning is part of that one question. The keyboard way to move an appointment
 * is the hover box (date, time, provider and Order # lines).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// How far (px) a mouse moves with its button held, and for how long (ms) at least, before a
// drag starts: a click whose hand wobbles is still a click.
var PC_DRAG_THRESHOLD = 8;
var PC_DRAG_MOUSE_DELAY = 150;
// How long (ms) a finger or pen rests before a drag starts, and how far (px) it may move meanwhile.
var PC_DRAG_TOUCH_DELAY = 400;
var PC_DRAG_TOUCH_SLOP = 10;
// How long (ms) the message after an Undo stays. The message after a move, with its Undo,
// stays until the next move or until it is closed.
var PC_DRAG_UNDONE_MS = 10000;

// The card data of an element (its data-hover JSON), or null.
function pcDragData(element) {
    var raw = element ? element.getAttribute('data-hover') : null;
    if (!raw) {
        return null;
    }
    try {
        var data = JSON.parse(raw);
        return data && typeof data === 'object' ? data : null;
    } catch {
        return null;
    }
}

// A date as Y-m-d; the grid's columns carry it as Ymd.
function pcDragYmd(value) {
    var date = String(value || '');
    return /^\d{8}$/.test(date) ? date.slice(0, 4) + '-' + date.slice(4, 6) + '-' + date.slice(6, 8) : date;
}

function pcDragPad(n) {
    return String(n).padStart(2, '0');
}

// A time (H:i) as the hover box shows it: 9:15am, or 09:15 when the calendar uses 24 hours.
function pcDragTimeLabel(time, twelveHour) {
    var match = /^(\d{1,2}):(\d{2})/.exec(String(time || ''));
    if (!match) {
        return '';
    }
    var hour = parseInt(match[1], 10);
    if (!twelveHour) {
        return pcDragPad(hour) + ':' + match[2];
    }
    return (hour % 12 || 12) + ':' + match[2] + (hour < 12 ? 'am' : 'pm');
}

/**
 * What a pointer pressed on target would drag, or null: {kind, element, data, block}.
 * kind is 'row' (a Visit List patient), 'block' or 'appointment'. view is day, week or month.
 */
function pcDragSource(target, view) {
    if (!target || !target.closest) {
        return null;
    }
    // Buttons that do something of their own: add a patient, show the rest of a list.
    if (target.closest('.visit-list-add, .visit-list-more, .visit-list-fewer, .pc-hover-card')) {
        return null;
    }
    var row = target.closest('.visit-list-entry[data-hover]');
    if (row) {
        var rowData = pcDragData(row);
        if (!rowData || rowData.kind !== 'patient' || !rowData.reschedule || !rowData.change) {
            return null;
        }
        return {kind: 'row', element: row, data: rowData, block: row.closest('.event_visit_list')};
    }
    var event = target.closest('.event_visit_list[data-hover], .event[data-hover], .month_event[data-hover]');
    if (!event) {
        return null;
    }
    var data = pcDragData(event);
    if (!data || !data.reschedule || !data.change) {
        return null;
    }
    if (data.kind === 'block' && event.classList.contains('event_visit_list')) {
        return {kind: 'block', element: event, data: data, block: event};
    }
    // An all-day appointment has no time to drag to; in the month view only its day changes.
    if (data.kind !== 'patient' || (view !== 'month' && data.change.time === '')) {
        return null;
    }
    return {kind: 'appointment', element: event, data: data, block: null};
}

// The time cells (data-time, H:i) of the grid a day or week column is in, in order.
function pcDragTimes(column) {
    var row = column.closest('tr');
    return row ? Array.prototype.slice.call(row.querySelectorAll('td.timeslot[data-time]')) : [];
}

// The provider's name for a day or week column: its title (day view) or its table's header.
function pcDragProviderName(column) {
    var title = column.getAttribute('title');
    if (title) {
        return title.trim();
    }
    var table = column.closest('table');
    var header = table ? table.querySelector('.providerheader') : null;
    return header ? header.textContent.trim() : '';
}

// A Y-m-d date as the browser's short weekday and date ("Tue 3/10").
function pcDragDateLabel(ymd) {
    var date = new Date(Number(ymd.slice(0, 4)), Number(ymd.slice(5, 7)) - 1, Number(ymd.slice(8, 10)));
    return date.toLocaleDateString(undefined, {weekday: 'short', month: 'numeric', day: 'numeric'});
}

// A list's patient rows that are shown (a long list hides those past "+N more").
function pcDragShownRows(block, except) {
    return Array.prototype.slice.call(block.querySelectorAll('.visit-list-entry')).filter(function (row) {
        // A hidden row (display: none) has no boxes.
        return row !== except && row.getClientRects().length > 0;
    });
}

/**
 * Where a drop at (x, y) would put the source, or null for nowhere. A list drop:
 * {type: 'list', block, date, time, provider, position, before (row or null), label};
 * a grid drop: {type: 'grid', column, day, date, time, provider, slot, slots, label};
 * a month drop: {type: 'day', cell, date, label}. twelveHour: the label's time is 9:15am
 * rather than 09:15.
 */
function pcDragTarget(doc, source, view, x, y, grab, slotHeight, text, twelveHour) {
    var under = doc.elementFromPoint(x, y);
    if (!under || !under.closest) {
        return null;
    }
    var data = source.data;
    if (view === 'month') {
        var cell = under.closest('td.schedule[data-date]');
        if (!cell || cell.getAttribute('data-holiday') === '1') {
            return null;
        }
        var ymd = pcDragYmd(cell.getAttribute('data-date'));
        return {type: 'day', cell: cell, date: ymd, label: pcDragDateLabel(ymd)};
    }

    // A patient dropped on a Visit List joins it (a block is never put on one).
    var block = source.kind !== 'block' ? under.closest('.event_visit_list') : null;
    var add = block ? block.querySelector('.visit-list-add') : null;
    if (block && add) {
        var rows = pcDragShownRows(block, source.kind === 'row' ? source.element : null);
        var index = rows.length;
        for (var i = 0; i < rows.length; i++) {
            var box = rows[i].getBoundingClientRect();
            if (y < box.top + box.height / 2) {
                index = i;
                break;
            }
        }
        var title = block.querySelector('.visit-list-title');
        var listName = title ? title.textContent.trim() : '';
        return {
            type: 'list',
            block: block,
            before: rows[index] || null,
            after: index > 0 && index === rows.length ? rows[index - 1] : null,
            date: pcDragYmd(add.getAttribute('data-date')),
            time: pcDragPad(add.getAttribute('data-hour')) + ':' + pcDragPad(add.getAttribute('data-minute')),
            provider: add.getAttribute('data-provider'),
            position: index + 1,
            label: (text.toList || '%1$s, #%2$s').replace('%1$s', listName).replace('%2$s', String(index + 1))
        };
    }

    var column = under.closest('td.schedule[date][provider]');
    var day = column ? column.querySelector('.calendar_day') : null;
    if (!column || !day || column.getAttribute('data-holiday') === '1') {
        return null;
    }
    var times = pcDragTimes(column);
    if (times.length === 0) {
        return null;
    }
    var top = day.getBoundingClientRect().top;
    var slot = source.kind === 'row'
        ? Math.floor((y - top) / slotHeight)
        : Math.round((y - grab - top) / slotHeight);
    slot = Math.max(0, Math.min(times.length - 1, slot));
    var slots = source.kind === 'row'
        ? 1
        : Math.max(1, Math.round(source.element.getBoundingClientRect().height / slotHeight));
    var time = times[slot].getAttribute('data-time');
    var date = pcDragYmd(column.getAttribute('date'));
    var provider = column.getAttribute('provider');
    var parts = [pcDragTimeLabel(time, twelveHour)];
    if (provider !== data.change.provider) {
        parts.push(pcDragProviderName(column));
    }
    if (date !== data.reschedule.from) {
        parts.push(pcDragDateLabel(date));
    }
    return {
        type: 'grid', column: column, day: day, date: date, time: time, provider: provider,
        slot: slot, slots: slots, label: parts.filter(Boolean).join(', ')
    };
}

/**
 * The request a drop makes, and the one that undoes it: {request, undo, changesDate}.
 * request and undo are {move: {...}} (the grid's move: eid, from, fromTime, fromProvider, to,
 * time, provider, position) or {reschedule: {eid, from, to}} (the month's date move).
 */
function pcDragRequests(source, target) {
    var data = source.data;
    var eid = data.reschedule.eid;
    var from = data.reschedule.from;
    if (target.type === 'day') {
        return {
            request: {reschedule: {eid: eid, from: from, to: target.date}},
            undo: {reschedule: {eid: eid, from: target.date, to: from}},
            changesDate: target.date !== from
        };
    }
    var shownTime = source.kind === 'row' ? '' : data.change.time;
    var toList = target.type === 'list';
    var request = {
        eid: eid, from: from, fromTime: shownTime, fromProvider: data.change.provider,
        to: target.date, time: target.time, provider: target.provider, position: toList ? String(target.position) : ''
    };
    // The length a timed appointment showed: Undo gives it that length back from a list, so
    // the drop is refused if someone has changed it since.
    var length = parseInt(data.change.duration, 10);
    if (source.kind !== 'row' && length >= 0) {
        request.fromDuration = String(length);
    }
    // Back where it was: to its time on the grid, or to its place on its list.
    var home = {time: data.change.time, position: ''};
    if (source.kind === 'row') {
        var add = source.block ? source.block.querySelector('.visit-list-add') : null;
        // A patient with no Order # yet goes back last, after whoever is on the list when Undo
        // is saved. With no position at all, Undo would leave it on the grid at the block's start.
        home = {
            time: add ? pcDragPad(add.getAttribute('data-hour')) + ':' + pcDragPad(add.getAttribute('data-minute')) : '',
            position: data.change.order || 'last'
        };
    }
    var undo = {
        eid: eid, from: target.date, fromTime: toList ? '' : target.time, fromProvider: target.provider,
        to: from, time: home.time, provider: data.change.provider, position: home.position
    };
    // A timed appointment put on a list loses its length there: Undo gives it back, rather
    // than the category's default length a patient taken off a list gets. A list always saves
    // no length, so Undo is refused if someone has given the patient one since.
    if (source.kind !== 'row' && toList) {
        undo.fromDuration = '0';
        if (length > 0) {
            undo.duration = String(length);
        }
    }
    return {request: {move: request}, undo: {move: undo}, changesDate: target.date !== from};
}

/**
 * Whether a drop asks before it saves. confirm is the user's setting: 'never', 'always', or
 * 'date_or_provider' (the default, also for anything else): when the drop changes the date or
 * the provider. A new place on the same day's list, or a new time, saves at once.
 */
function pcDragAsks(confirm, source, target) {
    if (confirm === 'always') {
        return true;
    }
    if (confirm === 'never') {
        return false;
    }
    var data = source.data;
    if (target.date !== data.reschedule.from) {
        return true;
    }
    return target.type !== 'day' && String(target.provider) !== String(data.change.provider);
}

// Whether a drop would leave the source where it is.
function pcDragIsHome(source, target) {
    var data = source.data;
    if (target.type === 'day') {
        return target.date === data.reschedule.from;
    }
    var sameDay = target.date === data.reschedule.from && target.provider === data.change.provider;
    if (target.type === 'list') {
        return source.kind === 'row' && sameDay && target.block === source.block
            && String(target.position) === String(data.change.order);
    }
    return source.kind !== 'row' && sameDay && target.time === data.change.time;
}

/**
 * Sets up dragging in root (the document, or a redrawn grid: listeners are on the document,
 * so a redrawn grid needs nothing). config:
 *   view: 'day', 'week' or 'month'; slotHeight: px of one time slot;
 *   confirm: 'never', 'date_or_provider' or 'always' (see pcDragAsks);
 *   twelveHour: show times as 9:15am rather than 09:15;
 *   move(request), reschedule(request): post it (request.check: only check it; request.anyway:
 *     save despite a warning; request.sure: the answer to a Visit List block on a past date
 *     moving to another date or provider), resolving to {saved, reason, confirm}
 *     ({allowed: true} for a check that would save);
 *   moved(): redraw the calendar after a save (may return a promise);
 *   hideHover(): close the hover box;
 *   text: {toList, ask, move, moving, moved, undo, undoMove, undone, anyway, cancel, close,
 *          failed: {reason: text}, failedOther, failedUndo}
 * Returns {cancel, closeMessage}: cancel a drag under way, and close the message after a move.
 */
function pcSetUpDragDrop(root, config) {
    var doc = root.ownerDocument || root;
    var text = config.text || {};
    // The appointment the messages are about (its patient's name, or the block's), shown above them.
    var subject = '';
    var failed = text.failed || {};
    var view = config.view;
    var slotHeight = config.slotHeight || 20;

    var press = null;   // {source, pointerId, x, y, touch, timer}
    var drag = null;    // {source, pointerId, grab, target, ghost, marker}
    var toast = null;
    var toastTimer = null;
    var asking = false;  // the message is a question (Escape answers Cancel)
    var busy = false;

    var clearMarks = function () {
        doc.querySelectorAll('.pc-drop-list, .pc-drop-before, .pc-drop-after, .pc-drop-day').forEach(function (element) {
            element.classList.remove('pc-drop-list', 'pc-drop-before', 'pc-drop-after', 'pc-drop-day');
        });
        if (drag && drag.marker) {
            drag.marker.remove();
            drag.marker = null;
        }
    };

    var mark = function (target) {
        clearMarks();
        if (!target) {
            return;
        }
        if (target.type === 'day') {
            target.cell.classList.add('pc-drop-day');
        } else if (target.type === 'list') {
            target.block.classList.add('pc-drop-list');
            if (target.before) {
                target.before.classList.add('pc-drop-before');
            } else if (target.after) {
                target.after.classList.add('pc-drop-after');
            }
        } else {
            var marker = doc.createElement('div');
            marker.className = 'pc-drop-slot';
            marker.style.top = (target.slot * slotHeight) + 'px';
            marker.style.height = (target.slots * slotHeight) + 'px';
            marker.textContent = target.label;
            target.day.appendChild(marker);
            drag.marker = marker;
        }
    };

    var endDrag = function () {
        clearMarks();
        if (drag) {
            if (drag.ghost) {
                drag.ghost.remove();
            }
            drag.source.element.classList.remove('pc-dragging');
            try {
                drag.source.element.releasePointerCapture(drag.pointerId);
            } catch {
                // Not captured (a synthetic event, or the element was redrawn).
            }
        }
        doc.body.classList.remove('pc-drag-active');
        drag = null;
    };

    var endPress = function () {
        if (press && press.timer) {
            clearTimeout(press.timer);
        }
        press = null;
    };

    var cancel = function () {
        endPress();
        endDrag();
    };

    // Starts dragging; the pointer is at (x, y) now and was pressed at press.x, press.y.
    var start = function (x, y) {
        var source = press.source;
        var pointerId = press.pointerId;
        var pressedAt = press.y;
        endPress();
        if (config.hideHover) {
            config.hideHover();
        }
        var selection = doc.getSelection ? doc.getSelection() : null;
        if (selection) {
            selection.removeAllRanges();
        }
        var ghost = doc.createElement('div');
        ghost.className = 'pc-drag-ghost';
        ghost.setAttribute('aria-hidden', 'true');
        doc.body.appendChild(ghost);
        var box = source.element.getBoundingClientRect();
        // Where on the appointment it was taken, so its top lands where the pointer puts it.
        drag = {source: source, pointerId: pointerId, grab: pressedAt - box.top, target: null, ghost: ghost, marker: null};
        source.element.classList.add('pc-dragging');
        doc.body.classList.add('pc-drag-active');
        try {
            source.element.setPointerCapture(pointerId);
        } catch {
            // Synthetic events have no active pointer to capture.
        }
        follow(x, y);
    };

    var follow = function (x, y) {
        var heading = drag.source.data.heading || '';
        var target = pcDragTarget(doc, drag.source, view, x, y, drag.grab, slotHeight, text, !!config.twelveHour);
        if (target && pcDragIsHome(drag.source, target)) {
            target = null;
        }
        drag.target = target;
        mark(target);
        drag.ghost.textContent = target ? heading + ' → ' + target.label : heading;
        // Beside the pointer, or before it where the window ends.
        var width = drag.ghost.offsetWidth;
        var height = drag.ghost.offsetHeight;
        var page = doc.documentElement;
        var left = x + 12 + width > page.clientWidth ? x - 12 - width : x + 12;
        var top = y + 12 + height > page.clientHeight ? y - 12 - height : y + 12;
        drag.ghost.style.left = Math.max(0, left) + 'px';
        drag.ghost.style.top = Math.max(0, top) + 'px';
    };

    var closeToast = function () {
        if (toastTimer) {
            clearTimeout(toastTimer);
            toastTimer = null;
        }
        if (toast) {
            toast.remove();
            toast = null;
        }
        asking = false;
    };

    // The mark at the start of a message, by its tone.
    var TONE_ICONS = {
        working: 'fa fa-spinner fa-spin',
        done: 'fa fa-check-circle',
        question: 'fa fa-question-circle',
        warning: 'fa fa-exclamation-triangle',
        failed: 'fa fa-times-circle'
    };

    // A message at the foot of the page, under the name of the appointment it is about, with
    // buttons: [{label, action, primary}]. tone: working, done, question, warning or failed.
    var say = function (message, buttons, lasts, tone) {
        closeToast();
        tone = TONE_ICONS[tone] ? tone : 'done';
        toast = doc.createElement('div');
        toast.className = 'pc-drag-toast pc-drag-toast-' + tone;
        toast.setAttribute('role', 'status');
        toast.setAttribute('aria-live', 'polite');
        var icon = doc.createElement('i');
        icon.className = 'pc-drag-toast-icon ' + TONE_ICONS[tone];
        icon.setAttribute('aria-hidden', 'true');
        toast.appendChild(icon);
        var body = doc.createElement('div');
        body.className = 'pc-drag-toast-body';
        if (subject) {
            var title = doc.createElement('div');
            title.className = 'pc-drag-toast-title';
            title.textContent = subject;
            body.appendChild(title);
        }
        var line = doc.createElement('div');
        line.className = 'pc-drag-toast-text';
        line.textContent = message;
        body.appendChild(line);
        toast.appendChild(body);
        if (buttons && buttons.length) {
            var actions = doc.createElement('div');
            actions.className = 'pc-drag-toast-actions';
            buttons.forEach(function (button) {
                var element = doc.createElement('button');
                element.type = 'button';
                element.className = 'btn btn-sm ' + (button.primary ? 'btn-primary' : 'btn-outline-secondary');
                element.textContent = button.label;
                element.addEventListener('click', button.action);
                actions.appendChild(element);
            });
            toast.appendChild(actions);
        }
        var close = doc.createElement('button');
        close.type = 'button';
        close.className = 'pc-drag-toast-close';
        close.setAttribute('aria-label', text.close || 'Close');
        close.textContent = '×';
        close.addEventListener('click', closeToast);
        toast.appendChild(close);
        doc.body.appendChild(toast);
        if (lasts) {
            toastTimer = setTimeout(closeToast, lasts);
        }
        return toast;
    };

    // A question at the foot of the page. Its first button has the focus, so Enter answers
    // it; Escape answers Cancel.
    var ask = function (message, buttons, tone) {
        var question = say(message, buttons, 0, tone || 'question');
        question.setAttribute('role', 'alertdialog');
        question.setAttribute('aria-label', subject ? subject + ': ' + message : message);
        asking = true;
        var first = question.querySelector('button');
        if (first) {
            // The question is fixed at the foot of the page: the calendar stays where it is.
            first.focus({preventScroll: true});
        }
        return question;
    };

    var reasonText = function (answer, fallback, messages) {
        var reason = answer && typeof answer.reason === 'string' ? answer.reason : '';
        return messages[reason] || fallback;
    };

    // Posts a request with the answers given so far ({anyway, sure}); a promise of the answer.
    // A post that throws is a failed request, so it can't leave dragging held back.
    var post = function (request, answers, check) {
        var flags = {anyway: !!answers.anyway, sure: !!answers.sure, check: !!check};
        return new Promise(function (resolve) {
            resolve(request.move
                ? config.move(Object.assign({}, request.move, flags))
                : config.reschedule(Object.assign({}, request.reschedule, flags)));
        });
    };

    var redraw = function () {
        return Promise.resolve(config.moved ? config.moved() : null);
    };

    var release = function () {
        busy = false;
    };

    // What a save or a check answered, when it didn't save: a warning asks whether to save
    // anyway (after question, when the drop was asking already), a refusal says why. A yes to
    // a past block's question (sure) is its own answer: it doesn't pass the other warnings.
    var refused = function (answer, request, fallback, messages, done, answers, question) {
        if (answer && answer.confirm) {
            release();
            var warning = reasonText(answer, fallback, messages);
            var next = {anyway: answers.anyway, sure: answers.sure};
            next[answer.reason === 'past_block' || answer.reason === 'past_block_provider' ? 'sure' : 'anyway'] = true;
            ask(question ? question + ' ' + warning : warning, [
                {label: text.anyway || 'Use it anyway', primary: true, action: function () { save(request, fallback, messages, done, next); }},
                {label: text.cancel || 'Cancel', action: closeToast}
            ], 'warning');
            return null;
        }
        say(reasonText(answer, fallback, messages), [], 0, 'failed');
        // Someone else changed it: show it as it is now.
        return answer && answer.reason === 'changed' ? redraw().then(release, release) : release();
    };

    // Saves a request. done() follows a save. messages are the texts of the reasons a save is
    // refused. No other drag starts until the save and the redraw after it are over; a
    // question doesn't hold one back.
    var save = function (request, fallback, messages, done, answers) {
        busy = true;
        say(text.moving || 'Moving...', [], 0, 'working');
        return post(request, answers, false).then(function (answer) {
            if (answer && answer.saved) {
                return redraw().then(function () {
                    release();
                    done();
                }, release);
            }
            return refused(answer, request, fallback, messages, done, answers);
        }, function () {
            release();
            say(fallback, [], 0, 'failed');
        });
    };

    // Asks question before saving: checks the request first, so a warning (or a refusal)
    // comes with the question rather than after it.
    var askFirst = function (request, question, fallback, messages, done) {
        // An earlier question's buttons go before this check starts, so they can't start a
        // save while it runs.
        closeToast();
        busy = true;
        return post(request, {anyway: false, sure: false}, true).then(function (answer) {
            if (answer && answer.allowed) {
                release();
                ask(question, [
                    {label: text.move || 'Move', primary: true, action: function () { save(request, fallback, messages, done, {anyway: false, sure: false}); }},
                    {label: text.cancel || 'Cancel', action: closeToast}
                ]);
                return null;
            }
            return refused(answer, request, fallback, messages, done, {anyway: false, sure: false}, question);
        }, function () {
            release();
            say(fallback, [], 0, 'failed');
        });
    };

    var drop = function (source, target) {
        var requests = pcDragRequests(source, target);
        var label = target.label;
        subject = source.data.heading || '';
        // Another date starts it again with no status or confirmation, which an undo doesn't
        // put back.
        var change = source.data.change;
        var clearsStatus = requests.changesDate
            && ((!!change.status && change.status !== '-') || !!change.confirmation);
        // A block is held back by a patient on it who has been seen.
        var messages = source.kind === 'block' && failed.seen_block ? Object.assign({}, failed, {seen: failed.seen_block}) : failed;
        var fallback = text.failedOther || 'The appointment was not moved.';
        var done = function () {
            say((text.moved || 'Moved to %s.').replace('%s', label), [{
                label: clearsStatus ? (text.undoMove || 'Undo (the status and confirmation are not put back)') : (text.undo || 'Undo'),
                action: function () {
                    // Back where it was, which needs no asking about the schedule (the server
                    // lets only users who may save despite a warning do so); a block on a past
                    // date is still asked about.
                    save(requests.undo, text.failedUndo || 'The move was not undone.', messages, function () {
                        say(text.undone || 'Move undone.', [], PC_DRAG_UNDONE_MS);
                    }, {anyway: true, sure: false});
                }
            }]);
        };
        if (!pcDragAsks(config.confirm, source, target)) {
            save(requests.request, fallback, messages, done, {anyway: false, sure: false});
            return;
        }
        var question = (text.ask || 'Move to %s?').replace('%s', label);
        askFirst(requests.request, question, fallback, messages, done);
    };

    // What can be dragged shows the hand over all of it, not only over its links. It is marked
    // as the pointer comes over it, so a redrawn calendar needs nothing.
    doc.addEventListener('pointerover', function (e) {
        if (drag || (!root.contains(e.target) && root !== doc)) {
            return;
        }
        var source = pcDragSource(e.target, view);
        if (source && !source.element.classList.contains('pc-draggable')) {
            source.element.classList.add('pc-draggable');
        }
    });

    doc.addEventListener('pointerdown', function (e) {
        if (busy || drag || press || !e.isPrimary || (e.pointerType === 'mouse' && e.button !== 0)) {
            return;
        }
        if (!root.contains(e.target) && root !== doc) {
            return;
        }
        var source = pcDragSource(e.target, view);
        if (!source) {
            return;
        }
        var touch = e.pointerType === 'touch' || e.pointerType === 'pen';
        press = {source: source, pointerId: e.pointerId, x: e.clientX, y: e.clientY, at: Date.now(), touch: touch, timer: null};
        if (touch) {
            var at = {x: e.clientX, y: e.clientY};
            press.timer = setTimeout(function () {
                if (press) {
                    start(at.x, at.y);
                }
            }, PC_DRAG_TOUCH_DELAY);
        }
    });

    doc.addEventListener('pointermove', function (e) {
        if (drag && e.pointerId === drag.pointerId) {
            e.preventDefault();
            follow(e.clientX, e.clientY);
            return;
        }
        if (!press || e.pointerId !== press.pointerId) {
            return;
        }
        var distance = Math.hypot(e.clientX - press.x, e.clientY - press.y);
        if (press.touch) {
            // Moving before the rest is a swipe: the page scrolls.
            if (distance > PC_DRAG_TOUCH_SLOP) {
                endPress();
            }
            return;
        }
        if (distance >= PC_DRAG_THRESHOLD && Date.now() - press.at >= PC_DRAG_MOUSE_DELAY) {
            start(e.clientX, e.clientY);
        }
    });

    // A finger that is dragging must not scroll the page (touch events can stop that; pointer
    // events can't once the touch has begun).
    doc.addEventListener('touchmove', function (e) {
        if (drag) {
            e.preventDefault();
        }
    }, {passive: false});

    doc.addEventListener('pointerup', function (e) {
        if (press && e.pointerId === press.pointerId) {
            endPress();
            return;
        }
        if (!drag || e.pointerId !== drag.pointerId) {
            return;
        }
        // Where it is let go, which the last move may not have reached.
        follow(e.clientX, e.clientY);
        var source = drag.source;
        var target = drag.target;
        endDrag();
        // The click that ends a drag is not a click on what is under it.
        var swallow = function (click) {
            click.stopPropagation();
            click.preventDefault();
        };
        doc.addEventListener('click', swallow, true);
        setTimeout(function () {
            doc.removeEventListener('click', swallow, true);
        }, 0);
        if (target) {
            drop(source, target);
        }
    });

    doc.addEventListener('pointercancel', function (e) {
        if ((press && e.pointerId === press.pointerId) || (drag && e.pointerId === drag.pointerId)) {
            cancel();
        }
    });

    doc.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') {
            return;
        }
        if (drag) {
            e.preventDefault();
            cancel();
        } else if (asking) {
            e.preventDefault();
            closeToast();
        }
    });

    // The browser's own drag of a link or its text (the patient's name) would take the pointer.
    doc.addEventListener('dragstart', function (e) {
        if (press || drag) {
            e.preventDefault();
        }
    });

    // A long press opens the browser's menu on some touch screens; not while dragging.
    doc.addEventListener('contextmenu', function (e) {
        if (drag || (press && press.touch)) {
            e.preventDefault();
        }
    });

    return {cancel: cancel, closeMessage: closeToast};
}
