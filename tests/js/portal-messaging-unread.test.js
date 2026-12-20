/**
 * @jest-environment jsdom
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');
const DOMPurify = require('dompurify');

const readSource = file => fs.readFileSync(path.resolve(file), 'utf8');
const flush = () => new Promise(resolve => setTimeout(resolve, 0));

describe('portal unread badge synchronization', () => {
    let child;
    let postMessage;
    let initialize;
    let resolveAll;
    let resolveDelete;
    let fetch;
    let messages;

    beforeEach(() => {
        document.body.innerHTML = '<div id="secure-msgs"><iframe src="/portal/messaging/messages.php"></iframe></div>' +
            '<span id="secure-message-unread-count">stale</span>';
        child = document.querySelector('iframe').contentWindow;
        const doc = child.document;
        doc.open();
        doc.write('<!doctype html><html><body></body></html>');
        doc.close();
        doc.body.innerHTML = [
            ...['navInbox', 'navSent', 'navAll', 'navTrash', 'btnReadAll',
                'btnBatchDelete', 'btnPrev', 'btnNext'].map(id => `<button id="${id}"></button>`),
            '<table id="messageListTable"><tbody></tbody></table>',
            '<div id="messageDetail"><table><tbody id="chainTbody"></tbody></table></div>'
        ].join('');

        messages = [
            {id: 1, mail_chain: 10, message_status: 'Read', body: 'first'},
            {id: 2, mail_chain: 10, message_status: 'New', body: 'second'},
            {id: 3, mail_chain: 20, message_status: 'New', body: 'third'}
        ];
        child.OE_MESSAGES_CONFIG = {
            inboxItems: messages.map(item => ({...item})),
            authrecips: [],
            isPortal: true,
            strings: {}
        };
        const $ = () => ({on: () => {}});
        $.param = values => new URLSearchParams(values).toString();
        fetch = jest.fn((url, options) => {
            const task = new URLSearchParams(options.body).get('task');
            if (task === 'getall') {
                return new Promise(resolve => { resolveAll = resolve; });
            }
            if (task === 'delete') {
                return new Promise(resolve => { resolveDelete = resolve; });
            }
            return Promise.resolve({ok: true, text: async () => '[]'});
        });
        const addListener = jest.spyOn(doc, 'addEventListener').mockImplementation((type, callback) => {
            if (type === 'DOMContentLoaded') initialize = callback;
        });
        let parentListener;
        const parentAddListener = jest.spyOn(window, 'addEventListener').mockImplementation((type, callback) => {
            if (type === 'message') parentListener = callback;
        });
        const home = readSource('templates/portal/home.html.twig');
        const script = [...home.matchAll(/<script>([\s\S]*?)<\/script>/g)]
            .map(match => match[1]).find(source => source.includes('openemr.portal.unread-message-count'));
        new Function('window', 'document', script)(window, document);
        parentAddListener.mockRestore();
        postMessage = jest.spyOn(window, 'postMessage').mockImplementation((data, origin) => {
            parentListener({data, origin, source: child});
        });
        const source = readSource('portal/messaging/js/messages.js');
        new Function('window', 'document', 'DOMPurify', '$', 'fetch', 'confirm', source)(
            child, doc, DOMPurify(child), $, fetch, () => true
        );
        addListener.mockRestore();
        initialize();
    });

    afterEach(() => {
        postMessage?.mockRestore();
        document.body.innerHTML = '';
    });

    test('updates the parent badge after asynchronous inbox loading and search', async () => {
        const badge = document.getElementById('secure-message-unread-count');
        expect(badge.textContent).toBe('stale');
        resolveAll({ok: true, text: async () => JSON.stringify(messages)});
        await flush();
        expect(badge.textContent).toBe('2(New)');
        expect(badge.classList.contains('d-none')).toBe(false);
        expect(child.document.querySelectorAll('#messageListTable tbody tr')).toHaveLength(3);
    });

    test('updates the parent badge only after deleting the selected conversation', async () => {
        resolveAll({ok: true, text: async () => JSON.stringify(messages)});
        await flush();
        const badge = document.getElementById('secure-message-unread-count');
        child.document.querySelector('#messageListTable .msg-click').click();
        child.document.querySelector('.btn-delete-item').click();
        expect(badge.textContent).toBe('2(New)');
        resolveDelete({ok: true, text: async () => 'ok'});
        await flush();
        expect(badge.textContent).toBe('1(New)');
        expect(child.document.querySelectorAll('#messageListTable tbody tr')).toHaveLength(1);
        child.document.querySelector('#messageListTable .msg-click').click();
        await flush();
        expect(badge.textContent).toBe('0(New)');
        expect(badge.classList.contains('d-none')).toBe(true);
    });
});
