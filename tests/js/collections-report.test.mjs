/**
 * Collections report CSV submission.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    amp42 <73375425+amp42@users.noreply.github.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 amp42
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { readFileSync } from 'node:fs';
import { prepareCollectionsCsv } from '../../public/js/collections_report.js';

test('large CSV selections use one field and keep the options after the checkboxes', () => {
    const data = new FormData();
    data.set('form_csvexport', 'true');
    data.set('form_cb_dob', 'on');
    const invoices = Array.from({ length: 2980 }, (_, i) => `17.${i + 1}`);
    for (const invoice of invoices) {
        data.append(`form_cb[${invoice}]`, 'on');
    }
    data.set('form_individual', '1');

    prepareCollectionsCsv(data);

    expect(Array.from(data.keys())).toHaveLength(4);
    expect(JSON.parse(data.get('form_csv_invoices'))).toEqual(invoices);
    expect(data.get('form_cb_dob')).toBe('on');
    expect(data.get('form_individual')).toBe('1');
});

test('a refresh keeps the original fields', () => {
    const data = new FormData();
    data.set('form_refresh', 'true');
    data.append('form_cb[7.8]', 'on');
    const original = Array.from(data);

    prepareCollectionsCsv(data);

    expect(Array.from(data)).toEqual(original);
});

// The page's buttons: Export Selected to Collections clears form_csvexport,
// Clear Insurance Debt sets it along with its own flag.
test.each([
    ['form_export', { form_export: 'true', form_csvexport: '' }],
    ['form_clear_ins_debt', { form_clear_ins_debt: 'true', form_csvexport: 'true' }],
])('%s sends the checked invoices as one field', (_action, fields) => {
    const data = new FormData();
    for (const [name, value] of Object.entries(fields)) {
        data.set(name, value);
    }
    data.append('form_cb[7.8]', 'on');
    data.append('form_cb[7.9]', 'on');

    prepareCollectionsCsv(data);

    expect(data.has('form_cb[7.8]')).toBe(false);
    expect(JSON.parse(data.get('form_csv_invoices'))).toEqual(['7.8', '7.9']);
});

// Clear Insurance Debt answers with a download, so the page stays open with its
// flag set: the next button must not post it again.
test.each([
    ['Export Selected as CSV', { form_csvexport: 'true', form_export: '', form_clear_ins_debt: '' }],
    ['Export Selected to Collections', { form_csvexport: '', form_export: 'true', form_clear_ins_debt: '' }],
])('%s after Clear Insurance Debt does not clear again', (label, expected) => {
    const page = readFileSync(new URL('../../interface/reports/collections_report.php', import.meta.url), 'utf8');
    const fields = { form_csvexport: '', form_export: '', form_clear_ins_debt: '' };
    let submitted = null;
    // The few jQuery calls the buttons make.
    const $ = selector => ({
        attr: (_name, value) => { fields[selector.slice(1)] = value; },
        val: value => { fields[selector.slice(1)] = value; },
        submit: () => { submitted = { ...fields }; },
    });
    const click = button => {
        const [, handler] = new RegExp(`onclick='([^']*)'>\\s*<\\?php echo xlt\\('${button}'\\)`).exec(page);
        new Function('$', handler)($);
    };

    click('Clear Insurance Debt');
    expect(submitted).toEqual({ form_csvexport: 'true', form_export: '', form_clear_ins_debt: 'true' });

    click(label);
    expect(submitted).toEqual(expected);
});
