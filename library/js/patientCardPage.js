/**
 * Behaviour shared by the patient's Demographics and Notes pages
 * (templates/patient/summary/_card_page.html.twig):
 *   - fills the cards whose contents load after the page (the fragment scripts);
 *   - remembers when a card is collapsed or expanded (user settings);
 *   - opens the dialogs the cards link to (delete patient, patient images, portal login);
 *   - marks a patient note done from the Messages card and reloads the card;
 *   - after a link switched patients (set_pid), shows the new patient in the app's patient bar.
 *
 * PatientCardPage.init(options) takes:
 *   csrfToken  the form CSRF token
 *   fragments  [{url, target, embedded, restoreSession}]: a script to fetch, the element to fill
 *   labels     {close, patientImages}: translated dialog text
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/* global dlgopen, tabbify */

(function (window, $) {
    'use strict';

    let options = {csrfToken: '', fragments: [], labels: {close: 'Close', patientImages: ''}};

    /**
     * Fetch a fragment script's HTML (a POST carrying the CSRF token).
     */
    async function fetchHtml(url, embedded = false, sessionRestore = false) {
        if (sessionRestore === true) {
            top.restoreSession();
        }
        const body = new FormData();
        body.append('csrf_token_form', options.csrfToken);
        if (embedded === true) {
            body.append('embeddedScreen', true);
        }
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        });
        return await response.text();
    }

    /**
     * Fetch a fragment script's HTML into the element with this id, if it is on the page.
     */
    async function placeHtml(url, divId, embedded = false, sessionRestore = false) {
        const target = document.getElementById(divId);
        if (target) {
            target.innerHTML = await fetchHtml(url, embedded, sessionRestore);
        }
    }

    /**
     * Save whether a card is now collapsed or expanded, and swap its expand/compress icon.
     */
    async function saveCardVisibility(event) {
        const targetId = event.currentTarget.getAttribute('data-target');
        const target = targetId ? document.querySelector(targetId) : null;
        if (!target || !target.classList.contains('collapse')) {
            return;
        }
        const icon = event.currentTarget.querySelector('.fa-expand, .fa-compress');
        if (icon) {
            icon.classList.toggle('fa-expand');
            icon.classList.toggle('fa-compress');
        }
        const body = new FormData();
        body.append('csrf_token_form', options.csrfToken);
        body.append('target', targetId.substring(1));
        // The collapse is toggling now, so it is about to be the opposite of what it is.
        body.append('mode', target.classList.contains('show') ? 0 : 1);
        top.restoreSession();
        await fetch('../../../library/ajax/user_settings.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: body
        });
    }

    /**
     * Open a link in a dialog instead of following it.
     */
    function dialogFor(selector, width, height, title, extra) {
        $(document).on('click', selector, function (event) {
            event.preventDefault();
            event.stopPropagation();
            dlgopen('', '', width, height, '', title, Object.assign({
                allowResize: true,
                allowDrag: true,
                dialogId: '',
                type: 'iframe',
                url: $(this).attr('href')
            }, extra));
        });
    }

    function closeButton() {
        return [{text: options.labels.close, close: true, style: 'secondary btn-sm'}];
    }

    function init(pageOptions) {
        options = Object.assign(options, pageOptions);

        // Bound on the headers themselves, so this runs before Bootstrap's document-level
        // handler starts the collapse and replaces the collapse class with collapsing.
        $('.card-title [data-toggle="collapse"][data-target]').on('click', saveCardVisibility);

        options.fragments.forEach(function (fragment) {
            placeHtml(fragment.url, fragment.target, fragment.embedded, fragment.restoreSession);
        });

        // Messages card: mark a note done, then reload the card.
        $(document).on('click', '.complete_btn', function () {
            const body = new FormData();
            body.append('csrf_token_form', options.csrfToken);
            fetch('pnotes_fragment.php?docUpdateId=' + encodeURIComponent($(this).attr('data-id')), {
                method: 'POST',
                credentials: 'same-origin',
                body: body
            }).then(function () {
                placeHtml('pnotes_fragment.php', 'pnotes_ps_expand');
            });
        });

        dialogFor('.deleter', 600, 360, '', {buttons: closeButton(), allowResize: false, allowDrag: false, dialogId: 'patdel'});
        dialogFor('.image_modal', 400, 300, options.labels.patientImages, {});
        dialogFor('.small_modal', 550, 550, '', {buttons: closeButton()});

        // The Demographics layout draws its groups as tabs.
        if (typeof tabbify === 'function') {
            tabbify();
        }
    }

    /**
     * Show the patient this page switched to in the app's patient bar and encounter list, and
     * open the encounter the link named, as the Dashboard's setMyPatient() does.
     * patient: {pid, name, pubpid, dobLabel, hasPicture, encounters: [{id, date, category}],
     * encounter: {id, date} or null} (PatientSwitch).
     */
    function showSwitchedPatient(patient) {
        const nav = parent.left_nav;
        nav.setPatient(patient.name, patient.pid, patient.pubpid, '', patient.dobLabel, patient.hasPicture);
        nav.setPatientEncounter(
            patient.encounters.map(function (e) { return e.id; }),
            patient.encounters.map(function (e) { return e.date; }),
            patient.encounters.map(function (e) { return e.category; })
        );
        nav.syncRadios();
        if (patient.encounter) {
            const params = new URLSearchParams({pid: patient.pid, set_encounter: patient.encounter.id});
            nav.setEncounter(patient.encounter.date, patient.encounter.id, 'enc');
            top.restoreSession();
            nav.loadFrame('enc2', 'enc', 'patient_file/encounter/encounter_top.php?' + params.toString());
        }
    }

    // Called by the delete-patient dialog after a successful delete.
    window.imdeleted = function () {
        top.clearPatient();
    };

    window.refreshme = function () {
        top.restoreSession();
        location.reload();
    };

    if (typeof window.load_location === 'undefined') {
        window.load_location = function (location) {
            top.restoreSession();
            document.location = location;
        };
    }

    window.PatientCardPage = {init: init, placeHtml: placeHtml, showSwitchedPatient: showSwitchedPatient};
})(window, jQuery);
