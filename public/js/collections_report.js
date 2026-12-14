/**
 * Keep a large Collections report CSV export below PHP's input variable limit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    amp42 <73375425+amp42@users.noreply.github.com>
 * @copyright Copyright (c) 2026 amp42
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Change only the outgoing CSV request. The same form also posts adjustments
 * and marks encounters in collections, both of which use the original fields.
 *
 * @param {FormData} data
 */
export function prepareCollectionsCsv(data) {
    if (data.get('form_csvexport') !== 'true' || data.get('form_export') || data.get('form_clear_ins_debt')) {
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
