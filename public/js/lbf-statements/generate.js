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
        return 'new.php?statement=generate&form_id=' + encodeURIComponent(pickFormId())
            + '&pid=' + encodeURIComponent(pickPid())
            + '&instance_id=' + encodeURIComponent(String(instanceId || ''));
    }

    /**
     * CSRF-protected layout-form URL for print or encounter view.
     * @param {Element} el
     * @returns {string}
     */
    function openFormUrl(el) {
        if (!el) {
            return 'new.php?statement=open';
        }
        const dest = el.getAttribute('data-dest') || 'form';
        return 'new.php?statement=open&form_id=' + encodeURIComponent(el.getAttribute('data-form-id') || '')
            + '&pid=' + encodeURIComponent(el.getAttribute('data-pid') || '')
            + '&instance_id=' + encodeURIComponent(el.getAttribute('data-instance-id') || '')
            + '&dest=' + encodeURIComponent(dest)
            + '&csrf_token_form=' + encodeURIComponent(el.getAttribute('data-csrf') || '');
    }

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
