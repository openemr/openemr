/**
 * patient_tabs.js — several patients open at once, one shown at a time.
 *
 * Each open patient has a patient tab. The tabs of a patient's chart (see
 * PATIENT_CHART_TAB_NAMES) belong to the patient that was active when they
 * opened. Switching patients "parks" the old patient's chart tabs — hides them
 * and renames them so name lookups such as navigateTab('pat') only find the
 * active patient's — and unparks the new patient's. Parked tabs keep their
 * iframes, so unsaved work survives the switch.
 *
 * The server keeps the list (library/ajax/patient_tabs.php) and sets the
 * session's main pid and encounter to the active patient's. Pages in a parked
 * tab name their tab on every request (library/js/patient-tab-tagging.js), and
 * the server refuses those requests, so a hidden tab can never write to the
 * patient that is shown. See docs/multi-patient-tabs.md.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// The tabs that make up a patient's chart. Every other tab is shared by all patients.
const PATIENT_CHART_TAB_NAMES = ['pat', 'enc', 'ens', 'rev', 'pop'];

// A colour and a shape for each open patient, so colour is never the only cue.
const PATIENT_TAB_MARKERS = ['●', '◆', '▲', '■', '★', '✚'];

function isPatientChartTabName(name)
{
    return PATIENT_CHART_TAB_NAMES.includes(name) || name.startsWith('flb_pat_');
}

function patient_tab_view_model(data, markerIndex)
{
    const self = this;
    self.id = data.id;
    self.pid = ko.observable(data.pid);
    self.fname = ko.observable(data.fname);
    self.lname = ko.observable(data.lname);
    self.dob = ko.observable(data.dob);
    self.sex = ko.observable(data.sex);
    self.pubpid = ko.observable(data.pubpid);
    self.lastUsed = ko.observable(data.lastUsed);
    self.markerIndex = markerIndex;
    self.marker = PATIENT_TAB_MARKERS[markerIndex % PATIENT_TAB_MARKERS.length];
    self.markerClass = 'patient-tab-marker-' + (markerIndex % PATIENT_TAB_MARKERS.length);
    self.similarName = ko.observable(false);
    self.unsaved = ko.observable(false);
    // The patient bar's view model, once the patient's dashboard has loaded.
    self.patient = null;
    // The chart tab that was showing when the user switched away.
    self.lastShownTabName = null;
    self.label = ko.pureComputed(function () {
        return self.lname() + ', ' + self.fname();
    });
    self.isActive = ko.pureComputed(function () {
        return app_view_model.application_data.activePatientTabId() === self.id;
    });
    self.update = function (fresh) {
        self.pid(fresh.pid);
        self.fname(fresh.fname);
        self.lname(fresh.lname);
        self.dob(fresh.dob);
        self.sex(fresh.sex);
        self.pubpid(fresh.pubpid);
        self.lastUsed(fresh.lastUsed);
    };
    return this;
}

app_view_model.application_data.patientTabs = ko.observableArray([]);
app_view_model.application_data.activePatientTabId = ko.observable(null);
app_view_model.application_data.patientTabsMax = ko.observable(1);
// Classes for the patient bar and content area: the shown patient's colour as an edge.
app_view_model.application_data.activePatientEdgeClass = ko.pureComputed(function () {
    const tab = activePatientTab();
    return tab ? 'patient-tab-edge ' + tab.markerClass : '';
});

function findPatientTab(id)
{
    return app_view_model.application_data.patientTabs().find((tab) => tab.id === id) || null;
}

function activePatientTab()
{
    return findPatientTab(app_view_model.application_data.activePatientTabId());
}

/**
 * The patient tab whose chart holds this window (a tab's iframe, or a frame
 * inside one), or null. library/js/patient-tab-tagging.js asks this so each
 * request can name its patient tab.
 */
function patientTabIdForWindow(win)
{
    const tabs = app_view_model.application_data.tabs.tabsList();
    for (let w = win; w && w !== window; w = w.parent) {
        const tab = tabs.find((t) => t.window === w);
        if (tab) {
            return tab.owner;
        }
        if (w === w.parent) {
            break;
        }
    }
    return null;
}

function patientTabsRequest(action, fields = {})
{
    return new Promise(function (resolve) {
        $.ajax({
            type: 'POST',
            url: webroot_url + '/library/ajax/patient_tabs.php',
            data: Object.assign({action: action, csrf_token_form: csrf_token_js}, fields),
            dataType: 'json',
        }).done(function (body, textStatus, xhr) {
            resolve({status: xhr.status, body: body});
        }).fail(function (xhr) {
            resolve({status: xhr.status, body: xhr.responseJSON || {}});
        });
    });
}

/**
 * Bring the patient tabs in line with the server's list.
 */
function syncPatientTabs(body)
{
    if (!body || !Array.isArray(body.tabs)) {
        return;
    }
    app_view_model.application_data.patientTabsMax(body.max || 1);
    const current = app_view_model.application_data.patientTabs();
    const usedMarkers = new Set();
    const kept = [];
    for (const fresh of body.tabs) {
        const existing = current.find((tab) => tab.id === fresh.id);
        if (existing) {
            existing.update(fresh);
            usedMarkers.add(existing.markerIndex);
            kept.push(existing);
        } else {
            kept.push(fresh);
        }
    }
    const next = kept.map(function (entry) {
        if (entry instanceof patient_tab_view_model) {
            return entry;
        }
        let marker = 0;
        while (usedMarkers.has(marker)) {
            marker++;
        }
        usedMarkers.add(marker);
        return new patient_tab_view_model(entry, marker);
    });
    // Tabs the server no longer has: drop their chart tabs too.
    for (const gone of current.filter((tab) => !next.includes(tab))) {
        closeChartTabsOf(gone.id);
    }
    app_view_model.application_data.patientTabs(next);
    markSimilarNames();
}

/**
 * Warn when two open patients could be mistaken for each other: same last
 * name, or the same first and last initial and birth year.
 */
function markSimilarNames()
{
    const tabs = app_view_model.application_data.patientTabs();
    const key = (tab) => (tab.lname() || '').trim().toLowerCase();
    for (const tab of tabs) {
        tab.similarName(tabs.some((other) => other !== tab && key(other) !== '' && key(other) === key(tab)));
    }
}

function chartTabsOf(patientTabId)
{
    return app_view_model.application_data.tabs.tabsList().filter((tab) => tab.owner === patientTabId);
}

function closeChartTabsOf(patientTabId)
{
    for (const tab of chartTabsOf(patientTabId)) {
        app_view_model.application_data.tabs.tabsList.remove(tab);
    }
}

/**
 * Chart tabs opened while no patient tab was active (the first patient, or a
 * patient opened before the patient tabs loaded) become patientTabId's. A Flow
 * Board tab names its own patient, so it is closed instead.
 */
function adoptOrphanChartTabs(patientTabId)
{
    for (const tab of app_view_model.application_data.tabs.tabsList().slice()) {
        if (tab.owner !== null || !isPatientChartTabName(tab.homeName)) {
            continue;
        }
        if (tab.homeName.startsWith('flb_pat_')) {
            app_view_model.application_data.tabs.tabsList.remove(tab);
        } else {
            tab.owner = patientTabId;
        }
    }
}

function parkChartTabsOf(patientTab)
{
    patientTab.lastShownTabName = null;
    for (const tab of chartTabsOf(patientTab.id)) {
        if (tab.visible()) {
            patientTab.lastShownTabName = tab.homeName;
        }
        tab.visible(false);
        tab.parked(true);
        // navigateTab() and friends find tabs by name: give the parked one a name no lookup uses.
        tab.name(tab.homeName + '~' + patientTab.id);
    }
    patientTab.unsaved(chartTabsOf(patientTab.id).some((tab) => tabHasUnsavedChanges(tab.window)));
    patientTab.patient = app_view_model.application_data.patient();
}

function unparkChartTabsOf(patientTab)
{
    for (const tab of chartTabsOf(patientTab.id)) {
        tab.parked(false);
        tab.name(tab.homeName);
    }
    patientTab.unsaved(false);
}

/**
 * Show patientTab's chart in place of the one shown now. The server has
 * already made it the active patient.
 */
function showPatientTab(patientTab)
{
    const previous = activePatientTab();
    if (previous === patientTab) {
        return;
    }
    if (previous) {
        parkChartTabsOf(previous);
    } else {
        adoptOrphanChartTabs(patientTab.id);
    }
    app_view_model.application_data.activePatientTabId(patientTab.id);
    unparkChartTabsOf(patientTab);
    app_view_model.application_data.patient(patientTab.patient);
    app_view_model.application_data.therapy_group(null);
    attendant_type = 'patient';
    app_view_model.attendant_template_type('patient-data-template');
    if (WindowTitleAddPatient) {
        top.document.title = WindowTitleBase + ' - ' + patientTab.label();
    }

    const shown = patientTab.lastShownTabName || 'pat';
    if (chartTabsOf(patientTab.id).length === 0 || patientTab.patient === null) {
        // Nothing of this patient's chart is open yet: open the dashboard.
        openPatientDashboard(patientTab.pid(), 0);
    } else {
        activateTabByName(shown, true);
    }
    flashPatientBar();
}

function openPatientDashboard(pid, encounter)
{
    const params = new URLSearchParams({set_pid: pid, csrf_token_form: csrf_token_js});
    if (encounter > 0) {
        params.set('set_encounterid', encounter);
    }
    navigateTab(webroot_url + '/interface/patient_file/summary/demographics.php?' + params, 'pat', function () {
        activateTabByName('pat', true);
    });
}

function flashPatientBar()
{
    const bar = document.getElementById('attendantData');
    if (!bar) {
        return;
    }
    bar.classList.remove('patient-tab-switched');
    // Restart the animation.
    void bar.offsetWidth;
    bar.classList.add('patient-tab-switched');
}

/**
 * Open a patient in a patient tab of its own (or switch to it when already
 * open). Entry points: the Patient Finder, the Flow Board, the patient bar.
 */
async function openPatientTab(pid, encounter = 0)
{
    pid = parseInt(pid, 10);
    encounter = parseInt(encounter, 10) || 0;
    let answer = await patientTabsRequest('open', {pid: pid});
    if (answer.status === 409 && answer.body.error === 'limit') {
        syncPatientTabs(answer.body);
        const closed = await choosePatientTabToClose();
        if (!closed) {
            return;
        }
        answer = await patientTabsRequest('open', {pid: pid});
    }
    if (answer.status !== 200) {
        alert(xl('Could not open the patient.'));
        return;
    }
    syncPatientTabs(answer.body);
    const patientTab = findPatientTab(answer.body.active);
    if (!patientTab) {
        return;
    }
    if (patientTab.isActive()) {
        // The same patient again (or a new tab while none was shown): load the dashboard here.
        openPatientDashboard(pid, encounter);
        return;
    }
    const isNew = chartTabsOf(patientTab.id).length === 0;
    showPatientTab(patientTab);
    if (!isNew && encounter > 0) {
        openPatientDashboard(pid, encounter);
    }
}

async function patientTabClicked(patientTab)
{
    if (patientTab.isActive()) {
        return;
    }
    const answer = await patientTabsRequest('activate', {tab: patientTab.id});
    if (answer.status !== 200) {
        syncPatientTabs(answer.body);
        return;
    }
    syncPatientTabs(answer.body);
    showPatientTab(patientTab);
}

async function closePatientTab(patientTab, evt)
{
    if (evt) {
        evt.stopPropagation();
    }
    const dirty = chartTabsOf(patientTab.id).some((tab) => tabHasUnsavedChanges(tab.window));
    if (dirty && !top.timed_out && !confirm(xl('You have unsaved changes. Do you want to proceed without saving?'))) {
        return false;
    }
    const wasActive = patientTab.isActive();
    const answer = await patientTabsRequest('close', {tab: patientTab.id});
    closeChartTabsOf(patientTab.id);
    if (wasActive) {
        app_view_model.application_data.activePatientTabId(null);
        app_view_model.application_data.patient(null);
        if (WindowTitleAddPatient) {
            top.document.title = WindowTitleBase;
        }
        navigateTab(webroot_url + '/interface/main/finder/dynamic_finder.php', 'fin', function () {
            activateTabByName('fin', true);
        });
    }
    syncPatientTabs(answer.body);
    return true;
}

// The dialog asking which patient to close, built the first time it is needed.
function patientTabLimitModal()
{
    let $modal = $('#patient-tab-limit-modal');
    if ($modal.length > 0) {
        return $modal;
    }
    $modal = $('<div class="modal fade" id="patient-tab-limit-modal" tabindex="-1" role="dialog" aria-labelledby="patient-tab-limit-title" aria-hidden="true">'
        + '<div class="modal-dialog" role="document"><div class="modal-content">'
        + '<div class="modal-header"><h5 class="modal-title" id="patient-tab-limit-title"></h5>'
        + '<button type="button" class="close" data-dismiss="modal"><span aria-hidden="true">&times;</span></button></div>'
        + '<div class="modal-body"><p class="patient-tab-limit-text"></p><div class="list-group patient-tab-limit-list"></div></div>'
        + '<div class="modal-footer"><button type="button" class="btn btn-secondary" data-dismiss="modal"></button></div>'
        + '</div></div></div>');
    $modal.find('.modal-title').text(xl('Too many patients open'));
    $modal.find('.close').attr('aria-label', xl('Cancel'));
    $modal.find('.modal-footer .btn').text(xl('Cancel'));
    $modal.appendTo('body');
    return $modal;
}

/**
 * At the most patients allowed: ask which open patient to close. Resolves true
 * once one was closed.
 */
function choosePatientTabToClose()
{
    return new Promise(function (resolve) {
        const tabs = app_view_model.application_data.patientTabs().slice()
            .sort((a, b) => a.lastUsed() - b.lastUsed());
        const $modal = patientTabLimitModal();
        const $list = $modal.find('.patient-tab-limit-list').empty();
        $modal.find('.patient-tab-limit-text').text(
            xl('The most patients you can have open at once is') + ' ' + app_view_model.application_data.patientTabsMax()
            + '. ' + xl('Choose a patient to close (least recently used first).')
        );
        let settled = false;
        for (const tab of tabs) {
            const used = tab.lastUsed() ? new Date(tab.lastUsed() * 1000).toLocaleTimeString() : '';
            const $button = $('<button type="button" class="list-group-item list-group-item-action d-flex align-items-center"></button>');
            $('<span class="patient-tab-marker mr-2"></span>').addClass(tab.markerClass).text(tab.marker).appendTo($button);
            $('<span class="flex-fill text-left"></span>').text(tab.label() + '  ' + tab.dob()).appendTo($button);
            $('<small class="text-muted ml-2"></small>').text(used).appendTo($button);
            $button.on('click', async function () {
                if (await closePatientTab(tab)) {
                    settled = true;
                    $modal.modal('hide');
                    resolve(true);
                }
            });
            $list.append($button);
        }
        $modal.one('hidden.bs.modal', function () {
            if (!settled) {
                resolve(false);
            }
        });
        $modal.modal('show');
    });
}

/**
 * Called after left_nav.setPatient(): keep the patient tabs in step when a
 * page changed the patient some other way (a set_pid link in this tab).
 */
async function followPatientChange()
{
    const answer = await patientTabsRequest('list');
    const before = activePatientTab();
    syncPatientTabs(answer.body);
    const serverActive = findPatientTab(answer.body.active);
    if (!serverActive) {
        return;
    }
    if (before === null) {
        // The first patient of this window: the chart tabs already open are theirs.
        app_view_model.application_data.activePatientTabId(serverActive.id);
        adoptOrphanChartTabs(serverActive.id);
    }
    if (serverActive.id === app_view_model.application_data.activePatientTabId()) {
        serverActive.patient = app_view_model.application_data.patient();
        return;
    }
    // The page opened a patient that already had a tab: the server switched to
    // it. This tab's dashboard now shows that patient, so it is reloaded when
    // the user returns to its own patient.
    const stale = activePatientTab();
    const shownPatient = app_view_model.application_data.patient();
    showPatientTab(serverActive);
    serverActive.patient = shownPatient;
    app_view_model.application_data.patient(shownPatient);
    if (stale) {
        stale.patient = null;
    }
}

// Restore the patient tabs after the main screen reloads; their pages are gone, so
// each one reopens its dashboard when chosen.
$(function () {
    patientTabsRequest('list').then(function (answer) {
        syncPatientTabs(answer.body);
    });
});
