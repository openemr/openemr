/**
 * @jest-environment jsdom
 *
 * CSV import previews and commits must use the same translations.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

import { jest } from '@jest/globals';
import ko from 'knockout';
import { initLanguageCsvImport } from '../../public/js/language-csv-import.js';

const originalFetch = globalThis.fetch;
const response = { created: ['new'], updated: [], unchanged: 1, empty: 0 };
const message = 'Preview again';

function render() {
    const element = document.createElement('div');
    Object.assign(element.dataset, {
        rows: JSON.stringify([
            ['id', 'key', 'alternative', 'definition'],
            ['1', 'greeting', 'Hola', 'Bonne journée & à +'],
            ['2', 'name', 'Nombre', ''],
        ]),
        languageId: '7',
        csrfToken: 'token+&',
        previewStatus: 'Previewing',
        commitStatus: 'Committing',
        requestError: message,
    });
    initLanguageCsvImport(element, ko);
    return ko.dataFor(element);
}

beforeEach(() => {
    jest.spyOn(console, 'error').mockImplementation(() => {});
    globalThis.fetch = jest.fn().mockResolvedValue({ ok: true, json: async () => response });
});

afterEach(() => {
    jest.restoreAllMocks();
    globalThis.fetch = originalFetch;
});

test('posts the previewed rows without the header and keeps the same values when committing', async () => {
    const model = render();
    const pending = model.previewChanges();
    expect(model.mode()).toBe('processing');
    expect(model.processingStatus()).toBe('Previewing');
    await pending;
    expect(model.mode()).toBe('preview');
    expect(model.result()).toEqual(response);
    const [url, request] = fetch.mock.calls[0];
    expect(url).toBe('csv/commit_csv.php');
    expect(request.method).toBe('POST');
    expect(Object.fromEntries(request.body)).toEqual({
        lang_id: '7',
        csrf_token_form: 'token+&',
        translations: JSON.stringify([['greeting', 'Bonne journée & à +'], ['name', '']]),
        preview: 'true',
    });

    model.definition_choice(model.header[2]);
    const saved = { ...response, updated: ['greeting'] };
    fetch.mockResolvedValueOnce({ ok: true, json: async () => saved });
    const commit = model.commitChanges();
    expect(model.processingStatus()).toBe('Committing');
    await commit;
    expect(model.mode()).toBe('committed');
    expect(model.result()).toEqual(saved);
    expect(Object.fromEntries(fetch.mock.calls[1][1].body)).toEqual({
        ...Object.fromEntries(request.body), preview: 'false',
    });
});

test.each([
    ['HTTP error', { ok: false, status: 403, statusText: '' }, new Error('CSV import failed: HTTP 403')],
    ['invalid JSON', { ok: true, json: async () => JSON.parse('invalid') }, expect.any(SyntaxError)],
    ['unexpected response', { ok: true, json: async () => ({}) }, new Error('Invalid CSV import response')],
])('recovers from %s and uses the newly selected column on retry', async (_, failure, expectedError) => {
    const model = render();
    fetch.mockResolvedValueOnce(failure);
    await model.previewChanges();
    expect(console.error).toHaveBeenCalledWith(expectedError);
    expect(model.mode()).toBe('verify');
    expect(model.error()).toBe(message);

    model.definition_choice(model.header[2]);
    await model.previewChanges();
    expect(model.error()).toBeNull();
    expect(model.mode()).toBe('preview');
    expect(JSON.parse(fetch.mock.calls[1][1].body.get('translations'))).toEqual([
        ['greeting', 'Hola'], ['name', 'Nombre'],
    ]);
});

test('returns to verification without resubmitting when the commit response is lost', async () => {
    const model = render();
    await model.previewChanges();
    const offline = new TypeError('offline');
    fetch.mockRejectedValueOnce(offline);
    await model.commitChanges();
    expect(console.error).toHaveBeenCalledWith(offline);
    expect(model.mode()).toBe('verify');
    expect(model.error()).toBe(message);
    expect(fetch).toHaveBeenCalledTimes(2);
});
