/**
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
'use strict';

window.addEventListener('message', function (event) {
    if (event.source !== window || !event.data || event.data.source !== 'openemr-openpgp-page') {
        return;
    }
    chrome.runtime.sendMessage(
        { target: 'org.openemr.openpgp', payload: event.data.payload },
        function (response) {
            window.postMessage({ source: 'openemr-openpgp-extension', payload: response }, window.location.origin);
        }
    );
});
