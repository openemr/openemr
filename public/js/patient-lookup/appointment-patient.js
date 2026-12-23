/**
 * The appointment dialog's Patient box (templates/calendar/add_edit_event/patient_field.html.twig):
 * a live patient search whose choice is handed to setpatient() in
 * interface/main/calendar/add_edit_event.js, as the Patient Finder popup's is. Changing the
 * name after a patient was chosen clears the chosen patient, so a save cannot keep a patient
 * the box no longer names, and Save and Create Duplicate stop while the box names someone who
 * was not chosen from the list. When no one matches, the "Add a new patient" link posts the dialog
 * with resname=noresult, which add_edit_event.php answers by opening the new patient page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { attachPatientLookup, lookupSettings } from './patient-lookup.js';

/** The dialog's buttons that save the appointment. */
// Save, Create Duplicate, and the All / Future / Current buttons that finish saving a
// repeating appointment.
const SAVE_BUTTONS = '#form_save, #form_duplicate, #all_events, #future_events, #current_event';

/**
 * Whether the Patient box names someone who was not chosen from the list: the text was
 * typed, or changed after a choice.
 *
 * @param {HTMLInputElement} input the Patient box
 * @param {HTMLInputElement} pid the hidden form_pid field
 * @returns {boolean}
 */
export function patientNotChosen(input, pid) {
    return input.value.trim() !== '' && pid.value === '';
}

/**
 * Wire one Patient box.
 *
 * @param {HTMLElement} group the element marked data-patient-lookup="appointment"
 * @param {Window} win the dialog's window, which has setpatient()
 * @param {object} [overrides] options for attachPatientLookup(), for tests
 * @returns {ReturnType<typeof attachPatientLookup>|null}
 */
export function setUpAppointmentPatient(group, win, overrides = {}) {
    const input = group.querySelector('input[name="form_patient"]');
    const form = input?.form;
    const pid = form?.elements.namedItem('form_pid');
    if (!input || !form || !pid) {
        return null;
    }
    const addPatient = group.querySelector('.patient-lookup-add');
    // The patient the box named before it was edited, which clears form_pid.
    let previousPid = '';
    const lookup = attachPatientLookup(input, {
        ...lookupSettings(group),
        anchor: input,
        noneElement: addPatient ?? undefined,
        onChoose(patient) {
            // setpatient() compares the two, so another patient starts without this one's follow-up.
            if (pid.value === '') {
                pid.value = previousPid;
            }
            win.setpatient(String(patient.pid), patient.lname, patient.fname, patient.dob);
            input.value = patient.name;
        },
        onEdit() {
            previousPid = pid.value;
            pid.value = '';
        },
        ...overrides,
    });
    lookup.setChosen(pid.value !== '');
    // A patient set by other code through setpatient() counts as chosen too.
    form.addEventListener('openemr:appointment:patient:set', () => lookup.setChosen(true));
    // Saving with the box emptied: the follow-up was for the patient it named. Only what is sent
    // drops it, so a save that is refused or cancelled leaves the field as it was.
    form.addEventListener('formdata', ({ formData }) => {
        if (pid.value === '' && previousPid !== '' && formData.has('form_followup_interval')) {
            formData.set('form_followup_interval', '');
        }
    });
    // Ahead of the dialog's own Save and Create Duplicate handlers (the capture phase runs
    // first), so an appointment is never saved for a patient the box does not name.
    form.ownerDocument.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest(SAVE_BUTTONS) : null;
        if (!button || !form.contains(button) || !patientNotChosen(input, pid)) {
            return;
        }
        // The repeating-appointment buttons also finish a delete, which needs no patient.
        const action = form.elements.namedItem('form_action');
        if (button.closest('#recurr_popup') && action instanceof HTMLInputElement && action.value === 'delete') {
            return;
        }
        event.preventDefault();
        event.stopPropagation();
        win.alert(group.dataset.choosePatient ?? '');
        // The repeating-appointment question disables the form; its Cancel enables it again,
        // so the Patient box can be fixed. The save it was finishing is dropped, so the add
        // link cannot submit it; the next Save sets it again.
        if (button.closest('#recurr_popup')) {
            form.querySelector('#recurr_cancel')?.click();
            if (action instanceof HTMLInputElement) {
                action.value = '';
            }
        }
        input.focus();
    }, true);
    group.querySelector('.patient-lookup-add-link')?.addEventListener('click', (event) => {
        event.preventDefault();
        const resname = form.elements.namedItem('resname');
        if (resname) {
            resname.value = 'noresult';
        }
        // Only the new patient page: a save left pending by the repeating-appointment question
        // (closed with its Cancel) must not go with it.
        const pending = form.elements.namedItem('form_action');
        if (pending instanceof HTMLInputElement) {
            pending.value = '';
        }
        win.top?.restoreSession?.();
        form.submit();
    });
    return lookup;
}

const group = document.querySelector('[data-patient-lookup="appointment"]');
if (group) {
    setUpAppointmentPatient(group, window);
}
