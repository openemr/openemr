/**
 * Send a portal template request and tell the user whether it worked.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const ERROR_DURATION = 5000;
const BAD_REQUEST = 400;

/**
 * Resolves to true once the success message closes, or to false once the error message does.
 *
 * @param {string} url
 * @param {FormData} body
 * @param {object} options
 * @param {function(string, number, string, string): Promise} options.showAlert must escape its message
 * @param {number} options.duration how long the success message stays, in milliseconds
 * @param {string} options.errorMessage shown when the server gives no message meant for the user
 * @param {function} options.fetch
 * @returns {Promise<boolean>}
 */
export async function sendTemplateRequest(url, body, { showAlert, duration, errorMessage, fetch = window.fetch.bind(window) }) {
    let response;
    let text;
    try {
        response = await fetch(url, { method: 'POST', body });
        text = await response.text();
    } catch (error) {
        console.error('Error:', error);
        await showAlert(errorMessage, ERROR_DURATION, 'danger', 'lg');
        return false;
    }
    if (response.ok) {
        await showAlert(text, duration, 'success', 'lg');
        return true;
    }
    // Only a 400 carries a message for the user. Other errors may answer with a whole page.
    await showAlert(response.status === BAD_REQUEST ? text : errorMessage, ERROR_DURATION, 'danger', 'lg');
    return false;
}
