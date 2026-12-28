/**
 * Weno widget: choose the patient's primary and alternate pharmacy, saving each choice as it is made.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2024 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
document.addEventListener('DOMContentLoaded', () => {
    const widget = document.getElementById('trigger-debug');
    if (!widget) {
        return;
    }

    const messages = JSON.parse(widget.dataset.messages);
    const primaryInput = document.getElementById('prim_ncpdp');
    const alternateInput = document.getElementById('alt_ncpdp');
    const selects = widget.querySelectorAll('#select-primary, #select-alternate');

    function showSelect(span, select) {
        if (select.disabled) {
            return;
        }
        span.classList.add('d-none');
        select.classList.remove('d-none');
        select.focus();
    }

    function showName(span, select) {
        span.classList.remove('d-none');
        select.classList.add('d-none');
    }

    /**
     * Resolves to true when the server saved both pharmacies and false when it says it did not.
     * Throws when the answer is missing or is not the script's own, so the outcome is unknown.
     */
    async function savePharmacies() {
        top.restoreSession();
        const response = await fetch(
            `${top.webroot_url}/interface/modules/custom_modules/oe-module-weno/scripts/update_pharmacy.php`,
            {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    csrf_token_form: document.getElementById('csrf_token_form').value,
                    pid: widget.dataset.pid,
                    primary: primaryInput.value,
                    alternate: alternateInput.value,
                }),
            }
        );
        const { status } = await response.json();
        const saved = response.status === 200 && status === 'success';
        // The script reports a failed save with exactly this pair; a proxy's error does not count.
        const refused = response.status === 500 && status === 'error';
        if (!saved && !refused) {
            throw new Error(`Unexpected answer with HTTP status ${response.status}`);
        }
        top.restoreSession();
        return saved;
    }

    async function changePharmacy(span, select, input) {
        const previousName = span.textContent;
        const previousValue = input.value;

        span.textContent = select.options[select.selectedIndex].text;
        input.value = select.value;
        showName(span, select);

        // Each save sends both pharmacies, so finish one before starting another.
        selects.forEach((element) => { element.disabled = true; });
        let saved;
        try {
            saved = await savePharmacies();
        } catch (error) {
            // The lists stay locked: another save could overwrite a choice that was stored.
            console.error('Error saving selection:', error);
            span.textContent = messages.unconfirmed;
            alert(messages.unconfirmed);
            return;
        }
        selects.forEach((element) => { element.disabled = false; });
        if (!saved) {
            span.textContent = previousName;
            select.value = previousValue;
            input.value = previousValue;
            alert(messages.failed);
            return;
        }
        document.getElementById('widget-button-set').classList.toggle('d-none', primaryInput.value === '');
    }

    function connect(labelId, spanId, selectId, input) {
        const span = document.getElementById(spanId);
        const select = document.getElementById(selectId);
        document.getElementById(labelId).addEventListener('click', () => showSelect(span, select));
        span.addEventListener('click', () => showSelect(span, select));
        select.addEventListener('change', () => changePharmacy(span, select, input));
        select.addEventListener('blur', () => showName(span, select));
    }

    connect('label-primary', 'primary-pharmacy', 'select-primary', primaryInput);
    connect('label-alternate', 'alternate-pharmacy', 'select-alternate', alternateInput);
});
