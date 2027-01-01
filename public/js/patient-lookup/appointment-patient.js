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

// Loaded with this script's own ?v=, so a browser never pairs it with an older cached copy.
const { attachPatientLookup, lookupSettings } = await import(`./patient-lookup.js${new URL(import.meta.url).search}`);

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
    // The patient chosen last, if any, whom the box still belongs to while another is searched for.
    let named = { pid: pid.value, name: input.value };
    // Whether the click or key now being handled made the box go back to that.
    let restored = false;
    const lookup = attachPatientLookup(input, {
        ...lookupSettings(group),
        anchor: input,
        noneElement: addPatient ?? undefined,
        onChoose(patient) {
            // setpatient() compares the two, so another patient starts without this one's follow-up.
            if (pid.value === '') {
                pid.value = named.pid;
            }
            win.setpatient(String(patient.pid), patient.lname, patient.fname, patient.dob);
            input.value = patient.name;
            named = { pid: pid.value, name: input.value };
        },
        onEdit() {
            pid.value = '';
        },
        ...overrides,
    });
    lookup.setChosen(pid.value !== '');
    // A patient set by other code through setpatient() counts as chosen too.
    form.addEventListener('openemr:appointment:patient:set', () => {
        lookup.setChosen(true);
        named = { pid: pid.value, name: input.value };
    });
    // A click on the patient's name starts a new search in an empty box.
    input.addEventListener('click', () => {
        if (pid.value !== '') {
            input.value = '';
            input.dispatchEvent(new Event('input', { bubbles: true }));
        }
    });
    // Leaving the box without a choice takes it back to what it held: the patient, or nothing.
    // The add link is part of the box, and so is another window: coming back finds the search
    // as it was.
    group.addEventListener('focusout', (event) => {
        if (pid.value !== '' || group.contains(event.relatedTarget) || group.contains(form.ownerDocument.activeElement)) {
            return;
        }
        if (named.pid === '' && input.value === named.name) {
            return;
        }
        pid.value = named.pid;
        input.value = named.name;
        lookup.reset();
        lookup.setChosen(named.pid !== '');
        restored = true;
    });
    // Not every browser focuses a link that is clicked, and leaving the box would hide it.
    addPatient?.addEventListener('mousedown', (event) => event.preventDefault());
    ['pointerdown', 'keydown'].forEach((type) => form.ownerDocument.addEventListener(type, () => {
        restored = false;
    }, true));
    // Ahead of the dialog's own Save and Create Duplicate handlers (the capture phase runs
    // first), so an appointment is never saved for a patient the box does not name.
    form.ownerDocument.addEventListener('click', (event) => {
        const button = event.target instanceof Element ? event.target.closest(SAVE_BUTTONS) : null;
        // This click took the box from a search back to what it held, which the person saving
        // may not expect: they check the box and save again.
        const justRestored = restored;
        restored = false;
        const emptied = pid.value === '' && named.pid !== '';
        if (!button || !form.contains(button) || !(justRestored || emptied || patientNotChosen(input, pid))) {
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
