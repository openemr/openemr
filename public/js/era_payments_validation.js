/**
 * Client-side validation for ERA file upload and insurer selection in era_payments.php.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Validate ERA upload form fields before submitting.
 *
 * @param {object} params
 * @param {HTMLInputElement|null} params.uploadedFile
 * @param {HTMLInputElement|null} params.hiddenTypeCode
 * @param {HTMLElement|null} params.insuranceDisplay
 * @param {HTMLInputElement|null} params.typeCode
 * @param {{ chooseFile: string, selectInsurance: string, takeInsurance: string }} params.messages
 * @param {(msg: string) => void} [params.alertFn]
 * @returns {boolean}
 */
export function validateEraForm({
    uploadedFile,
    hiddenTypeCode,
    insuranceDisplay,
    typeCode,
    messages,
    alertFn = (msg) => window.alert(msg),
}) {
    if (!uploadedFile || uploadedFile.value === '') {
        alertFn(messages.chooseFile);
        return false;
    }
    if (!hiddenTypeCode || hiddenTypeCode.value === '') {
        alertFn(messages.selectInsurance);
        typeCode?.focus();
        return false;
    }
    const displayedCode = (insuranceDisplay?.textContent ?? '').trim();
    if (hiddenTypeCode.value !== displayedCode) {
        alertFn(messages.takeInsurance);
        typeCode?.focus();
        return false;
    }
    return true;
}

/**
 * Attach submit-time validation to the ERA upload form.
 *
 * @param {Document} [doc]
 * @param {Window} [win]
 */
export function initEraPaymentsValidation(doc = document, win = window) {
    const form = doc.getElementById('era_payments_form');
    if (!form) {
        return;
    }
    form.addEventListener('submit', (event) => {
        const messages = JSON.parse(form.dataset.validationMessages || '{}');
        const isValid = validateEraForm({
            uploadedFile: doc.getElementById('uploadedfile'),
            hiddenTypeCode: doc.getElementById('hidden_type_code'),
            insuranceDisplay: doc.getElementById('div_insurance_or_patient'),
            typeCode: doc.getElementById('type_code'),
            messages: {
                chooseFile: messages.chooseFile ?? '',
                selectInsurance: messages.selectInsurance ?? '',
                takeInsurance: messages.takeInsurance ?? '',
            },
            alertFn: (msg) => win.alert(msg),
        });
        if (!isValid) {
            event.preventDefault();
            return;
        }
        win.top?.restoreSession?.();
    });
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initEraPaymentsValidation());
    } else {
        initEraPaymentsValidation();
    }
}
