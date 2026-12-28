/**
 * Patient Checkout: the proposed amount.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const { readFileSync } = require('node:fs');
const path = require('node:path');

const source = readFileSync(path.join(__dirname, '../../public/js/checkout_patient_share.js'), 'utf8');
// eslint-disable-next-line no-new-func
const share = new Function(`${source}; return checkoutPatientShare;`)();

function checkoutForm(copayOwed, patientPaid, lines) {
    const form = { form_encounter: { dataset: { copayOwed, patientPaid } } };
    lines.forEach(([type, amount], i) => {
        form[`line[${i}][code_type]`] = { value: type };
        form[`line[${i}][amount]`] = { value: amount };
    });
    return form;
}

describe('checkoutPatientShare', () => {
    test.each([
        ['self-pay owes the total', '', '0.00', [['CPT4', '150.00']], 150, 150],
        ['self-pay owes what is not yet paid', '', '40.00', [['CPT4', '150.00']], 150, 110],
        ['insured owes the copay', '20.00', '0.00', [['CPT4', '150.00']], 150, 20],
        ['insured with no copay owes nothing', '0.00', '0.00', [['CPT4', '150.00']], 150, 0],
        ['insured also owes products and tax', '20.00', '0.00',
            [['CPT4', '150.00'], ['PROD', '10.00'], ['TAX', '0.80']], 160.8, 30.8],
        ['never more than the total', '20.00', '0.00', [['CPT4', '15.00']], 15, 15],
        ['insured who has paid everything owes nothing', '0.00', '160.00',
            [['CPT4', '150.00'], ['PROD', '10.00']], 160, 0],
        ['insured is not asked for more than is unpaid', '0.00', '155.00',
            [['CPT4', '150.00'], ['PROD', '10.00']], 160, 5],
        ['never negative', '', '200.00', [['CPT4', '150.00']], 150, 0],
    ])('%s', (_name, copayOwed, paid, lines, total, expected) => {
        expect(share(checkoutForm(copayOwed, paid, lines), total)).toBeCloseTo(expected, 2);
    });
});
