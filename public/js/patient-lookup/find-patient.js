/**
 * The Patient Finder popup (templates/patient/find_patient_popup.html.twig): a live patient
 * search whose list stays under the box. Choosing a patient calls the opener's
 * setpatient(pid, lname, fname, dob), as every page that opens the popup expects, and closes it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// Loaded with this script's own ?v=, so a browser never pairs it with an older cached copy.
const { attachPatientLookup, lookupSettings } = await import(`./patient-lookup.js${new URL(import.meta.url).search}`);

/**
 * Hand a patient to the page that opened the popup.
 *
 * @param {import('./patient-lookup.js').PatientMatch} patient
 * @param {Window} win the popup's window
 * @param {string} closedMessage said when the opener is gone
 */
export function handToOpener(patient, win, closedMessage) {
    const opener = win.opener;
    if (!opener || opener.closed || typeof opener.setpatient !== 'function') {
        win.alert(closedMessage);
    } else {
        opener.setpatient(String(patient.pid), patient.lname, patient.fname, patient.dob);
    }
    win.dlgclose();
}

/**
 * The opener's form that can add a patient: theform with a resname field. Most pages that open
 * the popup, such as Messages, have none.
 *
 * @param {Window} win the popup's window
 * @returns {HTMLFormElement|null}
 */
function addPatientForm(win) {
    const form = win.opener?.document?.forms?.namedItem('theform');
    return form?.elements.namedItem('resname') ? form : null;
}

/**
 * After the "add a new patient" link: ask the page that opened the popup to add one (it
 * answers resname=noresult by opening the new patient page), and close.
 *
 * @param {Window} win the popup's window
 */
export function askOpenerToAddPatient(win) {
    const form = addPatientForm(win);
    if (form) {
        form.elements.namedItem('resname').value = 'noresult';
        form.submit();
    }
    win.close();
}

/**
 * Wire the popup.
 *
 * @param {HTMLElement} root the element marked data-patient-lookup="finder"
 * @param {Window} win
 * @param {object} [overrides] options for attachPatientLookup(), for tests
 * @returns {ReturnType<typeof attachPatientLookup>|null}
 */
export function setUpFindPatient(root, win, overrides = {}) {
    if (root.dataset.noResult === '1') {
        askOpenerToAddPatient(win);
        return null;
    }
    const input = root.querySelector('#searchparm');
    const searchBy = root.querySelector('#searchby');
    if (!input || !searchBy) {
        return null;
    }
    // Offered only when the opener can add a patient; otherwise the link stays hidden.
    const addPatient = addPatientForm(win) ? root.querySelector('.patient-finder-add') : null;
    const lookup = attachPatientLookup(input, {
        ...lookupSettings(root),
        inline: true,
        anchor: input.closest('.form-row') ?? input,
        by: () => searchBy.value,
        onChoose: (patient) => handToOpener(patient, win, root.dataset.closedMessage ?? ''),
        onResults(result) {
            if (addPatient) {
                addPatient.hidden = result === null || result.incomplete || result.patients.length > 0;
            }
        },
        ...overrides,
    });
    searchBy.addEventListener('change', () => {
        // The offer was for the other kind of search.
        if (addPatient) {
            addPatient.hidden = true;
        }
        lookup.search();
        input.focus();
    });
    return lookup;
}

const root = document.querySelector('[data-patient-lookup="finder"]');
if (root) {
    setUpFindPatient(root, window);
}
