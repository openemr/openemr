/**
 * window_lock.js — one OpenEMR window per login.
 *
 * Patients are opened as patient tabs inside one window, never side by side
 * in two. A second main window of the same login (a duplicated browser tab, a
 * pasted link) finds the first over a BroadcastChannel and shows a lock screen
 * offering to move OpenEMR here; moving it locks the other window.
 *
 * The server keeps which window is in use (library/ajax/patient_tabs.php,
 * action claim_window). Every request names its window
 * (library/js/patient-tab-tagging.js), and the server refuses requests from
 * any other window, so a locked window cannot change anything even if the lock
 * screen is removed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// This window's ID. Requests name it once the window is in use or locked.
var oeWindowId = (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : String(Date.now()) + Math.random();
// 'pending' (first moments after load, requests not tagged), 'active', or 'locked'.
var oeWindowState = 'pending';

(function () {
    if (typeof BroadcastChannel !== 'function') {
        // No way to find other windows: just take over.
        $(function () {
            claimWindow();
        });
        return;
    }
    const channel = new BroadcastChannel('openemr-main-window-' + site_id_js);
    // How long to wait for another window to answer before taking over.
    const ANSWER_WAIT_MS = 400;
    let otherWindowAnswered = false;

    channel.onmessage = function (event) {
        const message = event.data || {};
        if (message.from === oeWindowId) {
            return;
        }
        if (message.type === 'hello' && oeWindowState === 'active') {
            channel.postMessage({type: 'here', from: oeWindowId});
        } else if (message.type === 'here' && oeWindowState === 'pending') {
            otherWindowAnswered = true;
            lockWindow(xl('OpenEMR is already open in another window.'));
        } else if (message.type === 'took_over' && oeWindowState === 'active') {
            lockWindow(xl('OpenEMR is now in use in another window.'));
        }
    };

    function lockWindow(text)
    {
        oeWindowState = 'locked';
        let lock = document.getElementById('oe-window-lock');
        if (!lock) {
            lock = document.createElement('div');
            lock.id = 'oe-window-lock';
            lock.setAttribute('role', 'alertdialog');
            lock.setAttribute('aria-modal', 'true');
            const message = document.createElement('p');
            message.className = 'h4 mb-3 oe-window-lock-message';
            const hint = document.createElement('p');
            hint.textContent = xl('Only one OpenEMR window can be used at a time, so two patients are never shown side by side.');
            const button = document.createElement('button');
            button.type = 'button';
            button.className = 'btn btn-primary';
            button.textContent = xl('Use OpenEMR in this window');
            button.addEventListener('click', function () {
                // Pages of this window are out of date; reload it as the window in use.
                claimWindow().then(function () {
                    channel.postMessage({type: 'took_over', from: oeWindowId});
                    window.location.reload();
                });
            });
            lock.append(message, hint, button);
            document.body.appendChild(lock);
        }
        lock.querySelector('.oe-window-lock-message').textContent = text;
    }

    $(function () {
        channel.postMessage({type: 'hello', from: oeWindowId});
        setTimeout(function () {
            if (!otherWindowAnswered && oeWindowState === 'pending') {
                claimWindow();
            }
        }, ANSWER_WAIT_MS);
    });
})();

function claimWindow()
{
    return new Promise(function (resolve) {
        $.ajax({
            type: 'POST',
            url: webroot_url + '/library/ajax/patient_tabs.php',
            headers: {'X-OpenEMR-Window-Claim': '1'},
            data: {action: 'claim_window', window: oeWindowId, csrf_token_form: csrf_token_js},
        }).always(function () {
            oeWindowState = 'active';
            resolve();
        });
    });
}
