/**
 * @jest-environment jsdom
 */

/**
 * Tests for the pure helper functions in portal/messaging/js/messages.js.
 * These helpers are the security-sensitive pieces of the messaging UI
 * (escaping, sanitizing); a regression here would re-introduce XSS.
 *
 * The module is an IIFE that doesn't export. It exposes a small test seam
 * at window.__OE_MESSAGES_TEST__ specifically for unit tests; production
 * code never reads from it.
 *
 * Run with: npm run test:js -- tests/js/portal-messaging-helpers.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

// jsdom doesn't load external scripts referenced in HTML, so we inject the
// libraries the messaging code needs (DOMPurify) and the module source itself
// before reading off the test seam.

const DOMPurify = require('dompurify');
global.window.DOMPurify = DOMPurify(global.window);
global.DOMPurify = global.window.DOMPurify;

// Load the module source. It IIFEs on load and attaches to window.
function loadModule(relativePath) {
    const src = fs.readFileSync(path.resolve(__dirname, '../../', relativePath), 'utf8');
    new Function('window', 'document', 'DOMPurify', src)(
        global.window,
        global.window.document,
        global.window.DOMPurify
    );
}

// messages.js requires window.OE_MESSAGES_CONFIG and a few DOM elements at
// init time. Stub the config; the DOM elements just need to exist.
global.window.OE_MESSAGES_CONFIG = {
    inboxItems: [],
    userproper: 'Test User',
    isPortal: 1,
    isDashboard: false,
    authrecips: [],
    csrf: 'test-csrf-token',
    strings: {
        forwardedRe: 'Fwd: ',
        confirmOne: 'Archive?',
        confirmAll: 'Archive selected?',
        sendingToSelf: 'Sending to yourself!',
        conversationFrom: 'Conversation from',
        regarding: 'regarding',
        onPrep: 'on',
        archiveTitle: 'Archive this',
        composeReplyTitle: 'Reply',
        composeNewTitle: 'Compose',
        sendUnconfirmed: 'Unconfirmed',
        forwardUnconfirmed: 'Forward unconfirmed',
        sentUnavailable: 'Sent unavailable'
    }
};

// Stub jQuery and Audio constructor; the IIFE doesn't actually use them at
// load-time but the parser still needs them defined.
global.window.$ = () => ({ on: () => {}, modal: () => {}, summernote: () => {} });
global.$ = global.window.$;
global.window.Audio = function () { return {}; };

loadModule('portal/messaging/js/messages.js');

const messagesHelpers = global.window.__OE_MESSAGES_TEST__;

// ---------------------------------------------------------------------------
// messages.js: escapeHtml — the load-bearing XSS guard for every ${} in
// template literals fed into innerHTML.
// ---------------------------------------------------------------------------
describe('messages.js escapeHtml', () => {
    const { escapeHtml } = messagesHelpers;

    test('escapes script tags', () => {
        expect(escapeHtml('<script>alert(1)</script>')).toBe('&lt;script&gt;alert(1)&lt;/script&gt;');
    });

    test('escapes double quotes so values can\'t break out of double-quoted attributes (CWE-79)', () => {
        // Regression: an earlier textContent-based implementation left " untouched,
        // letting a stored message title like `" autofocus onfocus="alert(1)` break
        // out of data-mtitle="${escapeHtml(sel.title)}" and inject event handlers.
        expect(escapeHtml('" autofocus onfocus="alert(1)'))
            .toBe('&quot; autofocus onfocus=&quot;alert(1)');
    });

    test('escapes single quotes so values can\'t break out of single-quoted attributes', () => {
        expect(escapeHtml("' onclick='alert(1)"))
            .toBe('&#39; onclick=&#39;alert(1)');
    });

    test('escapes ampersands', () => {
        expect(escapeHtml('A & B')).toBe('A &amp; B');
    });

    test('returns empty string for null/undefined', () => {
        expect(escapeHtml(null)).toBe('');
        expect(escapeHtml(undefined)).toBe('');
    });

    test('coerces non-strings via String()', () => {
        expect(escapeHtml(42)).toBe('42');
    });
});

// ---------------------------------------------------------------------------
// messages.js: escapeHtml in an actual attribute-context flow. Regression
// guard for the Aisle finding (CWE-79, vuln_c9c47f38) — verifies that a
// stored message title with attribute-breaking quotes cannot inject
// attributes when interpolated into a double-quoted attribute.
// ---------------------------------------------------------------------------
describe('messages.js escapeHtml in attribute context', () => {
    const { escapeHtml } = messagesHelpers;

    test('payload that broke out before now stays inside the attribute', () => {
        const malicious = '" autofocus onfocus="alert(1)';
        const html = `<button data-title="${escapeHtml(malicious)}"></button>`;

        // Parse the rendered HTML and inspect the actual DOM. No matter what
        // the source text looks like, the parser must see a single button with
        // exactly one attribute and no autofocus/onfocus injected.
        const div = document.createElement('div');
        div.innerHTML = html;
        const btn = div.querySelector('button');

        expect(btn).not.toBeNull();
        expect(btn.hasAttribute('autofocus')).toBe(false);
        expect(btn.hasAttribute('onfocus')).toBe(false);
        // The malicious string must survive as the literal attribute value.
        expect(btn.getAttribute('data-title')).toBe(malicious);
    });
});

// ---------------------------------------------------------------------------
// messages.js: htmlToText — used to produce the inbox-row body preview.
// Must strip HTML cleanly and not double-escape (regression: an earlier
// implementation returned jsText() which entity-escaped, then the caller
// escapeHtml'd again, producing &amp;lt; in previews).
// ---------------------------------------------------------------------------
describe('messages.js htmlToText', () => {
    const { htmlToText } = messagesHelpers;

    test('strips tags and returns plain text', () => {
        expect(htmlToText('<p>Hello <b>world</b></p>')).toBe('Hello world');
    });

    test('strips anchor and image tags (FORBID_TAGS)', () => {
        expect(htmlToText('See <a href="http://x">link</a> and <img alt="x">')).toBe('See link and ');
    });

    test('removes script payloads entirely', () => {
        // DOMPurify drops <script> elements; the textContent of the surviving
        // tree contains no executable trace.
        const result = htmlToText('<p>Safe</p><script>alert(1)</script>');
        expect(result).toBe('Safe');
        expect(result).not.toContain('alert');
    });

    test('returns plain text characters not entity-escaped', () => {
        // Regression: prior version returned jsText() which converted < & > to
        // entities; the calling code already escapeHtml'd before innerHTML.
        expect(htmlToText('A &amp; B')).toBe('A & B');
    });
});

// ---------------------------------------------------------------------------
// messages.js: limitTo — body-preview truncation.
// ---------------------------------------------------------------------------
describe('messages.js limitTo', () => {
    const { limitTo } = messagesHelpers;

    test('truncates strings longer than limit', () => {
        expect(limitTo('abcdefghij', 5)).toBe('abcde');
    });

    test('returns string unchanged when shorter than limit', () => {
        expect(limitTo('abc', 5)).toBe('abc');
    });

    test('handles empty / null inputs', () => {
        expect(limitTo('', 5)).toBe('');
        expect(limitTo(null, 5)).toBe('');
        expect(limitTo(undefined, 5)).toBe('');
    });
});

describe('messages.js secureMessageEditorOptions', () => {
    const { secureMessageEditorOptions } = messagesHelpers;

    test('does not offer links or uploaded media', () => {
        const options = secureMessageEditorOptions('225px');
        const buttons = options.toolbar.flatMap(group => group[1]);

        expect(buttons).not.toContain('link');
        expect(buttons).not.toContain('picture');
        expect(buttons).not.toContain('video');
        expect(options.disableDragAndDrop).toBe(true);
        expect(options.popover).toEqual({ image: [], link: [], air: [] });
    });
});

// ---------------------------------------------------------------------------
// messages.js: renderMessageBody — the only sink that passes user-supplied
// HTML straight into innerHTML. Must be DOMPurify-sanitized and must forbid
// <a> and <img> per OpenEMR policy.
// ---------------------------------------------------------------------------
describe('messages.js renderMessageBody', () => {
    const { renderMessageBody } = messagesHelpers;

    test('removes script tags entirely', () => {
        expect(renderMessageBody('<p>ok</p><script>alert(1)</script>')).not.toContain('<script');
        expect(renderMessageBody('<p>ok</p><script>alert(1)</script>')).not.toContain('alert');
    });

    test('strips on* event handlers', () => {
        expect(renderMessageBody('<div onclick="hack()">x</div>')).not.toContain('onclick');
    });

    test('forbids <a> and <img> tags', () => {
        expect(renderMessageBody('<a href="x">link</a>')).not.toContain('<a ');
        expect(renderMessageBody('<img src="x">')).not.toContain('<img');
    });

    test('preserves safe formatting tags', () => {
        const out = renderMessageBody('<p><b>bold</b> and <i>italic</i></p>');
        expect(out).toContain('<b>');
        expect(out).toContain('<i>');
        expect(out).toContain('<p>');
    });
});

// ---------------------------------------------------------------------------
// messages.js: paginate — chunks the filtered list into fixed-size pages.
// Off-by-one errors here would drop or duplicate inbox rows at page edges.
// ---------------------------------------------------------------------------
describe('messages.js paginate', () => {
    const { paginate } = messagesHelpers;
    const seq = n => Array.from({ length: n }, (_, i) => ({ id: i + 1 }));

    test('returns no pages for an empty list', () => {
        expect(paginate([], 20)).toEqual([]);
    });

    test('keeps a partial final page intact', () => {
        const pages = paginate(seq(25), 20);
        expect(pages).toHaveLength(2);
        expect(pages[0]).toHaveLength(20);
        expect(pages[1]).toHaveLength(5);
    });

    test('does not create an empty trailing page on an exact multiple', () => {
        const pages = paginate(seq(40), 20);
        expect(pages).toHaveLength(2);
        expect(pages[1]).toHaveLength(20);
    });

    test('fits a list smaller than one page on a single page', () => {
        const pages = paginate(seq(3), 20);
        expect(pages).toHaveLength(1);
        expect(pages[0].map(i => i.id)).toEqual([1, 2, 3]);
    });

    test('preserves item order across the page boundary', () => {
        const pages = paginate(seq(21), 20);
        expect(pages[0][19].id).toBe(20);
        expect(pages[1][0].id).toBe(21);
    });
});

// ---------------------------------------------------------------------------
// messages.js: groupChain — gathers a conversation thread by mail_chain.
// Threading bugs would either merge unrelated conversations or hide replies.
// ---------------------------------------------------------------------------
describe('messages.js groupChain', () => {
    const { groupChain } = messagesHelpers;
    const items = [
        { id: 1, mail_chain: 10 },
        { id: 2, mail_chain: 11 },
        { id: 3, mail_chain: 10 }
    ];

    test('returns only the messages sharing the chain id', () => {
        expect(groupChain(items, 10).map(i => i.id)).toEqual([1, 3]);
    });

    test('matches a numeric chain id stored as a string (loose equality)', () => {
        const stringChain = [{ id: 1, mail_chain: '10' }, { id: 2, mail_chain: '11' }];
        expect(groupChain(stringChain, 10).map(i => i.id)).toEqual([1]);
    });

    test('falls back to the full list for a non-numeric chain id', () => {
        const all = groupChain(items, NaN);
        expect(all.map(i => i.id)).toEqual([1, 2, 3]);
    });

    test('does not return the source array reference on the fallback path', () => {
        expect(groupChain(items, NaN)).not.toBe(items);
    });
});

// ---------------------------------------------------------------------------
// messages.js: lockReplyRecipient — a reply goes to the sender of the message.
// For staff the "To" dropdown lists every portal patient, so leaving it
// editable in a reply lets PHI go to the wrong patient with one stray click.
// ---------------------------------------------------------------------------
describe('messages.js lockReplyRecipient', () => {
    const { lockReplyRecipient } = messagesHelpers;

    function buildSelect(recips) {
        const select = document.createElement('select');
        recips.forEach(([value, text]) => {
            const opt = document.createElement('option');
            opt.value = value;
            opt.textContent = text;
            select.appendChild(opt);
        });
        return select;
    }

    test('selects the sender and disables the dropdown', () => {
        const select = buildSelect([['admin', 'Admin User'], ['pat1', 'Patient One'], ['pat2', 'Patient Two']]);

        lockReplyRecipient(select, 'pat2', 'Patient Two');

        expect(select.value).toBe('pat2');
        expect(select.disabled).toBe(true);
        expect(select.options).toHaveLength(3);
    });

    test('adds a sender missing from the list so the dropdown still shows them', () => {
        const select = buildSelect([['admin', 'Admin User'], ['pat1', 'Patient One']]);

        lockReplyRecipient(select, 'gone', 'Former Portal User');

        expect(select.value).toBe('gone');
        expect(select.selectedOptions[0].textContent).toBe('Former Portal User');
        expect(select.disabled).toBe(true);
        expect(select.options).toHaveLength(3);
    });

    test('falls back to the id when the sender has no name', () => {
        const select = buildSelect([['admin', 'Admin User']]);

        lockReplyRecipient(select, 'gone', '');

        expect(select.selectedOptions[0].textContent).toBe('gone');
    });

    test('clears and disables the dropdown when there is no sender id', () => {
        // The browser preselects the first entry; a reply with no sender must
        // not fall through to that unrelated recipient.
        const select = buildSelect([['admin', 'Admin User'], ['pat1', 'Patient One']]);
        expect(select.value).toBe('admin');

        const locked = lockReplyRecipient(select, '', 'Nobody');

        expect(locked).toBe(false);
        expect(select.value).toBe('');
        expect(select.selectedOptions).toHaveLength(0);
        expect(select.disabled).toBe(true);
        expect(select.options).toHaveLength(2);
    });

    test('reports whether the reply has a recipient', () => {
        const select = buildSelect([['admin', 'Admin User'], ['pat1', 'Patient One']]);

        expect(lockReplyRecipient(select, 'pat1', 'Patient One')).toBe(true);
    });

    test('tolerates a missing dropdown', () => {
        expect(lockReplyRecipient(null, 'pat1', 'Patient One')).toBe(false);
    });
});

// ---------------------------------------------------------------------------
// messages.js: sendMessage — reports why a message wasn't sent, so the compose
// window can stay open with the draft in it.
// ---------------------------------------------------------------------------
describe('messages.js sendMessage', () => {
    const { sendMessage } = messagesHelpers;
    const originalFetch = global.fetch;

    afterEach(() => {
        global.fetch = originalFetch;
    });

    function buildForm(taskName = 'add') {
        const form = document.createElement('form');
        form.action = 'https://example.test/portal/messaging/handle_note.php';
        const task = document.createElement('input');
        task.name = 'task';
        task.value = taskName;
        const body = document.createElement('textarea');
        body.name = 'inputBody';
        body.value = '<p>my draft & more</p>';
        const submit = document.createElement('button');
        submit.name = 'submit';
        submit.value = 'messages.php';
        form.append(task, body, submit);
        return form;
    }

    function answer(status, text) {
        global.fetch = jest.fn().mockResolvedValue({
            ok: status < 400,
            status: status,
            text: () => Promise.resolve(text)
        });
    }

    test('posts the form and reports no problem when the message is stored', async () => {
        answer(200, 'ok');

        await expect(sendMessage(buildForm())).resolves.toBeNull();

        const [url, options] = global.fetch.mock.calls[0];
        expect(url).toBe('https://example.test/portal/messaging/handle_note.php');
        expect(options.method).toBe('POST');
        // Without "submit", handle_note.php answers "ok" instead of redirecting.
        expect(Object.fromEntries(options.body)).toEqual({ task: 'add', inputBody: '<p>my draft & more</p>' });
    });

    test('gives the reason when the recipient is refused', async () => {
        answer(403, 'Vous ne pouvez pas &eacute;crire &agrave; ce destinataire.');

        await expect(sendMessage(buildForm())).resolves.toBe('Vous ne pouvez pas écrire à ce destinataire.');
    });

    test.each([
        ['the session ended and the login page came back', 200, '<html><body>Login</body></html>'],
        ['the server failed', 500, 'stack trace'],
        ['the refusal has no text', 403, '']
    ])('says it is unconfirmed when %s', async (reason, status, text) => {
        answer(status, text);

        await expect(sendMessage(buildForm())).resolves.toBe('Unconfirmed');
    });

    test('has its own message for a forward, which is saved in the chart and not the sent list', async () => {
        answer(500, 'stack trace');
        await expect(sendMessage(buildForm('forward'))).resolves.toBe('Forward unconfirmed');

        global.fetch = jest.fn().mockRejectedValue(new TypeError('Failed to fetch'));
        await expect(sendMessage(buildForm('forward'))).resolves.toBe('Forward unconfirmed');
    });

    test('gives up on a stalled request and says it is unconfirmed', async () => {
        jest.useFakeTimers();
        try {
            global.fetch = jest.fn((url, { signal }) => new Promise((resolve, reject) => {
                signal.addEventListener('abort', () => reject(new Error('timed out')));
            }));

            const result = sendMessage(buildForm());
            jest.advanceTimersByTime(30000);

            await expect(result).resolves.toBe('Unconfirmed');
        } finally {
            jest.useRealTimers();
        }
    });

    test('sends in browsers without AbortSignal.timeout, such as Safari 15', async () => {
        const original = AbortSignal.timeout;
        AbortSignal.timeout = undefined;
        try {
            answer(200, 'ok');

            await expect(sendMessage(buildForm())).resolves.toBeNull();
        } finally {
            AbortSignal.timeout = original;
        }
    });

    test('says it is unconfirmed when the request fails', async () => {
        global.fetch = jest.fn().mockRejectedValue(new TypeError('Failed to fetch'));

        await expect(sendMessage(buildForm())).resolves.toBe('Unconfirmed');
    });
});

// ---------------------------------------------------------------------------
// messages.js: showSending — a stored message leaves the page, so the draft
// can't be editable while it sends.
// ---------------------------------------------------------------------------
describe('messages.js showSending', () => {
    const { showSending } = messagesHelpers;
    const original$ = global.$;

    afterEach(() => {
        global.$ = original$;
    });

    test('locks the fields and the editor while sending, then unlocks them', () => {
        const summernote = jest.fn();
        global.$ = () => ({ summernote });
        const form = document.createElement('form');
        form.innerHTML = '<fieldset><input name="title"></fieldset><button type="submit"><i class="fa"></i></button>';
        const button = form.querySelector('button');

        showSending(button, true);
        expect(form.querySelector('input').matches(':disabled')).toBe(true);
        expect(button.disabled).toBe(true);
        expect(summernote).toHaveBeenLastCalledWith('disable');

        showSending(button, false);
        expect(form.querySelector('input').matches(':disabled')).toBe(false);
        expect(button.disabled).toBe(false);
        expect(summernote).toHaveBeenLastCalledWith('enable');
    });
});

// ---------------------------------------------------------------------------
// messages.js: selectSent — people check this folder before they send again,
// so a list that didn't load can't look like an empty one.
// ---------------------------------------------------------------------------
describe('messages.js selectSent', () => {
    const { getSentMessages, selectSent } = messagesHelpers;
    const originalFetch = global.fetch;
    const originalAlert = global.alert;
    const originalParam = global.$.param;

    beforeEach(() => {
        global.alert = jest.fn();
        global.$.param = params => new URLSearchParams(params).toString();
        document.body.innerHTML = '<a id="navSent"></a>';
    });

    afterEach(() => {
        global.fetch = originalFetch;
        global.alert = originalAlert;
        global.$.param = originalParam;
        document.body.innerHTML = '';
    });

    test.each([
        ['the list loads', '[]', 0],
        ['the login page comes back', '<html>Login</html>', 1]
    ])('warns only if the list is unavailable: %s', async (reason, text, warnings) => {
        global.fetch = jest.fn().mockResolvedValue({ ok: true, text: () => Promise.resolve(text) });
        await getSentMessages();
        selectSent();
        expect(global.alert).toHaveBeenCalledTimes(warnings);
    });

    test('warns when the request fails', async () => {
        global.fetch = jest.fn().mockRejectedValue(new TypeError('Failed to fetch'));
        await getSentMessages();
        selectSent();
        expect(global.alert).toHaveBeenCalledWith('Sent unavailable');
    });
});
