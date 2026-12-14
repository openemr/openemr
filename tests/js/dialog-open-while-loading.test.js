/**
 * @jest-environment jsdom
 */

/**
 * Tests that dlgopen() shows an iframe dialog while the calling page is still loading.
 *
 * Run with: npm run test:js -- tests/js/dialog-open-while-loading.test.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

const fs = require('fs');
const path = require('path');

const src = fs.readFileSync(
    path.resolve(__dirname, '../../library/dialog.js'),
    'utf8'
);

// Sentinel returned by the timeout arm of a Promise.race, marking a promise
// that never settled.
const NEVER_SETTLED = Symbol('never settled');

let dlgopen;
let pendingReady;
let modal;

beforeEach(() => {
    document.body.innerHTML = '';

    // The top window, which is loaded and owns iframe dialogs. Under jsdom, top === window.
    const jQuery = require('jquery');
    window.jQuery = jQuery;
    modal = jest.fn(function () {
        return this;
    });
    jQuery.fn.modal = modal;
    window.webroot_url = '';
    window.set_opener = () => {};
    window.opener = null;
    window.includeScript = () => Promise.resolve();

    // The calling page's jQuery, on a page still loading: it holds every
    // DOM-ready callback instead of running it, and returns the document
    // wrapper as real jQuery does.
    pendingReady = [];
    const callingJQuery = Object.assign(function (selector, context) {
        if (typeof selector === 'function') {
            pendingReady.push(selector);
            return jQuery(document);
        }
        return jQuery(selector, context);
    }, jQuery);

    // dialog.js reads jQuery as a bare global; hand it the calling page's.
    dlgopen = new Function('jQuery', `${src}\nreturn dlgopen;`)(callingJQuery);
});

test('shows an iframe dialog before the calling page is ready', async () => {
    const promise = dlgopen('', 'loadingPageDlg', 'modal-mlg', 450, '', '', {
        type: 'iframe',
        url: 'user_admin.php?id=7',
    });

    // Raced so a dialog stuck behind the calling page's DOM ready fails the
    // assertion rather than timing out the test.
    const dialog = await Promise.race([
        promise,
        new Promise((resolve) => setTimeout(() => resolve(NEVER_SETTLED), 100)),
    ]);

    expect(dialog).not.toBe(NEVER_SETTLED);
    // Only dlgopen's dependency check is still waiting on the calling page.
    expect(pendingReady).toHaveLength(1);
    expect(modal).toHaveBeenCalledTimes(1);
    expect(document.querySelector("iframe[name='loadingPageDlg']")).not.toBeNull();
});
