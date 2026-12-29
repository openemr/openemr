/**
 * Show the code of the chosen smoking status beside the tobacco field.
 *
 * The page passes the codes of the active smoking-status options, keyed by
 * option ID, as JSON in the `data-smoking-status-codes` attribute of the
 * script tag that loads this module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * Write the code for one option into the target as text.
 *
 * @param {HTMLElement} target
 * @param {Record<string, string>} codes option ID => codes
 * @param {string} optionId
 * @returns {void}
 */
export function showSmokingStatusCode(target, codes, optionId) {
    const code = Object.hasOwn(codes, optionId) ? codes[optionId] : '';
    target.textContent = code === '' ? '' : ` ( ${code} )`;
}

/**
 * Read the codes from the loading script tag's data attribute.
 *
 * @param {Document} doc
 * @returns {Record<string, string>}
 */
export function readSmokingStatusCodes(doc) {
    const json = doc.querySelector('script[data-smoking-status-codes]')?.dataset.smokingStatusCodes ?? '';
    if (json === '') {
        return {};
    }
    const parsed = JSON.parse(json);
    return parsed !== null && typeof parsed === 'object' ? parsed : {};
}

/**
 * Show the current option's code and follow later changes to the tobacco field.
 *
 * @param {Document} [doc]
 * @returns {void}
 */
export function initSmokingStatusCode(doc = document) {
    const select = doc.getElementById('form_tobacco');
    const target = doc.getElementById('smoke_code');
    if (select === null || target === null) {
        return;
    }
    const codes = readSmokingStatusCodes(doc);
    const refresh = () => showSmokingStatusCode(target, codes, select.value);
    select.addEventListener('change', refresh);
    refresh();
}

if (typeof document !== 'undefined') {
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', () => initSmokingStatusCode());
    } else {
        initSmokingStatusCode();
    }
}
