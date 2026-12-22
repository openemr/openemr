/**
 * Browser helpers for the OpenPGP companion extension and WebAuthn step.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
(function () {
    'use strict';

    var NATIVE_APP = 'org.openemr.openpgp';
    var moduleBase = '';
    var current = document.currentScript;
    if (current && current.src) {
        moduleBase = current.src.replace(/\/js\/smartcard\.js.*$/, '');
    }

    function companionRequest(payload) {
        return new Promise(function (resolve, reject) {
            if (typeof chrome !== 'undefined' && chrome.runtime && chrome.runtime.sendMessage) {
                chrome.runtime.sendMessage({ target: NATIVE_APP, payload: payload }, function (response) {
                    if (chrome.runtime.lastError) {
                        reject(new Error(chrome.runtime.lastError.message));
                        return;
                    }
                    resolve(response);
                });
                return;
            }
            window.postMessage({ source: 'openemr-openpgp-page', payload: payload }, window.location.origin);
            function onMessage(event) {
                if (!event.data || event.data.source !== 'openemr-openpgp-extension') {
                    return;
                }
                window.removeEventListener('message', onMessage);
                resolve(event.data.payload);
            }
            window.addEventListener('message', onMessage);
            setTimeout(function () {
                window.removeEventListener('message', onMessage);
                reject(new Error('companion timeout'));
            }, 15000);
        });
    }

    function heartbeatLoop() {
        companionRequest({ op: 'card_status' }).then(function (status) {
            var present = status && status.present ? '1' : '0';
            return fetch(moduleBase + '/card-heartbeat.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'present=' + present
            }).then(function (resp) {
                if (!resp.ok || present === '0') {
                    window.location.href = moduleBase + '/card-lock.php';
                }
            });
        }).catch(function () {
            fetch(moduleBase + '/card-heartbeat.php', {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: 'present=0'
            });
        });
    }

    var signBtn = document.getElementById('card-sign-btn');
    if (signBtn) {
        signBtn.addEventListener('click', function () {
            var payloadEl = document.getElementById('card-payload');
            var payload = payloadEl ? payloadEl.textContent : '';
            companionRequest({ op: 'sign', payload: payload }).then(function (result) {
                var field = document.getElementById('card-signature');
                if (field && result && result.signature) {
                    field.value = result.signature;
                }
            });
        });
    }

    function b64ToBuf(b64) {
        var pad = '='.repeat((4 - (b64.length % 4)) % 4);
        var raw = atob((b64 + pad).replace(/-/g, '+').replace(/_/g, '/'));
        var buf = new Uint8Array(raw.length);
        for (var i = 0; i < raw.length; i++) {
            buf[i] = raw.charCodeAt(i);
        }
        return buf.buffer;
    }

    function bufToB64(buf) {
        var bytes = new Uint8Array(buf);
        var s = '';
        for (var i = 0; i < bytes.length; i++) {
            s += String.fromCharCode(bytes[i]);
        }
        return btoa(s).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/g, '');
    }

    var decryptButtons = document.querySelectorAll('.note-decrypt-btn');
    for (var d = 0; d < decryptButtons.length; d++) {
        decryptButtons[d].addEventListener('click', function (event) {
            var btn = event.currentTarget;
            var wrap = btn.parentNode;
            var cipherEl = wrap ? wrap.querySelector('.note-cipher') : null;
            var plainEl = wrap ? wrap.querySelector('.note-plain') : null;
            var ciphertext = cipherEl ? cipherEl.textContent : '';
            companionRequest({ op: 'decrypt', ciphertext: ciphertext }).then(function (result) {
                if (plainEl && result && result.plaintext) {
                    plainEl.textContent = result.plaintext;
                }
            });
        });
    }

    var certifyBtn = document.getElementById('wot-certify-btn');
    if (certifyBtn) {
        certifyBtn.addEventListener('click', function () {
            var fpEl = document.getElementById('wot-certify-fp');
            var notationEl = document.getElementById('wot-certify-notation');
            var fingerprint = fpEl ? fpEl.value : '';
            var notation = notationEl ? notationEl.value : '';
            companionRequest({ op: 'certify', fingerprint: fingerprint, notation: notation }).then(function (result) {
                var signed = document.getElementById('wot-signed-key');
                if (signed && result && result.certified_key) {
                    signed.value = result.certified_key;
                }
            });
        });
    }

    var webauthnRegBtn = document.getElementById('webauthn-register-btn');
    if (webauthnRegBtn) {
        webauthnRegBtn.addEventListener('click', function () {
            var challenge = document.getElementById('webauthn-reg-challenge').value;
            var csrf = document.getElementById('csrf').value;
            navigator.credentials.create({
                publicKey: {
                    challenge: b64ToBuf(challenge),
                    rp: { name: 'OpenEMR' },
                    user: {
                        id: b64ToBuf(challenge),
                        name: 'openemr-user',
                        displayName: 'OpenEMR user'
                    },
                    pubKeyCredParams: [{ type: 'public-key', alg: -7 }],
                    timeout: 60000,
                    attestation: 'none'
                }
            }).then(function (cred) {
                var body = new URLSearchParams();
                body.set('csrf_token_form', csrf);
                body.set('action', 'register');
                body.set('challenge_id', challenge);
                body.set('client_data_json', new TextDecoder().decode(cred.response.clientDataJSON));
                body.set('attestation_object', bufToB64(cred.response.attestationObject));
                return fetch(moduleBase + '/webauthn.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString()
                });
            }).then(function (resp) {
                var status = document.getElementById('webauthn-register-status');
                if (status) {
                    status.textContent = resp && resp.ok ? 'registered' : 'failed';
                }
            });
        });
    }

    var webauthnBtn = document.getElementById('webauthn-btn');
    if (webauthnBtn) {
        webauthnBtn.addEventListener('click', function () {
            var challenge = document.getElementById('webauthn-challenge').value;
            var csrf = document.getElementById('csrf').value;
            navigator.credentials.get({
                publicKey: {
                    challenge: b64ToBuf(challenge),
                    timeout: 60000,
                    userVerification: 'preferred'
                }
            }).then(function (assertion) {
                var body = new URLSearchParams();
                body.set('csrf_token_form', csrf);
                body.set('challenge_id', challenge);
                body.set('credential_id', bufToB64(assertion.rawId));
                body.set('client_data_json', new TextDecoder().decode(assertion.response.clientDataJSON));
                body.set('authenticator_data', bufToB64(assertion.response.authenticatorData));
                body.set('signature', bufToB64(assertion.response.signature));
                return fetch(moduleBase + '/webauthn.php', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                    body: body.toString()
                });
            }).then(function (resp) {
                if (resp && resp.ok) {
                    window.location.href = '../../../main/tabs/main.php';
                }
            });
        });
    }

    if (window.location.pathname.indexOf('/oe-module-openpgp/') === -1) {
        setInterval(heartbeatLoop, 10000);
        heartbeatLoop();
    }
}());
