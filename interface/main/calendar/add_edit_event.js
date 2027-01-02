/**
 * JavaScript functions for the Add/Edit Event calendar dialog.
 *
 * Extracted from add_edit_event.php to improve readability and
 * separate concerns (see GitHub Issue #8057).
 *
 * PHP-dependent values are passed via the global object
 * `window.addEditEventConfig`, which is set by a small inline
 * <script> block in add_edit_event.php before this file loads.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* global DateToYYYYMMDD_js, dlgopen, dlgclose, restoreSession, submitme, $ */
/* global addEditEventConfig */

const IN_OFFICE_CAT_ID = '2';
const OUT_OF_OFFICE_CAT_ID = '3';

// This is for callback by the Patient box (public/js/patient-lookup/appointment-patient.js),
// or by the find-patient popup when Live Patient Search is off.
// The patient last chosen in the Patient box. It is kept apart from form_pid because the live
// patient search clears form_pid while a new name is typed. null until the page has loaded.
var chosenPatientPid = null;
// The Reason field (library/js/appointmentReasons.js); null when the dialog has none.
var appointmentReasons = null;

document.addEventListener('DOMContentLoaded', function () {
    var f = document.forms[0];
    if (chosenPatientPid === null && f && f.form_pid) {
        chosenPatientPid = f.form_pid.value;
    }
    const reasonRoot = document.querySelector('[data-appointment-reasons]');
    const reasonPosted = document.getElementById('form_reason');
    if (reasonRoot && reasonPosted) {
        appointmentReasons = setUpAppointmentReasons(reasonRoot, {
            ...JSON.parse(reasonRoot.dataset.appointmentReasons),
            value: reasonPosted.value,
            onChange: (value) => {
                reasonPosted.value = value;
            },
        });
    }
});

function setpatient(pid, lname, fname, dob) {
    var f = document.forms[0];
    f.form_patient.value = lname + ', ' + fname;
    // A follow-up is about one patient, so another patient starts without one.
    var previousPid = chosenPatientPid === null ? f.form_pid.value : chosenPatientPid;
    if (f.form_followup_interval && !['', '0', String(pid)].includes(previousPid)) {
        f.form_followup_interval.value = '';
    }
    // Nor does another patient take over the reasons.
    if (appointmentReasons && !['', '0', String(pid)].includes(previousPid)) {
        appointmentReasons.set('');
    }
    chosenPatientPid = String(pid);
    f.form_pid.value = pid;
    var dobstyle = (dob == '' || dob.substr(5, 10) == '00-00') ? '' : 'none';
    var dobRow = document.getElementById('dob_row');
    // The classic dialog starts the row hidden by class; from here its style decides.
    dobRow.classList.remove('d-none');
    dobRow.style.display = dobstyle;
    let event = new CustomEvent('openemr:appointment:patient:set', {
        bubbles: true,
        detail: {form: f, pid: pid, lname: lname, fname: fname, dob: dob}
    });
    f.dispatchEvent(event);
}

// This invokes the find-patient popup (when Live Patient Search is off).
function sel_patient() {
    var title = addEditEventConfig.translations.patientSearch;
    dlgopen('find_patient_popup.php', 'findPatient', 650, 300, '', title);
}

// This is for callback by the find-group popup.
function setgroup(gid, name, end_date) {
    var f = document.forms[0];
    f.form_group.value = name;
    f.form_gid.value = gid;
    if (f.form_enddate.value == "") {
        f.form_enddate.value = end_date;
    }
}

// This invokes the find-group popup.
function sel_group() {
    top.restoreSession();
    var title = addEditEventConfig.translations.groupSearch;
    dlgopen('find_group_popup.php', '_blank', 650, 300, '', title);
}

// The classic appointment dialog (UI/UX Enhancements > New Appointment Dialog off) grays
// the labels of disabled fields; the new dialog styles them in CSS instead.
function isClassicDialog() {
    return !document.body.classList.contains('appointment-redesign');
}

// The classic dialog's status and room lists are the small size. Remove with
// UI/UX Enhancements > New Appointment Dialog.
document.addEventListener('DOMContentLoaded', function () {
    if (!isClassicDialog()) {
        return;
    }
    ['form_apptstatus', 'form_room'].forEach(function (id) {
        var list = document.getElementById(id);
        if (list) {
            list.classList.add('form-control-sm');
        }
    });
});

function setLabelColor(id, color) {
    if (isClassicDialog()) {
        document.getElementById(id).style.color = color;
    }
}

// Do whatever is needed when a new event category is selected.
// For now this means changing the event title and duration.
function set_display() {
    var f = document.forms[0];
    var s = f.form_category;
    if (s.selectedIndex >= 0) {
        var catid = s.options[s.selectedIndex].value;
        var style_apptstatus = document.getElementById('title_apptstatus').style;
        var style_prefcat = document.getElementById('title_prefcat').style;
        // The classic dialog starts these hidden by class; from here their style decides.
        document.getElementById('title_prefcat').classList.remove('d-none');
        f.form_prefcat.classList.remove('d-none');
        if (catid == IN_OFFICE_CAT_ID) { // In Office
            style_apptstatus.display = 'none';
            style_prefcat.display = '';
            f.form_apptstatus.style.display = 'none';
            f.form_prefcat.style.display = '';
            f.form_duration.disabled = false;
            f.form_duration.value = 0;
            setLabelColor('tdallday4', 'var(--gray)');
        } else {
            style_prefcat.display = 'none';
            style_apptstatus.display = '';
            f.form_prefcat.style.display = 'none';
            f.form_apptstatus.style.display = '';
            f.form_duration.disabled = false;
            setLabelColor('tdallday4', '');
        }
    }
}

// Do whatever is needed when a new event category is selected.
// For now this means changing the event title and duration.
function set_category() {
    var f = document.forms[0];
    var s = f.form_category;
    if (s.selectedIndex >= 0) {
        var catid = s.options[s.selectedIndex].value;
        f.form_title.value = s.options[s.selectedIndex].text;
        // A Visit List patient has no duration, whatever the category's.
        var minutes = addEditEventConfig.visitList ? 0 : addEditEventConfig.durations[catid];
        f.form_duration.value = minutes;
        var allDay = String(minutes) === '1440';
        var allDayRadio = document.getElementById('rballday1');
        var timedRadio = document.getElementById('rballday2');
        if (allDayRadio && timedRadio) {
            allDayRadio.checked = allDay;
            timedRadio.checked = !allDay;
        }
        set_display();
        if (allDayRadio && timedRadio) {
            set_allday();
        }
    }
}

// Modify some visual attributes when the all-day or timed-event
// radio buttons are clicked.
function set_allday() {
    const f = document.forms[0];
    const s = f.form_category;
    let color1 = 'var(--gray)';
    let color2 = 'var(--gray)';
    let timeDisabled = true;
    let durationDisabled = true;
    if (document.getElementById('rballday1').checked) {
        color1 = '';
    }
    if (document.getElementById('rballday2').checked) {
        color2 = '';
        timeDisabled = false;
        if (s.selectedIndex >= 0) {
            var catid = s.options[s.selectedIndex].value;
            if (catid != IN_OFFICE_CAT_ID) {
                durationDisabled = false;
            }
        } else {
            durationDisabled = false;
        }
    }
    setLabelColor('tdallday1', color1);
    setLabelColor('tdallday2', color2);
    setLabelColor('tdallday5', color2);
    f.form_hour.disabled = timeDisabled;
    f.form_minute.disabled = timeDisabled;
    if (addEditEventConfig.timeDisplayFormat == 1 && f.form_ampm) {
        f.form_ampm.disabled = timeDisabled;
    }
    f.form_duration.disabled = durationDisabled;
}

// Modify some visual attributes when the Repeat checkbox is clicked.
function set_repeat() {
    var f = document.forms[0];
    var isdisabled = true;
    var mycolor = 'var(--gray)';
    if (f.form_repeat.checked) {
        f.days_every_week.checked = false;
        setLabelColor('days_label', mycolor);
        var days = document.getElementById("days").getElementsByTagName('input');
        var labels = document.getElementById("days").getElementsByTagName('label');
        for (var i = 0; i < days.length; i++) {
            days[i].disabled = isdisabled;
            if (isClassicDialog()) {
                labels[i].style.color = mycolor;
            }
        }
        isdisabled = false;
        mycolor = 'var(--black)';
    }
    f.form_repeat_type.disabled = isdisabled;
    f.form_repeat_freq.disabled = isdisabled;
    f.form_enddate.disabled = isdisabled;
    setLabelColor('tdrepeat1', mycolor);
    setLabelColor('tdrepeat2', mycolor);
    showRepeatChoices();
}

// Show the repeat choices only for the kind of repeat that is checked, and the
// until date for either. The classic dialog shows them all the time.
function showRepeatChoices() {
    if (isClassicDialog()) {
        return;
    }
    const f = document.forms[0];
    const show = (id, shown) => document.getElementById(id)?.classList.toggle('d-none', !shown);
    show('repeat_options', f.form_repeat.checked);
    show('days', f.days_every_week.checked);
    show('repeat_until', f.form_repeat.checked || f.days_every_week.checked);
}

// Event when days_every_week is checked.
function set_days_every_week() {
    var f = document.forms[0];
    if (f.days_every_week.checked) {
        //disable regular repeat
        f.form_repeat.checked = false;
        f.form_repeat_type.disabled = true;
        f.form_repeat_freq.disabled = true;
        setLabelColor('tdrepeat1', 'var(--gray)');

        //enable end_date setting
        setLabelColor('tdrepeat2', 'var(--black)');
        f.form_enddate.disabled = false;

        var isdisabled = false;
        var mycolor = 'var(--black)';
    } else {
        var isdisabled = true;
        var mycolor = 'var(--gray)';
    }
    setLabelColor('days_label', mycolor);
    var days = document.getElementById("days").getElementsByTagName('input');
    var labels = document.getElementById("days").getElementsByTagName('label');
    for (var i = 0; i < days.length; i++) {
        days[i].disabled = isdisabled;
        if (isClassicDialog()) {
            labels[i].style.color = mycolor;
        }
    }

    //If no repetition is checked, disable end_date setting.
    if (!f.days_every_week.checked && !f.form_repeat.checked) {
        //disable end_date setting
        setLabelColor('tdrepeat2', mycolor);
        f.form_enddate.disabled = isdisabled;
    }
    showRepeatChoices();
}

// Monitor start date changes to adjust repeat type options.
function dateChanged() {
    var f = document.forms[0];
    if (!f.form_date.value) return;
    var d = new Date(DateToYYYYMMDD_js(f.form_date.value));
    var downame = addEditEventConfig.translations.weekDays[d.getUTCDay()];
    var nthtext = '';
    var occur = Math.floor((d.getUTCDate() - 1) / 7);
    if (occur < 4) { // 5th is not allowed
        nthtext = addEditEventConfig.translations.occurNames[occur] + ' ' + downame;
    }
    var lasttext = '';
    var tmp = new Date(d.getUTCFullYear(), d.getUTCMonth() + 1, 0);
    if (tmp.getDate() - d.getUTCDate() < 7) { // Modified by epsdky 2016 (details in commit)
        // This is a last occurrence of the specified weekday in the month,
        // so permit that as an option.
        lasttext = addEditEventConfig.translations.last + ' ' + downame;
    }
    var si = f.form_repeat_type.selectedIndex;
    var opts = f.form_repeat_type.options;
    opts.length = 5; // remove any nth and Last entries
    if (nthtext) {
        opts[opts.length] = new Option(nthtext, '5');
    }
    if (lasttext) {
        opts[opts.length] = new Option(lasttext, '6');
    }
    if (si < opts.length) {
        f.form_repeat_type.selectedIndex = si;
    } else {
        f.form_repeat_type.selectedIndex = 5;
    } // Added by epsdky 2016 (details in commit)
}

// This is for callback by the find-available popup.
function setappt(year, mon, mday, hours, minutes) {
    //Infeg Save button should become active once an appointment is selected.
    $('#form_save').attr('disabled', false);
    var f = document.forms[0];
    var mon2 = ('' + (mon + 100)).substring(1);
    var mday2 = ('' + (mday + 100)).substring(1);
    var dateFormats = {
        0: year + '-' + mon2 + '-' + mday2,
        1: mon2 + '/' + mday2 + '/' + year,
        2: mday2 + '/' + mon2 + '/' + year,
    };
    f.form_date.value = dateFormats[addEditEventConfig.dateDisplayFormat] || dateFormats[0];
    f.form_hour.value = hours;
    if (addEditEventConfig.timeDisplayFormat == 1 && f.form_ampm) {
        f.form_hour.value = (hours > 12) ? hours - 12 : hours;
        f.form_ampm.selectedIndex = (hours >= 12) ? 1 : 0;
    }
    f.form_minute.value = ('' + (minutes + 100)).substring(1);
}

// Invoke the find-available popup.
function find_available(extra) {
    //Infeg Save button should become active once an appointment is selected.
    $('#form_save').attr('disabled', false);
    top.restoreSession();
    // (CHEMED) Conditional value selection, because there is no <select> element
    // when making an appointment for a specific provider
    var s = document.forms[0].form_provider;
    var f = document.forms[0].facility;
    if (addEditEventConfig.userId != 0) {
        s = document.forms[0].form_provider.value;
        f = document.forms[0].facility.value;
    } else {
        // With no active provider the list is empty and selectedIndex is -1,
        // so say so instead of throwing.
        if (s.selectedIndex === -1) {
            alert(addEditEventConfig.translations.noProvider);
            return;
        }
        s = document.forms[0].form_provider.options[s.selectedIndex].value;
        f = document.forms[0].facility.options[f.selectedIndex].value;
    }
    var c = document.forms[0].form_category;
    var formDate = document.forms[0].form_date;
    var title = addEditEventConfig.translations.availableAppointments;
    var url = new URL(
        addEditEventConfig.webRoot + '/interface/main/calendar/find_appt_popup.php',
        window.location.origin
    );
    url.searchParams.set('providerid', s);
    url.searchParams.set('catid', c.options[c.selectedIndex].value);
    url.searchParams.set('facility', f);
    url.searchParams.set('startdate', formDate.value);
    url.searchParams.set('evdur', document.forms[0].form_duration.value);
    url.searchParams.set('eid', addEditEventConfig.eid);
    // Pass an explicit winname ('find_appt_popup') rather than the
    // empty-string default so dlgclose() called from inside the popup
    // can identify its own modal via window.name. With an empty
    // winname, dlgclose falls back to searching its own document +
    // parent document for .dialogModal, but for iframe-mode dlgopen
    // the .dialogModal wrapper is appended to top's body (see
    // library/dialog.js `where = top` at ~line 556), not to the
    // popup's own document or its immediate parent. Empty winname ->
    // dlgclose can't find the dialog -> logs "Unable to find dialog"
    // and bails -> popup persists as blank modal titled
    // "Available Appointments Calendar" after the parent form save
    // completed.
    dlgopen(url.pathname + url.search + extra, 'find_appt_popup', 725, 200, '', title);
}

// A choice in the Follow-up menu fills the Follow-up box, which still takes any text.
document.addEventListener('click', (event) => {
    const choice = event.target instanceof Element ? event.target.closest('[data-followup]') : null;
    const box = document.getElementById('form_followup_interval');
    if (choice && box) {
        box.value = choice.dataset.followup;
        box.focus();
    }
});
