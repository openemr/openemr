/**
 * Bring the tab shell's patient header and visit in line with an encounter
 * opened from another screen. The page passes its values in the data
 * attributes of the script element that loads this file.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

(function (window) {
    'use strict';

    const script = window.document.currentScript;
    const shell = window.parent;
    if (!script || !shell || shell === window) {
        return;
    }
    const nav = shell.left_nav;
    const model = shell.app_view_model;
    if (!nav || !model || !model.application_data || typeof shell.patient_data_view_model !== 'function') {
        return;
    }
    const data = script.dataset;
    // The patient and encounter the header showed when navigation to this page
    // started (scoped to this iframe, expiring after 60s), or when this script ran
    // if opened without going through the statement screen.
    let recordedState = null;
    if (window.frameElement && shell.__lbfStmtNavState && typeof shell.__lbfStmtNavState.get === 'function') {
        recordedState = shell.__lbfStmtNavState.get(window.frameElement) || null;
        shell.__lbfStmtNavState.delete(window.frameElement);
    } else if (Object.prototype.hasOwnProperty.call(shell, '__lbfStmtStartState')) {
        recordedState = shell.__lbfStmtStartState;
        delete shell.__lbfStmtStartState;
    }
    if (recordedState && typeof recordedState.recordedAt === 'number' && (Date.now() - recordedState.recordedAt) > 60000) {
        recordedState = null;
    }
    const startPatient = recordedState ? recordedState.patient : model.application_data.patient();
    const startEncounterId = recordedState
        ? String(recordedState.encounterId || '')
        : (startPatient && typeof startPatient.selectedEncounterID === 'function' ? String(startPatient.selectedEncounterID() || '') : '');

    window.addEventListener('load', function () {
        const pid = data.pid || '';
        const pname = data.name || '';
        const pubpid = data.pubpid || '';
        const dob = data.dob || '';
        const current = model.application_data.patient();
        if (current && String(current.pid()) === String(pid)) {
            current.pname(pname);
            current.pubpid(pubpid);
            current.str_dob(dob);
            if (typeof current.loadInfo === 'function') {
                current.loadInfo();
            }
        } else {
            if (current !== startPatient) {
                return;
            }
            // The server session has already switched to this patient in encounter_top.php,
            // so the shell header and open tabs must match it; callers ask about unsaved
            // edits before navigating here.
            model.application_data.patient(new shell.patient_data_view_model(pname, pid, pubpid, dob, data.picture === '1'));
            model.application_data.therapy_group(null);
            if (typeof nav.clearPreviousPatientTabs === 'function') {
                nav.clearPreviousPatientTabs(window.name, !!current);
            }
            if (shell.WindowTitleAddPatient) {
                shell.document.title = shell.WindowTitleBase + ' - ' + pname;
            }
            shell.attendant_type = 'patient';
            if (typeof model.attendant_template_type === 'function') {
                model.attendant_template_type('patient-data-template');
            }
        }
        const patient = model.application_data.patient();
        const eid = data.encounterId || '';
        const edate = data.encounterWhen || '';
        if (patient && typeof shell.encounter_data === 'function') {
            const found = patient.encounterArray().some(function (visit) {
                return String(visit.id()) === String(eid);
            });
            if (!found) {
                patient.encounterArray.push(new shell.encounter_data(eid, edate, ''));
            }
        }
        const currentEncounterId = patient && typeof patient.selectedEncounterID === 'function' ? String(patient.selectedEncounterID() || '') : '';
        if (startPatient && patient === startPatient && currentEncounterId !== startEncounterId) {
            return;
        }
        nav.setEncounter(edate, eid, 'enc');
    });
}(window));
