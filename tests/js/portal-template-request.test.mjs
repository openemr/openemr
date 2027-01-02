/**
 * @jest-environment jsdom
 */

/**
 * The portal template pages show a failed request as an error.
 *
 * Run with: npm run test:js -- tests/js/portal-template-request.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import { sendTemplateRequest } from '../../public/js/portal/template-request.js';

const answer = (status, text) => async () => ({ ok: status < 400, status, text: async () => text });

async function send(fetch) {
    const showAlert = jest.fn(async () => 'closed');
    const worked = await sendTemplateRequest('import_template.php', new FormData(), {
        showAlert,
        duration: 1500,
        errorMessage: 'Request failed',
        fetch,
    });
    return { worked, alerts: showAlert.mock.calls.map(([message, , type]) => [message, type]) };
}

describe('sendTemplateRequest', () => {
    test('shows the answer as a success', async () => {
        expect(await send(answer(200, 'Sent'))).toEqual({ worked: true, alerts: [['Sent', 'success']] });
    });

    test('shows the reason a request was refused as an error', async () => {
        expect(await send(answer(400, 'Invalid Request'))).toEqual({
            worked: false,
            alerts: [['Invalid Request', 'danger']],
        });
    });

    test.each([403, 500])('does not show the page a %i answers with', async (status) => {
        expect(await send(answer(status, '<html>Error page</html>'))).toEqual({
            worked: false,
            alerts: [['Request failed', 'danger']],
        });
    });

    test('tells the user when the server cannot be reached', async () => {
        const log = jest.spyOn(console, 'error').mockImplementation(() => {});
        const offline = async () => {
            throw new TypeError('Failed to fetch');
        };
        expect(await send(offline)).toEqual({ worked: false, alerts: [['Request failed', 'danger']] });
        expect(log).toHaveBeenCalledTimes(1);
        log.mockRestore();
    });

    test('waits for the message to close', async () => {
        let close;
        const showAlert = () => new Promise((resolve) => {
            close = resolve;
        });
        const settled = jest.fn();
        const sent = sendTemplateRequest('import_template.php', new FormData(), {
            showAlert,
            duration: 1500,
            errorMessage: 'Request failed',
            fetch: answer(200, 'Sent'),
        }).then(settled);
        await new Promise((resolve) => {
            setTimeout(resolve);
        });
        expect(settled).not.toHaveBeenCalled();
        close();
        await sent;
        expect(settled).toHaveBeenCalledWith(true);
    });
});
