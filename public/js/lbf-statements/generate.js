/**
 * Generate a layout form statement into the paragraph.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

(function () {
    const input = document.getElementById('patient_display');
    const finderUrl = (input && input.getAttribute('data-finder-url')) || '';

    /**
     * Open the patient finder dialog.
     */
    window.sel_patient = function () {
        if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
            top.restoreSession();
        }
        if (typeof dlgopen === 'function') {
            dlgopen(finderUrl, '_blank', 700, 550);
            return;
        }
        window.open(finderUrl, 'findPatient', 'width=700,height=550,scrollbars=yes');
    };

    if (input) {
        input.addEventListener('click', function () {
            window.sel_patient();
        });
    }
    const findButton = document.getElementById('lbf-stmt-find');
    if (findButton) {
        findButton.addEventListener('click', function () {
            window.sel_patient();
        });
    }
    let paragraphDirty = false;
    window.somethingChanged = false;
    const paragraphEditor = document.querySelector('textarea#paragraph_text, textarea[name="paragraph_text"], textarea[name="paragraph"], textarea#paragraph, textarea[data-lbf-paragraph]');
    if (paragraphEditor) {
        const initialParagraph = paragraphEditor.value;
        const markDirty = function () {
            paragraphDirty = paragraphEditor.value !== initialParagraph;
            window.somethingChanged = paragraphDirty;
        };
        paragraphEditor.addEventListener('input', markDirty);
        paragraphEditor.addEventListener('change', markDirty);
        if (paragraphEditor.form) {
            paragraphEditor.form.addEventListener('submit', function () {
                paragraphDirty = false;
                window.somethingChanged = false;
            });
        }
    }
    window.addEventListener('beforeunload', function (e) {
        if (!paragraphDirty) {
            return;
        }
        e.preventDefault();
        e.returnValue = '';
    });
    function confirmDiscardParagraph() {
        if (!paragraphDirty) {
            return true;
        }
        const shell = window.parent;
        const message = shell && typeof shell.xl === 'function'
            ? shell.xl('You have unsaved changes. Do you want to proceed without saving?')
            : 'You have unsaved changes. Do you want to proceed without saving?';
        if (!window.confirm(message)) {
            return false;
        }
        paragraphDirty = false;
        window.somethingChanged = false;
        return true;
    }

    const layoutSelect = document.getElementById('form_id');
    const pickForm = document.getElementById('lbf-stmt-pick');
    if (layoutSelect && pickForm) {
        let lastLayout = layoutSelect.value;
        layoutSelect.addEventListener('change', function () {
            if (!confirmDiscardParagraph()) {
                layoutSelect.value = lastLayout;
                return;
            }
            lastLayout = layoutSelect.value;
            pickForm.submit();
        });
    }

    /**
     * Selected layout form_id from the generate form.
     * @returns {string}
     */
    function pickFormId() {
        const el = document.getElementById('form_id');
        return el ? String(el.value || '') : '';
    }

    /**
     * Selected patient id from the generate form.
     * @returns {string}
     */
    function pickPid() {
        const el = document.getElementById('pid');
        return el ? String(el.value || '') : '';
    }

    /**
     * Generate-screen URL for one form instance.
     * @param {string|number} instanceId
     * @returns {string}
     */
    function instanceIndexUrl(instanceId) {
        return document.getElementById('lbf-stmt-pick').getAttribute('data-generate-url') + '?form_id=' + encodeURIComponent(pickFormId())
            + '&pid=' + encodeURIComponent(pickPid())
            + '&instance_id=' + encodeURIComponent(String(instanceId || ''));
    }

    /**
     * Ask before navigating to another patient's encounter while previous patient
     * tabs hold unsaved edits. Asking here avoids switching the server session
     * when the user cancels.
     * @returns {boolean}
     */
    function confirmPatientSwitch() {
        const shell = window.parent;
        if (!shell || shell === window) {
            return true;
        }
        const nav = shell.left_nav;
        const model = shell.app_view_model;
        if (!nav || !model || !model.application_data || typeof nav.previousPatientTabsHaveUnsavedChanges !== 'function') {
            return true;
        }
        const targetPid = pickPid();
        const current = model.application_data.patient();
        if (current && String(current.pid()) === String(targetPid)) {
            return true;
        }
        if (!nav.previousPatientTabsHaveUnsavedChanges(window.name, !!current)) {
            return true;
        }
        const message = typeof shell.xl === 'function'
            ? shell.xl('You have unsaved changes. Do you want to proceed without saving?')
            : 'You have unsaved changes. Do you want to proceed without saving?';
        return window.confirm(message);
    }

    function recordNavigationStartPatient() {
        const shell = window.parent;
        if (!shell || shell === window || !shell.app_view_model || !shell.app_view_model.application_data) {
            return;
        }
        const patient = shell.app_view_model.application_data.patient();
        const encounterId = patient && typeof patient.selectedEncounterID === 'function'
            ? String(patient.selectedEncounterID() || '')
            : '';
        const state = { patient: patient, encounterId: encounterId, recordedAt: Date.now() };
        if (window.frameElement && typeof WeakMap === 'function') {
            if (!(shell.__lbfStmtNavState instanceof WeakMap)) {
                shell.__lbfStmtNavState = new WeakMap();
            }
            shell.__lbfStmtNavState.set(window.frameElement, state);
        } else {
            shell.__lbfStmtStartState = state;
        }
    }

    document.querySelectorAll('.lbf-stmt-open-encounter').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.altKey || e.button !== 0) {
                return;
            }
            if (!confirmPatientSwitch()) {
                e.preventDefault();
                return;
            }
            recordNavigationStartPatient();
        });
    });

    document.querySelectorAll('button[type="submit"][name="after"][value="form"]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            if (!confirmPatientSwitch()) {
                e.preventDefault();
                return;
            }
            recordNavigationStartPatient();
        });
    });

    document.querySelectorAll('.lbf-stmt-pick-inst').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
                return;
            }
            e.preventDefault();
            if (!confirmDiscardParagraph()) {
                return;
            }
            if (typeof top !== 'undefined' && typeof top.restoreSession === 'function') {
                top.restoreSession();
            }
            window.location.href = instanceIndexUrl(a.getAttribute('data-instance-id'));
        });
    });

    /**
     * Patient-finder callback: store pid and reload the generate screen.
     * @param {string|number} pid
     * @param {string} lname
     * @param {string} fname
     */
    window.setpatient = function (pid, lname, fname) {
        const pidEl = document.getElementById('pid');
        const form = document.getElementById('lbf-stmt-pick');
        if (!pidEl || !form) {
            return;
        }
        if (!confirmDiscardParagraph()) {
            return;
        }
        pidEl.value = String(pid);
        if (input) {
            input.value = lname + ', ' + fname;
        }
        form.submit();
    };
})();
