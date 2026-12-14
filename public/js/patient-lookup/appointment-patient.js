/**
 * The appointment dialog's Patient box (templates/calendar/add_edit_event/patient_field.html.twig):
 * a live patient search whose choice is handed to setpatient() in
 * interface/main/calendar/add_edit_event.js, as the Patient Finder popup's is. Changing the
 * name after a patient was chosen clears the chosen patient, so a save cannot keep a patient
 * the box no longer names. When no one matches, the "Add a new patient" link posts the dialog
 * with resname=noresult, which add_edit_event.php answers by opening the new patient page.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { attachPatientLookup, lookupSettings } from './patient-lookup.js';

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
    const lookup = attachPatientLookup(input, {
        ...lookupSettings(group),
        anchor: input,
        noneElement: addPatient ?? undefined,
        onChoose(patient) {
            win.setpatient(String(patient.pid), patient.lname, patient.fname, patient.dob);
            input.value = patient.name;
        },
        onEdit() {
            pid.value = '';
        },
        ...overrides,
    });
    lookup.setChosen(pid.value !== '');
    // A patient chosen in the Patient Finder popup reaches setpatient() too.
    form.addEventListener('openemr:appointment:patient:set', () => lookup.setChosen(true));
    group.querySelector('.patient-lookup-add-link')?.addEventListener('click', (event) => {
        event.preventDefault();
        const resname = form.elements.namedItem('resname');
        if (resname) {
            resname.value = 'noresult';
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
