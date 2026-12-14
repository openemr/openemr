/**
 * Names the OpenEMR window, and the patient tab, that every request comes from.
 *
 * Loaded on every page (config/config.yaml, autoload). The main window
 * (interface/main/tabs) knows its window ID and which patient tab each of its
 * frames belongs to. Requests carry them as X-OpenEMR-Window and
 * X-OpenEMR-Patient-Tab headers (XMLHttpRequest, jQuery ajax, fetch), or as
 * oe_window / oe_patient_tab fields (form posts). The server refuses a request
 * from a patient tab that is not the active one, or from a window not in use,
 * so it cannot act on the wrong patient. A page in a hidden patient's tab also
 * holds off going to another page until its patient is shown again, and each
 * page tells the main window which patient tab it was built for. See
 * docs/multi-patient-tabs.md.
 *
 * A classic script, not a module: it has to wrap XMLHttpRequest, fetch and
 * form posts before the page's own scripts run, and modules run only after
 * the page has been parsed. It has no imports or exports, so tests load it
 * like the browser does (tests/js/patient-tabs-request-tagging.test.js).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    function mainWindow()
    {
        try {
            const top = window.top;
            return top && typeof top.oeWindowState === 'string' ? top : null;
        } catch (e) {
            // A main window from another origin is not ours.
            return null;
        }
    }

    // The patient this page was built for, signed by the server (PatientPageStamp). Unlike
    // the patient tab worked out below, it stays true whichever frame or popup the page is in.
    function pageStamp()
    {
        const meta = document.querySelector('meta[name="oe-patient-page"]');
        return meta && meta.content ? meta.content : null;
    }

    // {window, patientTab, page} to send, any of them possibly null.
    function tags()
    {
        const main = mainWindow();
        const page = pageStamp();
        if (!main) {
            return {window: null, patientTab: null, page: page};
        }
        let patientTab = null;
        if (main !== window && typeof main.patientTabIdForWindow === 'function') {
            try {
                patientTab = main.patientTabIdForWindow(window);
            } catch (e) {
                patientTab = null;
            }
        }
        // While the window is still finding out whether it is the one in use, it
        // names no window, but its pages still name their patient tab.
        return {window: main.oeWindowState === 'pending' ? null : (main.oeWindowId || null), patientTab: patientTab, page: page};
    }

    // Requests resolve a relative URL against the document's base URL, and a
    // frame's origin can be its parent's (about:blank), so both come from the
    // document rather than location.
    function sameOrigin(url)
    {
        try {
            return new URL(url, document.baseURI).origin === window.origin;
        } catch (e) {
            return false;
        }
    }

    // A request refused because the most patients that may be open already
    // are (PatientTabLimitResponse): the main window shows the limit dialog.
    const LIMIT_HEADER = 'X-OpenEMR-Patient-Limit';
    function showPatientLimit()
    {
        const main = mainWindow();
        if (main && typeof main.showPatientLimit === 'function') {
            main.showPatientLimit();
        }
    }

    // A request refused because another patient was shown (PatientTabGuard):
    // the main window marks that patient tab "not saved".
    const REFUSED_HEADER = 'X-OpenEMR-Patient-Tab-Refused';
    function noteRefusal(patientTab)
    {
        const main = mainWindow();
        if (patientTab && main && typeof main.notePatientTabRefusal === 'function') {
            main.notePatientTabRefusal(patientTab);
        }
    }

    // A request refused because this window is not the one in use (another window
    // took over, or claimed the login at the same moment): lock this window.
    const WINDOW_REFUSED_HEADER = 'X-OpenEMR-Window-Not-In-Use';
    function lockWindow()
    {
        const main = mainWindow();
        if (main && typeof main.oeWindowNotInUse === 'function') {
            main.oeWindowNotInUse();
        }
    }

    // Act on a 409 the server explains in a header.
    function onConflict(status, header)
    {
        if (status !== 409) {
            return;
        }
        if (header(LIMIT_HEADER)) {
            showPatientLimit();
        }
        if (header(WINDOW_REFUSED_HEADER)) {
            lockWindow();
        }
        noteRefusal(header(REFUSED_HEADER));
    }

    const open = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function (method, url) {
        this.oeTagRequest = sameOrigin(url);
        return open.apply(this, arguments);
    };
    const send = XMLHttpRequest.prototype.send;
    XMLHttpRequest.prototype.send = function () {
        if (this.oeTagRequest) {
            const t = tags();
            if (t.window) {
                this.setRequestHeader('X-OpenEMR-Window', t.window);
            }
            if (t.patientTab) {
                this.setRequestHeader('X-OpenEMR-Patient-Tab', t.patientTab);
            }
            if (t.page) {
                this.setRequestHeader('X-OpenEMR-Patient-Page', t.page);
            }
            this.addEventListener('load', function () {
                onConflict(this.status, (name) => this.getResponseHeader(name));
            });
        }
        return send.apply(this, arguments);
    };

    if (typeof window.fetch === 'function') {
        const fetch = window.fetch;
        window.fetch = function (input, init) {
            const url = typeof input === 'string' || input instanceof URL ? String(input) : input.url;
            const t = tags();
            if (sameOrigin(url) && (t.window || t.patientTab || t.page)) {
                init = Object.assign({}, init);
                const headers = new Headers(init.headers || (input instanceof Request ? input.headers : undefined));
                if (t.window) {
                    headers.set('X-OpenEMR-Window', t.window);
                }
                if (t.patientTab) {
                    headers.set('X-OpenEMR-Patient-Tab', t.patientTab);
                }
                if (t.page) {
                    headers.set('X-OpenEMR-Patient-Page', t.page);
                }
                init.headers = headers;
            }
            const request = fetch.call(this, input, init);
            if (sameOrigin(url)) {
                request.then(function (response) {
                    onConflict(response.status, (name) => response.headers.get(name));
                }, function () {
                    // The caller handles a failed request.
                });
            }
            return request;
        };
    }

    function tagForm(form)
    {
        if (!(form instanceof HTMLFormElement) || (form.method || '').toLowerCase() !== 'post' || !sameOrigin(form.action || document.baseURI)) {
            return;
        }
        const t = tags();
        for (const [name, value] of [['oe_window', t.window], ['oe_patient_tab', t.patientTab], ['oe_patient_page', t.page]]) {
            let field = form.querySelector('input[type="hidden"][name="' + name + '"]');
            if (!value) {
                if (field) {
                    field.remove();
                }
                continue;
            }
            if (!field) {
                field = document.createElement('input');
                field.type = 'hidden';
                field.name = name;
                form.appendChild(field);
            }
            field.value = value;
        }
    }

    // Tell the main window which patient tab this page was built for, so it can cover a page
    // that is in another patient's frame (checkPatientPage() in patient-tabs.js).
    function reportPage()
    {
        const page = pageStamp();
        const main = mainWindow();
        if (page && main && main !== window && typeof main.checkPatientPage === 'function') {
            try {
                main.checkPatientPage(window, page.split('.')[0]);
            } catch (e) {
                // A page the main window cannot check stays as it is; the server still
                // refuses its requests.
            }
        }
    }
    if (document.readyState === 'complete') {
        reportPage();
    } else {
        window.addEventListener('load', reportPage);
    }

    // A page in a hidden patient's tab waits to go to another page until its patient is
    // shown again (holdPatientTabNavigation() in patient-tabs.js), so a refresh, a page
    // reached after a save, or a link that changes data acts for its own patient. Form
    // posts go on to the server, which refuses them (PatientTabGuard). Moves within the
    // page, to other sites, and back/forward are left alone. Browsers without the
    // Navigation API skip this.
    function holdWhileHidden(event)
    {
        if (!event.cancelable || event.destination.sameDocument || event.formData || event.navigationType === 'traverse' || !sameOrigin(event.destination.url)) {
            return;
        }
        const main = mainWindow();
        if (!main || main === window || typeof main.holdPatientTabNavigation !== 'function') {
            return;
        }
        let held = false;
        try {
            held = main.holdPatientTabNavigation(window, event.destination.url, event.navigationType);
        } catch (e) {
            held = false;
        }
        if (held) {
            event.preventDefault();
        }
    }
    if (window.navigation && typeof window.navigation.addEventListener === 'function') {
        window.navigation.addEventListener('navigate', holdWhileHidden);
    }

    // Submit buttons fire the submit event; form.submit() from script does not.
    document.addEventListener('submit', function (event) {
        tagForm(event.target);
    }, true);
    const submit = HTMLFormElement.prototype.submit;
    HTMLFormElement.prototype.submit = function () {
        tagForm(this);
        return submit.apply(this, arguments);
    };
})();
