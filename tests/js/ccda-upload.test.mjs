/**
 * @jest-environment jsdom
 */

/**
 * The C-CDA import page names the files that could not be uploaded.
 *
 * Run with: npm run test:js -- tests/js/ccda-upload.test.mjs
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import { initCcdaUpload } from '../../public/js/carecoordination/ccda-upload.js';

const STORED = { ok: true };
const NOT_STORED = { ok: false };

/** Uploads files with these names, by drop or by picking them, and waits until the page submits its form. */
async function upload(names, answers, { drop = false } = {}) {
    document.body.innerHTML = `
        <div id="dragandrophandler">
            <form id="form_ccda_import">
                <input type="file" id="file_uploader" multiple
                    data-upload-url="/upload" data-document-category="7" data-file-location="" data-patient-id="00"
                    data-csrf-token="page-token" data-drop-image="/ark.png" data-uploading-message="Uploading"
                    data-unsupported-message="Wrong type for" data-failed-message="Problem with">
                <div id="uploadFlash" style="display: none"><span id="uploadFlashText"></span></div>
                <div id="status1" style="display: none"></div>
            </form>
        </div>`;
    const files = names.map((name) => new File(['<x/>'], name, { type: 'text/xml' }));
    const win = {
        FormData,
        alert: jest.fn(),
        fetch: jest.fn(async () => {
            const answer = answers.shift();
            if (answer instanceof Error) {
                throw answer;
            }
            return answer;
        }),
        scrollTo: jest.fn(),
        setInterval: jest.fn(),
    };
    const submitted = new Promise((resolve) => {
        document.getElementById('form_ccda_import').submit = resolve;
    });
    initCcdaUpload(document, win);
    if (drop) {
        const event = new Event('drop', { bubbles: true, cancelable: true });
        event.dataTransfer = { files };
        document.getElementById('dragandrophandler').dispatchEvent(event);
    } else {
        const input = document.getElementById('file_uploader');
        Object.defineProperty(input, 'files', { value: files });
        input.dispatchEvent(new Event('change'));
    }
    await submitted;
    return {
        alerts: win.alert.mock.calls.map(([message]) => message),
        sent: win.fetch.mock.calls.map(([, { body }]) => body.get('file').name),
        requests: win.fetch.mock.calls,
    };
}

describe('C-CDA upload', () => {
    beforeEach(() => {
        jest.spyOn(console, 'error').mockImplementation(() => {});
    });

    afterEach(() => {
        jest.restoreAllMocks();
    });

    test('says nothing when every file is stored', async () => {
        const { alerts, sent, requests } = await upload(['a.xml', 'b.ccd.xml', 'c.zip'], [STORED, STORED, STORED]);

        expect(alerts).toEqual([]);
        expect(sent).toEqual(['a.xml', 'b.ccd.xml', 'c.zip']);
        const [url, { method, body }] = requests[0];
        expect([url, method]).toEqual(['/upload', 'POST']);
        expect([body.get('document_category'), body.get('patient_id'), body.get('upload')]).toEqual(['7', '00', '1']);
        expect(body.get('csrf_token_form')).toBe('page-token');
        expect(document.getElementById('status1').style.display).toBe('');
    });

    test('names a file the server did not store, and sends the rest', async () => {
        const { alerts, sent } = await upload(['a.xml', 'b.xml', 'c.xml'], [STORED, NOT_STORED, STORED]);

        expect(alerts).toEqual(['Problem with: b.xml']);
        expect(sent).toEqual(['a.xml', 'b.xml', 'c.xml']);
    });

    test('names a file whose request failed, and sends the rest', async () => {
        const { alerts, sent } = await upload(['a.xml', 'b.xml'], [new TypeError('Failed to fetch'), STORED]);

        expect(alerts).toEqual(['Problem with: a.xml']);
        expect(sent).toEqual(['a.xml', 'b.xml']);
    });

    test('does not send a file of another type', async () => {
        const { alerts, sent } = await upload(['a.pdf', 'b.xml', 'c.txt'], [STORED]);

        expect(alerts).toEqual(['Wrong type for a.pdf | c.txt']);
        expect(sent).toEqual(['b.xml']);
    });

    test('uploads dropped files', async () => {
        const { sent } = await upload(['a.xml'], [STORED], { drop: true });

        expect(sent).toEqual(['a.xml']);
    });

    test('shows a file name as text', async () => {
        await upload(['<img src=x>.xml'], [STORED]);

        expect(document.querySelector('#status1 img')).toBeNull();
        expect(document.querySelector('#status1 .filename').textContent).toBe('<img src=x>.xml');
    });
});
