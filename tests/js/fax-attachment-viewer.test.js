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

/**
 * A stand-in for jQuery's $.post that settles the way the viewer would.
 */
const postThat = (outcome, reply) => jest.fn(() => {
    const chain = {
        done(callback) {
            if (outcome === 'done') {
                callback(reply);
            }
            return chain;
        },
        fail(callback) {
            if (outcome === 'fail') {
                callback();
            }
            return chain;
        }
    };
    return chain;
});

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
        delete global.$;
    });

    test('posts the module fields and shows the fax in a new window', () => {
        global.$ = {post: postThat('done', {base64: 'UERG', mime: 'application/pdf'})};
        const event = {preventDefault: jest.fn()};

        expect(viewer.open(event, request)).toBe(false);

        expect(event.preventDefault).toHaveBeenCalled();
        expect(global.$.post).toHaveBeenCalledWith(request.url, request.fields);
        expect(opened.querySelector('iframe').getAttribute('src')).toBe('blob:fax');
        expect(window.alert).not.toHaveBeenCalled();
    });

    test('still posts when the session cannot be restored', () => {
        global.$ = {post: postThat('done', {base64: 'UERG', mime: 'application/pdf'})};
        global.top.restoreSession = jest.fn(() => {
            throw new Error('no opener');
        });
        jest.spyOn(console, 'log').mockImplementation(() => {});

        viewer.open(null, request);

        expect(global.$.post).toHaveBeenCalled();
        expect(console.log).toHaveBeenCalledWith('Session restore failed!');
        console.log.mockRestore();
    });

    test('tells the user when the reply carries no fax', () => {
        global.$ = {post: postThat('done', 'Error: vendor login failed')};

        viewer.open(null, request);

        expect(window.alert).toHaveBeenCalledWith('The fax could not be opened.');
        expect(window.open).not.toHaveBeenCalled();
    });

    test('tells the user when the request fails', () => {
        global.$ = {post: postThat('fail')};

        viewer.open(null, request);

        expect(window.alert).toHaveBeenCalledWith('The fax could not be opened.');
    });

    test('tells the user when the browser blocks the window', () => {
        global.$ = {post: postThat('done', {base64: 'UERG', mime: 'application/pdf'})};
        window.open = jest.fn(() => null);

        viewer.open(null, request);

        expect(window.alert).toHaveBeenCalledWith('The fax could not be opened.');
    });
});
