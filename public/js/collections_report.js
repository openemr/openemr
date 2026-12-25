/**
 * Keep a large Collections report selection below PHP's input variable limit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    amp42 <73375425+amp42@users.noreply.github.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 amp42
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Pack the checked invoices for the requests that act on them: the CSV
 * download, Export Selected to Collections and Clear Insurance Debt. A
 * refresh only redraws the report and keeps the original fields.
 *
 * @param {FormData} data
 */
export function prepareCollectionsCsv(data) {
    if (data.get('form_csvexport') !== 'true' && !data.get('form_export')) {
        return;
    }

    const invoices = [];
    for (const name of Array.from(data.keys())) {
        const match = /^form_cb\[(\d+\.\d+)\]$/.exec(name);
        if (match) {
            invoices.push(match[1]);
            data.delete(name);
        }
    }
    data.set('form_csv_invoices', JSON.stringify(invoices));
}

if (typeof document !== 'undefined') {
    document.getElementById('theform')?.addEventListener('formdata', event => {
        prepareCollectionsCsv(event.formData);
    });
}
