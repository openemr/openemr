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
    const layoutSelect = document.getElementById('form_id');
    const pickForm = document.getElementById('lbf-stmt-pick');
    if (layoutSelect && pickForm) {
        layoutSelect.addEventListener('change', function () {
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

    document.querySelectorAll('.lbf-stmt-open-encounter').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
                return;
            }
            if (!confirmPatientSwitch()) {
                e.preventDefault();
            }
        });
    });

    document.querySelectorAll('button[type="submit"][name="after"][value="form"]').forEach(function (btn) {
        btn.addEventListener('click', function (e) {
            if (!confirmPatientSwitch()) {
                e.preventDefault();
            }
        });
    });

    document.querySelectorAll('.lbf-stmt-pick-inst').forEach(function (a) {
        a.addEventListener('click', function (e) {
            if (e.ctrlKey || e.metaKey || e.shiftKey || e.button !== 0) {
                return;
            }
            e.preventDefault();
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
        pidEl.value = String(pid);
        if (input) {
            input.value = lname + ', ' + fname;
        }
        form.submit();
    };
})();
