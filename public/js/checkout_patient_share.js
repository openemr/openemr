/**
 * The amount Patient Checkout proposes in "Amount Paid".
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * A patient with insurance on the visit date is asked for the copay still owed plus products and their
 * taxes, never more than what is still unpaid; anyone else for the invoice total less what was already paid. The values for the visit are on
 * the hidden form_encounter field: data-copay-owed (empty without insurance) and data-patient-paid.
 *
 * @param {HTMLFormElement} form  the checkout form
 * @param {number}          total the invoice total after any discount
 * @returns {number}
 */
function checkoutPatientShare(form, total) { // eslint-disable-line no-unused-vars
    const visit = form.form_encounter.dataset;
    let share = total - Number(visit.patientPaid);
    if (visit.copayOwed !== '') {
        let products = 0;
        for (let lino = 0; form[`line[${lino}][code_type]`]; ++lino) {
            const type = form[`line[${lino}][code_type]`].value;
            if (type === 'PROD' || type === 'TAX') {
                products += parseFloat(form[`line[${lino}][amount]`].value) || 0;
            }
        }
        share = Math.min(share, Number(visit.copayOwed) + products);
    }
    return Math.max(0, share);
}
