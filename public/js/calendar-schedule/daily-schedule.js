/**
 * The Daily Schedule window (templates/calendar/schedule/daily.html.twig): each patient's lines
 * take the appointment status color, the time (or a double-click on the patient's lines) opens
 * the appointment dialog, the name opens the patient, and Print prints the page. A category or
 * status shown as a button changes in place: a click turns it into a list of its choices, and
 * picking one saves it through the calendar's change endpoint (the one the hover box uses). The
 * schedule reloads after the dialog closes or a change is saved, so a change shows at once.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/** The tab the patient dashboard opens in, as the patient finder uses. */
export const PATIENT_TAB = 'pat';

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
    const url = patientUrl(webroot, pid, (top && top.csrf_token_js) || '');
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
        body: new URLSearchParams(Object.assign({ csrf_token_form: (top && top.csrf_token_js) || '', pc_change: '1' }, fields)),
    }).then((response) => response.json().catch(() => ({ saved: false, reason: '' })));
}

/**
 * Turns a category or status button into a list of its choices; picking one saves it.
 *
 * @param {HTMLButtonElement} button the value's button (data-field: category or status)
 * @param {string} eventId the appointment's pc_eid
 * @param {object} ctx {win, webroot, text: {refused, failed, anyway}}
 */
export function editInPlace(button, eventId, ctx) {
    const { win, webroot, text } = ctx;
    const field = button.dataset.field || '';
    const doc = button.ownerDocument;
    const fail = (message) => {
        win.alert(message);
        win.location.reload();
    };
    postChange(win, webroot, { eid: eventId, field, options: '1' }).then((answer) => {
        if (!answer || !Array.isArray(answer.options)) {
            fail(text.refused);
            return;
        }
        const select = doc.createElement('select');
        select.className = 'daily-schedule-choices';
        select.setAttribute('aria-label', button.getAttribute('aria-label') || field);
        answer.options.forEach((option) => {
            const item = doc.createElement('option');
            item.value = option.value;
            item.textContent = option.label || option.text || option.value;
            item.selected = option.value === answer.current;
            select.appendChild(item);
        });
        let done = false;
        const restore = () => {
            if (!done) {
                done = true;
                select.replaceWith(button);
                button.focus();
            }
        };
        const save = (anyway) => postChange(win, webroot, {
            eid: eventId, field, expect: answer.current, value: select.value, anyway: anyway ? '1' : '', sure: anyway ? '1' : '',
        }).then((result) => {
            if (result && result.saved) {
                win.location.reload();
            } else if (result && result.confirm && !anyway && win.confirm(text.anyway)) {
                return save(true);
            } else {
                fail(text.failed);
            }
            return undefined;
        });
        select.addEventListener('change', () => {
            if (select.value === answer.current) {
                restore();
                return;
            }
            done = true;
            select.disabled = true;
            save(false);
        });
        select.addEventListener('keydown', (event) => {
            if (event.key === 'Escape') {
                restore();
            }
        });
        select.addEventListener('blur', restore);
        button.replaceWith(select);
        select.focus();
    }, () => fail(text.failed));
}

/**
 * Wires up the schedule.
 *
 * @param {Document} doc the schedule page
 * @param {Window} win its window
 */
export function initDailySchedule(doc, win) {
    const root = doc.querySelector('.daily-schedule');
    if (!root) {
        return;
    }
    const webroot = root.dataset.webroot || '';

    // The color comes from the appointment status list; CalendarRenderDataBuilder::sanitizeCssColor()
    // already dropped anything that isn't a plain CSS color.
    root.querySelectorAll('.daily-schedule-patient-group[data-status-color]').forEach((group) => {
        if (group.dataset.statusColor) {
            group.querySelectorAll('tr').forEach((row) => {
                row.style.backgroundColor = group.dataset.statusColor;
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
            appointmentUrl(webroot, group.dataset.eid || '', group.dataset.date || ''),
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
    };
    root.querySelectorAll('.daily-schedule-patient-group').forEach((group) => {
        group.querySelectorAll('.daily-schedule-appointment').forEach((button) => {
            button.addEventListener('click', () => openAppointment(group));
        });
        group.querySelectorAll('.daily-schedule-change').forEach((button) => {
            button.addEventListener('click', () => editInPlace(button, group.dataset.eid || '', { win, webroot, text }));
        });
        // As on the calendar, a double-click opens the appointment; the name and the values that
        // change in place keep their own clicks.
        group.addEventListener('dblclick', (event) => {
            const target = event.target instanceof Element ? event.target : null;
            if (!target || !target.closest('.daily-schedule-patient, .daily-schedule-change, .daily-schedule-choices')) {
                openAppointment(group);
            }
        });
    });
    root.querySelectorAll('.daily-schedule-patient').forEach((button) => {
        button.addEventListener('click', () => openPatient(webroot, button.dataset.pid || '', win));
    });
    root.querySelectorAll('.daily-schedule-print').forEach((button) => {
        button.addEventListener('click', () => win.print());
    });
}

if (typeof document !== 'undefined' && typeof window !== 'undefined') {
    initDailySchedule(document, window);
}
