/**
 * PHQ-9 severity label for a total score.
 *
 * Cut-points are 5, 10, 15 and 20 (Kroenke, Spitzer and Williams 2001,
 * https://doi.org/10.1046/j.1525-1497.2001.016009606.x), the same as in
 * interface/forms/phq9/report.php.
 *
 * This is a classic script, not a module, because the PHQ-9 form needs the
 * label while the page is still being parsed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/**
 * @param {number|string} total PHQ-9 total, 0 to 27
 * @returns {string} translated label
 */
globalThis.phq9SeverityLabel = function (total) {
    const score = Number(total);
    if (score >= 20) {
        return xl('Severe depressive disorder');
    }
    if (score >= 15) {
        return xl('Moderately severe depressive disorder');
    }
    if (score >= 10) {
        return xl('Moderate depressive disorder');
    }
    if (score >= 5) {
        return xl('Mild depressive disorder');
    }
    return score > 0 ? xl('Minimal depressive disorder') : xl('No depressive disorder');
};
