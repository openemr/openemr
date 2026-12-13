/**
 * Names the OpenEMR window, and the patient tab, that every request comes from.
 *
 * Loaded on every page (config/config.yaml, autoload). The main window
 * (interface/main/tabs) knows its window ID and which patient tab each of its
 * frames belongs to. Requests carry them as X-OpenEMR-Window and
 * X-OpenEMR-Patient-Tab headers (XMLHttpRequest, jQuery ajax, fetch), or as
 * oe_window / oe_patient_tab fields (form posts). The server refuses a request
 * from a patient tab that is not the active one, or from a window not in use,
 * so it cannot act on the wrong patient. See docs/multi-patient-tabs.md.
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

    // {window, patientTab} to send, either possibly null.
    function tags()
    {
        const main = mainWindow();
        if (!main) {
            return {window: null, patientTab: null};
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
        return {window: main.oeWindowState === 'pending' ? null : (main.oeWindowId || null), patientTab: patientTab};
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
            if (sameOrigin(url) && (t.window || t.patientTab)) {
                init = Object.assign({}, init);
                const headers = new Headers(init.headers || (input instanceof Request ? input.headers : undefined));
                if (t.window) {
                    headers.set('X-OpenEMR-Window', t.window);
                }
                if (t.patientTab) {
                    headers.set('X-OpenEMR-Patient-Tab', t.patientTab);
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
        for (const [name, value] of [['oe_window', t.window], ['oe_patient_tab', t.patientTab]]) {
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
