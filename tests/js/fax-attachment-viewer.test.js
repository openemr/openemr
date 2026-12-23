/**
 * @jest-environment jsdom
 */

/**
 * Tests for opening a fax attached to a message (library/js/fax_attachment_viewer.js).
 *
 * Run with: npm run test:js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const viewer = require('../../library/js/fax_attachment_viewer.js');

const request = {url: '/viewFax?type=fax', fields: {docid: '42', csrf_token_form: 'token'}};

const pdfReply = JSON.stringify({base64: 'UERG', mime: 'application/pdf'});

/**
 * A stand-in for fetch() that answers with the given status and body.
 */
const respondWith = (status, body = '') => jest.fn(() => Promise.resolve({
    ok: status >= 200 && status < 300,
    status: status,
    text: () => Promise.resolve(body)
}));

// Let the fetch promise chain run to the end.
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('parseReply', () => {
    test('decodes a parsed reply', () => {
        const fax = viewer.parseReply({base64: 'UERG', mime: 'application/pdf'});

        expect(fax.mime).toBe('application/pdf');
        expect(Array.from(fax.bytes)).toEqual([80, 68, 70]);
    });

    test('decodes a reply sent as JSON text and ignores whitespace in the base64', () => {
        const fax = viewer.parseReply(JSON.stringify({base64: 'UE\nRG', mime: 'image/tiff'}));

        expect(fax.mime).toBe('image/tiff');
        expect(Array.from(fax.bytes)).toEqual([80, 68, 70]);
    });

    test.each([
        ['text that is not JSON', 'Error: not authorized'],
        ['null', null],
        ['no base64', {mime: 'application/pdf'}],
        ['empty base64', {base64: '', mime: 'application/pdf'}],
        ['whitespace-only base64', {base64: ' \n\t', mime: 'application/pdf'}],
        ['no mime', {base64: 'UERG'}],
        ['base64 that does not decode', {base64: '@@@', mime: 'application/pdf'}],
    ])('%s gives null', (name, reply) => {
        expect(viewer.parseReply(reply)).toBeNull();
    });
});

describe('open', () => {
    let opened;

    beforeEach(() => {
        global.xl = jest.fn((text) => text);
        global.top.restoreSession = jest.fn();
        window.alert = jest.fn();
        URL.createObjectURL = jest.fn(() => 'blob:fax');
        opened = document.implementation.createHTMLDocument('fax');
        window.open = jest.fn(() => ({document: opened}));
    });

    afterEach(() => {
        delete global.fetch;
    });

    test('posts the module fields and shows the fax in a new window', async () => {
        global.fetch = respondWith(200, pdfReply);
        const event = {preventDefault: jest.fn()};

        expect(viewer.open(event, request)).toBe(false);
        await settle();

        expect(event.preventDefault).toHaveBeenCalled();
        const [url, init] = global.fetch.mock.calls[0];
        expect(url).toBe(request.url);
        expect(init.method).toBe('POST');
        expect(Object.fromEntries(init.body)).toEqual(request.fields);
        expect(opened.querySelector('iframe').getAttribute('src')).toBe('blob:fax');
        expect(window.alert).not.toHaveBeenCalled();
    });

    test('still posts when the session cannot be restored', async () => {
        global.fetch = respondWith(200, pdfReply);
        global.top.restoreSession = jest.fn(() => {
            throw new Error('no opener');
        });
        jest.spyOn(console, 'log').mockImplementation(() => {});

        viewer.open(null, request);
        await settle();

        expect(global.fetch).toHaveBeenCalled();
        expect(console.log).toHaveBeenCalledWith('Session restore failed!');
        console.log.mockRestore();
    });

    test('tells the user when the reply carries no fax', async () => {
        global.fetch = respondWith(200, 'Error: vendor login failed');

        viewer.open(null, request);
        await settle();

        expect(window.alert).toHaveBeenCalledWith('The fax could not be opened.');
        expect(window.open).not.toHaveBeenCalled();
    });

    test('tells the user when the viewer answers with an error status', async () => {
        global.fetch = respondWith(403);

        viewer.open(null, request);
        await settle();

        expect(window.alert).toHaveBeenCalledWith('The fax could not be opened.');
        expect(window.open).not.toHaveBeenCalled();
    });

    test('tells the user when the request fails', async () => {
        global.fetch = jest.fn(() => Promise.reject(new TypeError('network down')));

        viewer.open(null, request);
        await settle();

        expect(window.alert).toHaveBeenCalledWith('The fax could not be opened.');
    });

    test('tells the user when the browser blocks the window', async () => {
        global.fetch = respondWith(200, pdfReply);
        window.open = jest.fn(() => null);

        viewer.open(null, request);
        await settle();

        expect(window.alert).toHaveBeenCalledWith('The fax could not be opened.');
    });
});
