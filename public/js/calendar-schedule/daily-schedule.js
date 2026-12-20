/**
 * The schedule windows (templates/calendar/schedule/daily.html.twig and total.html.twig): each
 * patient's lines take the appointment status color (where the template gives one), the time (or a double-click on the patient's lines) opens
 * the appointment dialog, the name opens the patient, and Print prints the page. A category,
 * status or comment shown as a button changes in place: a click turns a category or status into a
 * list of its choices, and picking one saves it; a click turns the comment into a text box, and
 * Enter (or leaving the box) saves it; the follow-up interval works the same way. A Visit List patient dragged onto another patient on the
 * same list takes that patient's place. Each saves through the calendar's change endpoint (the
 * one the hover box uses). The schedule reloads after the dialog closes or a change is saved, so
 * a change shows at once.
 *
 * The script finds what to wire up by these attributes only, never by class, so any template
 * that writes them gets the same behavior (classes are for the stylesheet):
 *   data-oe-schedule                 the schedule; it also carries data-webroot and data-text-*
 *   data-oe-appointment="pc_eid"     one appointment's lines, with data-oe-date (Y-m-d) and
 *                                    data-oe-status-color (its lines' background)
 *   data-oe-open="appointment"       opens the appointment dialog (inside an appointment)
 *   data-oe-open="patient"           opens the patient in data-oe-pid
 *   data-oe-edit="field"             changes the field in place: category, status, comment or
 *                                    followup (the follow-up interval)
 *   data-oe-drag="list pc_eid"       on an appointment: a Visit List patient that drags to another
 *                                    place on that list, with data-oe-order (its Order #)
 *   data-oe-print                    prints the page
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** The tab the patient dashboard opens in, as the patient finder uses. */
export const PATIENT_TAB = 'pat';

/** The longest comment the endpoint takes (AppointmentChange::MAX_COMMENT). */
export const MAX_COMMENT = 1000;

/**
 * The values typed into a text box rather than picked from a list, with the most characters each
 * takes: the comment, and the follow-up interval (pc_followup_interval, varchar(64)).
 */
export const TYPED_FIELDS = { comment: MAX_COMMENT, followup: 64 };

/**
 * The appointment dialog's URL for an appointment on a date.
 *
 * @param {string} webroot OpenEMR's web root
 * @param {string} eventId the appointment's pc_eid
 * @param {string} dateYmd the date it is on, Y-m-d
 * @returns {string}
 */
export function appointmentUrl(webroot, eventId, dateYmd) {
    return webroot + '/interface/main/calendar/add_edit_event.php?' + new URLSearchParams({
        date: dateYmd.replace(/-/g, ''),
        eid: eventId,
        prov: '0',
    }).toString();
}

/**
 * The patient dashboard's URL. Switching patients from a link needs the CSRF token.
 *
 * @param {string} webroot OpenEMR's web root
 * @param {string} pid the patient's pid
 * @param {string} csrf the session's CSRF token
 * @returns {string}
 */
export function patientUrl(webroot, pid, csrf) {
    return webroot + '/interface/patient_file/summary/demographics.php?' + new URLSearchParams({
        set_pid: pid,
        csrf_token_form: csrf,
    }).toString();
}

/**
 * The session's CSRF token: the tab shell's, or, when the schedule has a window of its own (no
 * tab shell above it), the one the page carries on its data-oe-schedule root as data-csrf.
 *
 * @param {Window} win the schedule's window
 * @returns {string}
 */
export function csrfToken(win) {
    const top = win.top;
    if (top && typeof top.csrf_token_js === 'string' && top.csrf_token_js !== '') {
        return top.csrf_token_js;
    }
    const root = win.document ? win.document.querySelector('[data-oe-schedule]') : null;
    return (root && root.getAttribute('data-csrf')) || '';
}

/**
 * Opens a patient in the patient tab, or in this window outside the tabbed layout.
 *
 * @param {string} webroot OpenEMR's web root
 * @param {string} pid the patient's pid
 * @param {Window} win the schedule's window
 */
export function openPatient(webroot, pid, win) {
    const top = win.top;
    if (top && typeof top.restoreSession === 'function') {
        top.restoreSession();
    }
    const url = patientUrl(webroot, pid, csrfToken(win));
    if (top && typeof top.navigateTab === 'function') {
        top.navigateTab(url, PATIENT_TAB, () => {
            if (typeof top.activateTabByName === 'function') {
                top.activateTabByName(PATIENT_TAB, true);
            }
        });
    } else {
        win.location.href = url;
    }
}

/**
 * Posts a change request to the calendar's endpoint, as the hover box does; resolves to its JSON
 * answer, or {saved: false, reason: ''} when the answer isn't JSON.
 *
 * @param {Window} win the schedule's window
 * @param {string} webroot OpenEMR's web root
 * @param {Record<string, string>} fields the request's fields
 * @returns {Promise<object>}
 */
export function postChange(win, webroot, fields) {
    const top = win.top;
    if (top && typeof top.restoreSession === 'function') {
        top.restoreSession();
    }
    return win.fetch(webroot + '/interface/main/calendar/index.php', {
        method: 'POST',
        credentials: 'same-origin',
        body: new URLSearchParams(Object.assign({ csrf_token_form: csrfToken(win), pc_change: '1' }, fields)),
    }).then((response) => response.json().catch(() => ({ saved: false, reason: '' })));
}

/**
 * Saves a change, asking once when the endpoint says it needs a "use it anyway"; reloads when it
 * is saved, and otherwise tells the user and reloads.
 *
 * @param {object} ctx {win, webroot, text: {failed, anyway, tooLong}}
 * @param {Record<string, string>} fields eid, field, expect and value
 * @returns {Promise<void>}
 */
export function saveChange(ctx, fields) {
    const { win, webroot, text } = ctx;
    const send = (anyway) => postChange(win, webroot, Object.assign({}, fields, {
        anyway: anyway ? '1' : '', sure: anyway ? '1' : '',
    })).then((result) => {
        if (result && result.saved) {
            win.location.reload();
        } else if (result && result.confirm && !anyway && win.confirm(text.anyway)) {
            return send(true);
        } else {
            win.alert(result && result.reason === 'too_long' && text.tooLong ? text.tooLong : text.failed);
            win.location.reload();
        }
        return undefined;
    }, () => {
        win.alert(text.failed);
        win.location.reload();
    });
    return send(false);
}

/**
 * Turns a category, status, comment or follow-up button into its editor: a list of choices, or
 * for the comment and follow-up a text box. Picking a choice saves it; the text box saves on Enter
 * or when it is left. Escape (or leaving an unchanged one) puts the button back.
 *
 * @param {HTMLButtonElement} button the value's button (data-oe-edit: category, status, comment or followup)
 * @param {string} eventId the appointment's pc_eid
 * @param {object} ctx {win, webroot, text: {refused, failed, anyway, tooLong}}
 */
export function editInPlace(button, eventId, ctx) {
    const { win, webroot, text } = ctx;
    const field = button.dataset.oeEdit || '';
    const doc = button.ownerDocument;
    const typed = Object.prototype.hasOwnProperty.call(TYPED_FIELDS, field);
    postChange(win, webroot, { eid: eventId, field, options: '1' }).then((answer) => {
        if (!answer || typeof answer.current !== 'string' || (!typed && !Array.isArray(answer.options))) {
            win.alert(text.refused);
            win.location.reload();
            return;
        }
        let editor;
        if (typed) {
            editor = doc.createElement('input');
            editor.type = 'text';
            editor.className = 'daily-schedule-comment-input';
            editor.maxLength = TYPED_FIELDS[field];
            editor.value = answer.current;
        } else {
            editor = doc.createElement('select');
            editor.className = 'daily-schedule-choices';
            answer.options.forEach((option) => {
                const item = doc.createElement('option');
                item.value = option.value;
                item.textContent = option.label || option.text || option.value;
                item.selected = option.value === answer.current;
                editor.appendChild(item);
            });
        }
        editor.setAttribute('aria-label', button.getAttribute('aria-label') || field);
        // Selecting text in the box would otherwise drag a Visit List patient's whole lines.
        const holder = button.closest('[draggable="true"]');
        if (holder) {
            holder.setAttribute('draggable', 'false');
        }
        let done = false;
        const restore = () => {
            if (!done) {
                done = true;
                editor.replaceWith(button);
                if (holder) {
                    holder.setAttribute('draggable', 'true');
                }
                button.focus();
            }
        };
        const save = () => {
            if (done) {
                return;
            }
            if ((typed ? editor.value.trim() : editor.value) === answer.current) {
                restore();
                return;
            }
            done = true;
            editor.disabled = true;
            saveChange(ctx, { eid: eventId, field, expect: answer.current, value: editor.value });
        };
        if (typed) {
            editor.addEventListener('keydown', (event) => {
                // Enter or Escape that confirms or cancels an IME candidate belongs to the IME.
                if (event.isComposing || event.keyCode === 229) {
                    return;
                }
                if (event.key === 'Enter') {
                    event.preventDefault();
                    save();
                } else if (event.key === 'Escape') {
                    restore();
                }
            });
            editor.addEventListener('blur', save);
        } else {
            editor.addEventListener('change', save);
            editor.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') {
                    restore();
                }
            });
            editor.addEventListener('blur', restore);
        }
        button.replaceWith(editor);
        editor.focus();
        if (typed) {
            editor.select();
        }
    }, () => {
        win.alert(text.failed);
        win.location.reload();
    });
}

/**
 * Where a dragged Visit List patient lands when dropped on another: it takes that patient's
 * Order #, and the line marking the drop goes on the side it will end up on.
 *
 * @param {number} fromOrder the dragged patient's Order #
 * @param {number} toOrder the Order # of the patient it is dropped on
 * @returns {{position: number, side: 'before'|'after'}|null} null when it would not move
 */
export function dropPlace(fromOrder, toOrder) {
    if (!Number.isInteger(fromOrder) || !Number.isInteger(toOrder) || fromOrder === toOrder) {
        return null;
    }
    return { position: toOrder, side: toOrder < fromOrder ? 'before' : 'after' };
}

/**
 * Lets a Visit List patient be dragged onto another patient on the same list, taking that
 * patient's place; the others on the list move to make room (the endpoint's Order # change).
 *
 * @param {Element} root the schedule
 * @param {object} ctx {win, webroot, text}
 */
export function setUpVisitListDrag(root, ctx) {
    const marks = ['daily-schedule-drop-before', 'daily-schedule-drop-after'];
    let dragged = null;
    const clearMarks = () => {
        root.querySelectorAll('.' + marks.join(', .')).forEach((group) => group.classList.remove(...marks));
    };
    const placeOn = (group) => {
        // The same list on the same date: a repeating Visit List block keeps its event ID on every
        // date, and the endpoint can only renumber the dragged appointment's own date.
        if (!dragged || group === dragged || group.dataset.oeDrag !== dragged.dataset.oeDrag
            || group.dataset.oeDate !== dragged.dataset.oeDate) {
            return null;
        }
        return dropPlace(Number(dragged.dataset.oeOrder), Number(group.dataset.oeOrder));
    };
    root.querySelectorAll('[data-oe-appointment][data-oe-drag]').forEach((group) => {
        group.setAttribute('draggable', 'true');
        group.addEventListener('dragstart', (event) => {
            dragged = group;
            group.classList.add('daily-schedule-dragging');
            if (event.dataTransfer) {
                event.dataTransfer.effectAllowed = 'move';
                event.dataTransfer.setData('text/plain', group.dataset.oeAppointment || '');
            }
        });
        group.addEventListener('dragend', () => {
            group.classList.remove('daily-schedule-dragging');
            dragged = null;
            clearMarks();
        });
        group.addEventListener('dragover', (event) => {
            const place = placeOn(group);
            if (!place) {
                return;
            }
            event.preventDefault();
            if (event.dataTransfer) {
                event.dataTransfer.dropEffect = 'move';
            }
            if (!group.classList.contains('daily-schedule-drop-' + place.side)) {
                clearMarks();
                group.classList.add('daily-schedule-drop-' + place.side);
            }
        });
        group.addEventListener('dragleave', (event) => {
            if (!(event.relatedTarget instanceof Node) || !group.contains(event.relatedTarget)) {
                group.classList.remove(...marks);
            }
        });
        group.addEventListener('drop', (event) => {
            const place = placeOn(group);
            const source = dragged;
            clearMarks();
            if (!place || !source) {
                return;
            }
            event.preventDefault();
            source.classList.remove('daily-schedule-dragging');
            dragged = null;
            saveChange(ctx, {
                eid: source.dataset.oeAppointment || '', field: 'order', expect: source.dataset.oeOrder || '', value: String(place.position),
            });
        });
    });
}

/**
 * Black or white, whichever reads better on a background color given as rgb()/rgba() (as a
 * browser reports a color it was given) or #rgb/#rrggbb; '' when the color isn't one of those,
 * so the theme's own text color stays.
 *
 * @param {string} color the background color
 * @returns {string}
 */
export function readableTextColor(color) {
    let channels = null;
    const rgb = /^rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)/i.exec(color);
    if (rgb) {
        channels = [rgb[1], rgb[2], rgb[3]].map(Number);
    } else {
        const hex = /^#([0-9a-f]{3}|[0-9a-f]{6})$/i.exec(color.trim());
        if (hex) {
            const digits = hex[1].length === 3 ? hex[1].replace(/./g, '$&$&') : hex[1];
            channels = [0, 2, 4].map((at) => parseInt(digits.slice(at, at + 2), 16));
        }
    }
    if (!channels) {
        return '';
    }
    // Relative luminance (WCAG); black text wins above about 0.179.
    const [r, g, b] = channels.map((value) => {
        const c = value / 255;
        return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
    });
    return 0.2126 * r + 0.7152 * g + 0.0722 * b > 0.179 ? '#000' : '#fff';
}

/**
 * Wires up the schedule.
 *
 * @param {Document} doc the schedule page
 * @param {Window} win its window
 */
export function initDailySchedule(doc, win) {
    const root = doc.querySelector('[data-oe-schedule]');
    if (!root) {
        return;
    }
    const webroot = root.dataset.webroot || '';

    // The color comes from the appointment status list; CalendarRenderDataBuilder::sanitizeCssColor()
    // already dropped anything that isn't a plain CSS color.
    root.querySelectorAll('[data-oe-appointment][data-oe-status-color]').forEach((group) => {
        if (group.dataset.oeStatusColor) {
            group.querySelectorAll('tr').forEach((row) => {
                row.style.backgroundColor = group.dataset.oeStatusColor;
                // The Dark theme's light text would be lost on a pale status color, and the
                // Light theme's dark text on a dark one.
                const textColor = readableTextColor(row.style.backgroundColor || group.dataset.oeStatusColor);
                if (textColor) {
                    row.style.color = textColor;
                }
            });
        }
    });

    // The reload after the dialog closes: dlgopen() calls window[onClosed]().
    win.dailyScheduleReload = () => win.location.reload();

    const openAppointment = (group) => {
        if (win.top && typeof win.top.restoreSession === 'function') {
            win.top.restoreSession();
        }
        win.dlgopen(
            appointmentUrl(webroot, group.dataset.oeAppointment || '', group.dataset.oeDate || ''),
            '_blank',
            780,
            650,
            '',
            '',
            { onClosed: 'dailyScheduleReload' }
        );
    };
    const text = {
        refused: root.dataset.textRefused || '',
        failed: root.dataset.textFailed || '',
        anyway: root.dataset.textAnyway || '',
        tooLong: root.dataset.textTooLong || '',
    };
    root.querySelectorAll('[data-oe-appointment]').forEach((group) => {
        group.querySelectorAll('[data-oe-open="appointment"]').forEach((button) => {
            button.addEventListener('click', () => openAppointment(group));
        });
        group.querySelectorAll('[data-oe-edit]').forEach((button) => {
            button.addEventListener('click', () => editInPlace(button, group.dataset.oeAppointment || '', { win, webroot, text }));
        });
        // As on the calendar, a double-click opens the appointment; the name and the values that
        // change in place keep their own clicks.
        group.addEventListener('dblclick', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (!target || !target.closest('[data-oe-open], [data-oe-edit], .daily-schedule-choices, .daily-schedule-comment-input')) {
                openAppointment(group);
            }
        });
    });
    setUpVisitListDrag(root, { win, webroot, text });
    root.querySelectorAll('[data-oe-open="patient"]').forEach((button) => {
        button.addEventListener('click', () => openPatient(webroot, button.dataset.oePid || '', win));
    });
    root.querySelectorAll('[data-oe-print]').forEach((button) => {
        button.addEventListener('click', () => win.print());
    });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initDailySchedule(document, window);
}
