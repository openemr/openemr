/**
 * @jest-environment jsdom
 */

/**
 * Request tagging (public/js/patient-tabs/request-tagging.js): a page in a
 * frame of the main window names its window and patient tab on every request,
 * a refused request is passed on to the main window, and a loaded page tells the
 * main window which patient tab it was built for.
 *
 * The script is loaded into an iframe of this test page, as it is loaded into
 * the frames of the main window. This page plays the main window.
 *
 * Run with: npm run test:js -- tests/js/patient-tabs-request-tagging.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const SCRIPT = fs.readFileSync(path.join(__dirname, '../../public/js/patient-tabs/request-tagging.js'), 'utf8');

let frame;
let frameFetch;

// A frame of the main window with the tagging script loaded, its fetch answering with response.
// With stamp, the page carries the server's page stamp (Header::setupHeader()).
function loadFrame(response = { status: 200, headers: new Headers() }, stamp = null) {
    frame = document.createElement('iframe');
    document.body.appendChild(frame);
    // jsdom has no Navigation API: a stand-in the script can listen on.
    frame.contentWindow.navigation = new EventTarget();
    frameFetch = jest.fn(() => Promise.resolve(response));
    // jsdom has no fetch API in frames: give this one a stand-in fetch and the test page's Headers.
    frame.contentWindow.fetch = frameFetch;
    frame.contentWindow.Headers = Headers;
    frame.contentWindow.Request = typeof Request === 'function' ? Request : class Request {};
    if (stamp) {
        const meta = frame.contentWindow.document.createElement('meta');
        meta.name = 'oe-patient-page';
        meta.content = stamp;
        frame.contentWindow.document.head.appendChild(meta);
    }
    const script = frame.contentWindow.document.createElement('script');
    script.textContent = SCRIPT;
    frame.contentWindow.document.head.appendChild(script);
    return frame.contentWindow;
}

beforeEach(() => {
    window.oeWindowId = 'w1';
    window.oeWindowState = 'active';
    window.patientTabIdForWindow = jest.fn(() => 'tab1');
    window.showPatientLimit = jest.fn();
    window.notePatientTabRefusal = jest.fn();
    window.checkPatientPage = jest.fn();
    window.holdPatientTabNavigation = jest.fn(() => false);
});

afterEach(() => {
    document.body.innerHTML = '';
    for (const name of ['oeWindowId', 'oeWindowState', 'patientTabIdForWindow', 'showPatientLimit', 'notePatientTabRefusal', 'checkPatientPage', 'holdPatientTabNavigation']) {
        delete window[name];
    }
});

describe('fetch', () => {
    test('names the window and the patient tab', async () => {
        const win = loadFrame();
        await win.fetch('/library/ajax/x.php', { method: 'POST' });
        const headers = frameFetch.mock.calls[0][1].headers;
        expect(headers.get('X-OpenEMR-Window')).toBe('w1');
        expect(headers.get('X-OpenEMR-Patient-Tab')).toBe('tab1');
        expect(window.patientTabIdForWindow).toHaveBeenCalledWith(win);
    });

    test('names its patient tab but no window while the window is still finding out whether it is the one in use', async () => {
        window.oeWindowState = 'pending';
        const win = loadFrame();
        await win.fetch('/library/ajax/x.php');
        const headers = frameFetch.mock.calls[0][1].headers;
        expect(headers.get('X-OpenEMR-Window')).toBeNull();
        expect(headers.get('X-OpenEMR-Patient-Tab')).toBe('tab1');
    });

    test("sends the page's stamp", async () => {
        const win = loadFrame(undefined, 'tab1.10.abc');
        await win.fetch('/library/ajax/x.php', { method: 'POST' });
        expect(frameFetch.mock.calls[0][1].headers.get('X-OpenEMR-Patient-Page')).toBe('tab1.10.abc');
    });

    test('sends no stamp from a page built with no patient shown', async () => {
        const win = loadFrame();
        await win.fetch('/library/ajax/x.php', { method: 'POST' });
        expect(frameFetch.mock.calls[0][1].headers.get('X-OpenEMR-Patient-Page')).toBeNull();
    });

    test("a page outside the main window (a popup) still sends its stamp", async () => {
        delete window.oeWindowState;
        const win = loadFrame(undefined, 'tab1.10.abc');
        await win.fetch('/library/ajax/x.php', { method: 'POST' });
        const headers = frameFetch.mock.calls[0][1].headers;
        expect(headers.get('X-OpenEMR-Patient-Page')).toBe('tab1.10.abc');
        expect(headers.get('X-OpenEMR-Patient-Tab')).toBeNull();
    });

    test('names nothing on a request to another site', async () => {
        const win = loadFrame();
        await win.fetch('https://example.org/x');
        expect(frameFetch.mock.calls[0][1]).toBeUndefined();
    });

    test('a refusal for a patient tab is passed to the main window', async () => {
        const win = loadFrame({ status: 409, headers: new Headers({ 'X-OpenEMR-Patient-Tab-Refused': 'tab1' }) });
        await win.fetch('/library/ajax/x.php');
        await Promise.resolve();
        expect(window.notePatientTabRefusal).toHaveBeenCalledWith('tab1');
        expect(window.showPatientLimit).not.toHaveBeenCalled();
    });

    test('a refusal because another window is in use locks this window', async () => {
        window.oeWindowNotInUse = jest.fn();
        const win = loadFrame({ status: 409, headers: new Headers({ 'X-OpenEMR-Window-Not-In-Use': '1' }) });
        await win.fetch('/library/ajax/x.php');
        await Promise.resolve();
        expect(window.oeWindowNotInUse).toHaveBeenCalledTimes(1);
        delete window.oeWindowNotInUse;
    });

    test('a refusal at the max shows the limit dialog', async () => {
        const win = loadFrame({ status: 409, headers: new Headers({ 'X-OpenEMR-Patient-Limit': '4' }) });
        await win.fetch('/library/ajax/x.php');
        await Promise.resolve();
        expect(window.showPatientLimit).toHaveBeenCalled();
        expect(window.notePatientTabRefusal).not.toHaveBeenCalled();
    });
});

describe('XMLHttpRequest', () => {
    test('names the window and the patient tab', () => {
        const win = loadFrame();
        const setHeader = jest.spyOn(win.XMLHttpRequest.prototype, 'setRequestHeader');
        const xhr = new win.XMLHttpRequest();
        xhr.open('POST', '/library/ajax/x.php');
        xhr.send();
        expect(setHeader).toHaveBeenCalledWith('X-OpenEMR-Window', 'w1');
        expect(setHeader).toHaveBeenCalledWith('X-OpenEMR-Patient-Tab', 'tab1');
        xhr.abort();
    });

    test("sends the page's stamp", () => {
        const win = loadFrame(undefined, 'tab1.10.abc');
        const setHeader = jest.spyOn(win.XMLHttpRequest.prototype, 'setRequestHeader');
        const xhr = new win.XMLHttpRequest();
        xhr.open('POST', '/library/ajax/x.php');
        xhr.send();
        expect(setHeader).toHaveBeenCalledWith('X-OpenEMR-Patient-Page', 'tab1.10.abc');
        xhr.abort();
    });
});

describe('form posts', () => {
    function postForm(win, action = '/interface/x.php') {
        const form = win.document.createElement('form');
        form.method = 'post';
        form.action = action;
        win.document.body.appendChild(form);
        form.dispatchEvent(new win.Event('submit', { cancelable: true }));
        return form;
    }

    function field(form, name) {
        const input = form.querySelector('input[name="' + name + '"]');
        return input ? input.value : null;
    }

    test('carry the window and the patient tab as fields', () => {
        const form = postForm(loadFrame());
        expect(field(form, 'oe_window')).toBe('w1');
        expect(field(form, 'oe_patient_tab')).toBe('tab1');
    });

    test("carry the page's stamp as a field", () => {
        const form = postForm(loadFrame(undefined, 'tab1.10.abc'));
        expect(field(form, 'oe_patient_page')).toBe('tab1.10.abc');
    });

    test('a form posted to another site carries nothing', () => {
        const form = postForm(loadFrame(), 'https://example.org/x');
        expect(field(form, 'oe_window')).toBeNull();
    });

    test('a form posted again after its page changed patient tab carries the new one', () => {
        const win = loadFrame();
        const form = postForm(win);
        window.patientTabIdForWindow.mockReturnValue(null);
        form.dispatchEvent(new win.Event('submit', { cancelable: true }));
        expect(field(form, 'oe_patient_tab')).toBeNull();
        expect(field(form, 'oe_window')).toBe('w1');
    });
});

describe('a loaded page', () => {
    test('tells the main window which patient tab it was built for', () => {
        const win = loadFrame(undefined, 'tab2.20.abc');
        expect(window.checkPatientPage).toHaveBeenCalledWith(win, 'tab2');
    });

    test('built with no patient shown tells it nothing', () => {
        loadFrame();
        expect(window.checkPatientPage).not.toHaveBeenCalled();
    });

    test('outside the main window (a popup) tells it nothing', () => {
        delete window.oeWindowState;
        loadFrame(undefined, 'tab2.20.abc');
        expect(window.checkPatientPage).not.toHaveBeenCalled();
    });

    test('waits for its load event when it is still loading', () => {
        const win = loadFrame();
        const meta = win.document.createElement('meta');
        meta.name = 'oe-patient-page';
        meta.content = 'tab2.20.abc';
        win.document.head.appendChild(meta);
        Object.defineProperty(win.document, 'readyState', { value: 'loading', configurable: true });
        const script = win.document.createElement('script');
        script.textContent = SCRIPT;
        win.document.head.appendChild(script);
        expect(window.checkPatientPage).not.toHaveBeenCalled();
        win.dispatchEvent(new win.Event('load'));
        expect(window.checkPatientPage).toHaveBeenCalledWith(win, 'tab2');
    });
});

describe('going to another page', () => {
    // A navigate event as the browser fires it, for a link click unless told otherwise.
    function navigate(win, options = {}) {
        const event = new Event('navigate', { cancelable: options.cancelable ?? true });
        Object.assign(event, {
            destination: { url: new URL(options.url ?? '/interface/patient_file/summary/demographics.php', 'http://localhost').href, sameDocument: options.sameDocument ?? false },
            formData: options.formData ?? null,
            navigationType: options.navigationType ?? 'push',
        });
        win.navigation.dispatchEvent(event);
        return event;
    }

    test("in a hidden patient's tab is held by the main window and cancelled here", () => {
        window.holdPatientTabNavigation = jest.fn(() => true);
        const win = loadFrame();

        const event = navigate(win, { navigationType: 'reload' });

        expect(event.defaultPrevented).toBe(true);
        expect(window.holdPatientTabNavigation).toHaveBeenCalledWith(win, 'http://localhost/interface/patient_file/summary/demographics.php', 'reload');
    });

    test('in the shown patient\'s tab, or a shared tab, goes ahead', () => {
        const win = loadFrame();

        expect(navigate(win).defaultPrevented).toBe(false);
        expect(window.holdPatientTabNavigation).toHaveBeenCalled();
    });

    test.each([
        ['a form post, which the server refuses itself', { formData: {} }],
        ['a move within the page', { sameDocument: true }],
        ['back or forward', { navigationType: 'traverse' }],
        ['another site', { url: 'https://example.com/' }],
        ['one the browser does not let the page cancel', { cancelable: false }],
    ])('is not held for %s', (name, options) => {
        window.holdPatientTabNavigation = jest.fn(() => true);
        const win = loadFrame();

        expect(navigate(win, options).defaultPrevented).toBe(false);
        expect(window.holdPatientTabNavigation).not.toHaveBeenCalled();
    });
});
