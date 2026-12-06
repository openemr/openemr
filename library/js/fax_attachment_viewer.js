/**
 * Opens a fax attached to a message in the message center (interface/main/messages/messages.php).
 *
 * A fax module supplies the viewer request through OpenEMR\Events\Messaging\FaxAttachmentViewEvent, and
 * templates/interface/main/messages/fax_attachment_link.html.twig passes it to open(). The viewer replies
 * with JSON carrying the fax as base64 and its MIME type. parseReply() needs no DOM so that it can be
 * tested (tests/js/fax-attachment-viewer.test.js).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* global xl */

var faxAttachmentViewer = (function () {
    /**
     * The viewer's reply, parsed or as JSON text, to {bytes, mime}, or null when it carries no fax.
     */
    const parseReply = function (reply) {
        let data = reply;
        if (typeof reply === 'string') {
            try {
                data = JSON.parse(reply);
            } catch {
                return null;
            }
        }
        if (data === null || typeof data !== 'object'
            || typeof data.base64 !== 'string'
            || typeof data.mime !== 'string' || data.mime === '') {
            return null;
        }
        const base64 = data.base64.replace(/\s/g, '');
        if (base64 === '') {
            return null;
        }

        let binary;
        try {
            binary = atob(base64);
        } catch {
            return null;
        }
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        return {bytes: bytes, mime: data.mime};
    };

    const showFailure = function () {
        alert(xl('The fax could not be opened.'));
    };

    const showInWindow = function (fax) {
        const dataUrl = URL.createObjectURL(new Blob([fax.bytes], {type: fax.mime}));
        const width = window.innerWidth || document.documentElement.clientWidth || screen.width;
        const height = screen.height ? screen.height * 0.95
            : (window.innerHeight || document.documentElement.clientHeight || screen.height);
        const win = window.open(
            '', '',
            'toolbar=0, location=0, directories=0, status=0, menubar=0, '
            + 'scrollbars=0, resizable=0, copyhistory=0, '
            + 'width=' + width / 1.75 + ', height=' + height + ', top=10, left=' + width / 4
        );
        if (!win) {
            showFailure();
            return;
        }
        const frame = win.document.createElement('iframe');
        frame.setAttribute('width', '100%');
        frame.setAttribute('height', '100%');
        frame.style.border = 'none';
        frame.src = dataUrl;
        win.document.body.appendChild(frame);
    };

    /**
     * Posts the module's fields to its viewer and shows the fax in a new window.
     *
     * @param {Event|null} event The click on the attachment link.
     * @param {{url: string, fields: Object<string, string>}} request From the module's event listener.
     */
    const open = function (event, request) {
        if (event) {
            event.preventDefault();
        }
        try {
            top.restoreSession();
        } catch {
            console.log('Session restore failed!');
        }
        fetch(request.url, {method: 'POST', body: new URLSearchParams(request.fields), credentials: 'same-origin'})
            .then(function (response) {
                if (!response.ok) {
                    throw new Error('Fax viewer returned HTTP ' + response.status);
                }
                return response.text();
            })
            .then(function (reply) {
                const fax = parseReply(reply);
                if (fax === null) {
                    showFailure();
                    return;
                }
                showInWindow(fax);
            })
            .catch(showFailure);
        return false;
    };

    return {
        parseReply: parseReply,
        open: open
    };
})();

if (typeof module !== 'undefined' && module.exports) {
    module.exports = faxAttachmentViewer;
}
