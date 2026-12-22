/**
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
'use strict';

chrome.runtime.onMessage.addListener(function (message, sender, sendResponse) {
    if (!message || message.target !== 'org.openemr.openpgp') {
        return;
    }
    chrome.runtime.sendNativeMessage('org.openemr.openpgp', message.payload, function (response) {
        sendResponse(response || { ok: false, error: 'no response' });
    });
    return true;
});
