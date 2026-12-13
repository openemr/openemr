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
    // A save from this patient's pages was refused while another patient was
    // shown (notePatientTabRefusal()); cleared when the user switches back.
    self.notSaved = ko.observable(false);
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
// The most patients that may be open (gbl_pt_max_open), known from the first
// paint so the patient tab row does not appear late; refreshed by each sync.
app_view_model.application_data.patientTabsMax = ko.observable(parseInt(document.currentScript?.dataset.patientTabsMax ?? '1', 10) || 1);
// The tab row shows the shown patient's chart tabs right after the patient tabs,
// then the tabs shared by all patients.
app_view_model.application_data.tabs.chartTabs = ko.pureComputed(function () {
    return app_view_model.application_data.tabs.tabsList().filter((tab) => tab.owner() !== null && !tab.parked());
});
app_view_model.application_data.tabs.sharedTabs = ko.pureComputed(function () {
    return app_view_model.application_data.tabs.tabsList().filter((tab) => tab.owner() === null);
});
// Classes for the patient bar and content area: the shown patient's colour as an edge.
app_view_model.application_data.activePatientEdgeClass = ko.pureComputed(function () {
    const tab = activePatientTab();
    return tab ? 'patient-tab-edge ' + tab.markerClass : '';
});
// The shown patient's shape, before the name in the patient bar ('' with no patient tab).
app_view_model.application_data.activePatientMarker = ko.pureComputed(function () {
    const tab = activePatientTab();
    return tab ? tab.marker : '';
});

function findPatientTab(id)
{
    return app_view_model.application_data.patientTabs().find((tab) => tab.id === id) || null;
}

function activePatientTab()
{
    return findPatientTab(app_view_model.application_data.activePatientTabId());
}

// Dialog frame name -> the patient tab of the page that opened the dialog
// (null for a page with no patient). See notePatientTabOfDialog().
const dialogPatientTabs = new Map();

/**
 * The patient tab whose chart holds this window (a tab's iframe, a frame
 * inside one, or a dialog opened from one), or null.
 * library/js/patient-tab-tagging.js asks this so each request can name its
 * patient tab.
 */
function patientTabIdForWindow(win)
{
    const tabs = app_view_model.application_data.tabs.tabsList();
    for (let w = win; w && w !== window; w = w.parent) {
        const tab = tabs.find((t) => t.window === w);
        if (tab) {
            return tab.owner();
        }
        if (w.parent === window && dialogPatientTabs.has(w.name)) {
            return dialogPatientTabs.get(w.name);
        }
        if (w === w.parent) {
            break;
        }
    }
    return null;
}

/**
 * Called by dlgopen() (library/dialog.js) as it opens a dialog. A dialog's
 * frame sits in the main window, outside every chart tab, so it is given the
 * patient tab of the page that opened it. Its saves then name that patient
 * tab, and are refused once the user has switched to another patient, the
 * same as a hidden chart tab's are.
 */
function notePatientTabOfDialog(name, opener)
{
    if (typeof name !== 'string' || name === '') {
        return;
    }
    let patientTab = null;
    try {
        patientTab = patientTabIdForWindow(opener);
    } catch (e) {
        patientTab = null;
    }
    dialogPatientTabs.set(name, patientTab);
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

// A name part folded for comparison: trimmed, lower case, accents removed.
function foldName(name)
{
    return (name || '').trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
}

// American Soundex of a folded name ('' when it has no letters a-z), so names
// that sound alike (Smith, Smyth) compare equal.
function soundex(name)
{
    const letters = name.replace(/[^a-z]/g, '');
    if (letters === '') {
        return '';
    }
    const codes = {b: 1, f: 1, p: 1, v: 1, c: 2, g: 2, j: 2, k: 2, q: 2, s: 2, x: 2, z: 2, d: 3, t: 3, l: 4, m: 5, n: 5, r: 6};
    let result = letters[0].toUpperCase();
    let last = codes[letters[0]] || 0;
    for (const letter of letters.slice(1)) {
        if (letter === 'h' || letter === 'w') {
            // Letters with the same code either side of h or w count once.
            continue;
        }
        const code = codes[letter] || 0;
        if (code !== 0 && code !== last) {
            result += code;
            if (result.length === 4) {
                break;
            }
        }
        last = code;
    }
    return result.padEnd(4, '0');
}

// A usable YYYY-MM-DD birth date, or ''.
function birthDate(dob)
{
    return /^\d{4}-\d{2}-\d{2}$/.test(dob || '') && !dob.startsWith('0000') ? dob : '';
}

/**
 * Whether two open patients could be mistaken for each other: the same or a
 * sound-alike last name, the same birth date, or the same first and last
 * initials and birth year (twins, spouses, Smith and Smyth).
 */
function patientsLookAlike(a, b)
{
    const lastA = foldName(a.lname());
    const lastB = foldName(b.lname());
    if (lastA !== '' && lastA === lastB) {
        return true;
    }
    const soundA = soundex(lastA);
    if (soundA !== '' && soundA === soundex(lastB)) {
        return true;
    }
    const dobA = birthDate(a.dob());
    const dobB = birthDate(b.dob());
    if (dobA !== '' && dobA === dobB) {
        return true;
    }
    const firstA = foldName(a.fname());
    const firstB = foldName(b.fname());
    return dobA !== '' && dobB !== '' && dobA.slice(0, 4) === dobB.slice(0, 4)
        && firstA !== '' && firstA[0] === firstB[0]
        && lastA !== '' && lastA[0] === lastB[0];
}

/**
 * Mark each open patient that could be mistaken for another open patient
 * (patientsLookAlike()). The patient tab shows a small icon; nothing pops up.
 */
function markSimilarNames()
{
    const tabs = app_view_model.application_data.patientTabs();
    for (const tab of tabs) {
        tab.similarName(tabs.some((other) => other !== tab && patientsLookAlike(tab, other)));
    }
}

function chartTabsOf(patientTabId)
{
    return app_view_model.application_data.tabs.tabsList().filter((tab) => tab.owner() === patientTabId);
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
        if (tab.owner() !== null || !isPatientChartTabName(tab.homeName)) {
            continue;
        }
        if (tab.homeName.startsWith('flb_pat_')) {
            app_view_model.application_data.tabs.tabsList.remove(tab);
        } else {
            tab.owner(patientTabId);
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
    patientTab.notSaved(false);
}

/**
 * A request from patientTabId's pages was refused because another patient was
 * shown (PatientTabGuard, X-OpenEMR-Patient-Tab-Refused). Mark that patient
 * tab "not saved" until the user switches back to it. Called by
 * library/js/patient-tab-tagging.js and the guard's "not saved" page.
 */
function notePatientTabRefusal(patientTabId)
{
    const patientTab = typeof patientTabId === 'string' ? findPatientTab(patientTabId) : null;
    if (patientTab && !patientTab.isActive()) {
        patientTab.notSaved(true);
    }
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
    holdPatientBarHeight();
    if (previous) {
        parkChartTabsOf(previous);
    } else {
        adoptOrphanChartTabs(patientTab.id);
    }
    app_view_model.application_data.activePatientTabId(patientTab.id);
    unparkChartTabsOf(patientTab);
    // Until the patient's dashboard loads, the patient bar shows what the tab knows, so
    // it never empties and the page below doesn't jump up and back down.
    app_view_model.application_data.patient(patientTab.patient || placeholderPatient(patientTab));
    app_view_model.application_data.therapy_group(null);
    attendant_type = 'patient';
    app_view_model.attendant_template_type('patient-data-template');
    if (WindowTitleAddPatient) {
        top.document.title = WindowTitleBase + ' - ' + patientTab.label();
    }

    const shown = patientTab.lastShownTabName || 'pat';
    if (chartTabsOf(patientTab.id).length === 0 || patientTab.patient === null || patientTab.patient.placeholder) {
        // Nothing of this patient's chart is open yet: open the dashboard.
        openPatientDashboard(patientTab.pid(), 0);
    } else {
        activateTabByName(shown, true);
        // Already loaded: the bar is complete once Knockout redraws it.
        releasePatientBarHeight(300);
    }
    flashPatientBar();
}

// While a switched-to patient loads, the patient bar fills in piece by piece (the line
// under the name, the encounter menu). Keep it at least as tall as it was, so the page
// below does not jump; release it once the patient's dashboard has set the bar.
let patientBarHoldTimer = null;
function holdPatientBarHeight()
{
    const bar = document.getElementById('attendantData');
    if (!bar) {
        return;
    }
    bar.style.minHeight = bar.getBoundingClientRect().height + 'px';
    clearTimeout(patientBarHoldTimer);
    // Never hold longer than this, even if no dashboard loads.
    patientBarHoldTimer = setTimeout(releasePatientBarHeight, 8000);
}

function releasePatientBarHeight(afterMs = 0)
{
    clearTimeout(patientBarHoldTimer);
    patientBarHoldTimer = setTimeout(function () {
        const bar = document.getElementById('attendantData');
        if (bar) {
            bar.style.minHeight = '';
        }
    }, afterMs);
}

/**
 * The patient bar's view model for a patient whose dashboard has not loaded
 * yet. left_nav.setPatient() replaces it once the dashboard loads.
 */
function placeholderPatient(patientTab)
{
    const patient = new patient_data_view_model(patientTab.fname() + ' ' + patientTab.lname(), patientTab.pid(), patientTab.pubpid(), '', false);
    patient.placeholder = true;
    return patient;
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
 * Open a patient in a patient tab of its own, or switch to the patient's tab
 * when already open. Every way of opening a patient comes here: the Patient
 * Finder, the Flow Board, and any page that sets RTop.location to a dashboard
 * link (frame_proxies.js). At the most patients allowed, the user is told to
 * close one first.
 */
async function openPatientTab(pid, encounter = 0)
{
    pid = parseInt(pid, 10);
    encounter = parseInt(encounter, 10) || 0;
    const answer = await patientTabsRequest('open', {pid: pid});
    if (answer.status === 409 && answer.body.error === 'limit') {
        syncPatientTabs(answer.body);
        showPatientLimit();
        return;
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

/**
 * Whether opening a patient who is not open yet would pass the max.
 */
function patientTabsFull()
{
    const data = app_view_model.application_data;
    return data.patientTabs().length >= data.patientTabsMax();
}

/**
 * The one dialog of the patient tabs: the most patients that may be open
 * already are. It lists them, each with a Close button, so the user can make
 * room; nothing is closed unless they choose it. Shown for every way of
 * opening a patient (patient_tabs.js, a page that sets the pid itself, a new
 * patient), so it is safe to call again while it is open.
 */
/**
 * For pages about to open a patient who is not open yet (New Patient): show
 * the limit dialog and return true when the max is already reached.
 */
function showPatientLimitIfFull()
{
    if (!patientTabsFull()) {
        return false;
    }
    showPatientLimit();
    return true;
}

function showPatientLimit()
{
    let modal = document.getElementById('patient-tab-limit');
    if (!modal) {
        modal = buildPatientLimitModal();
        document.body.appendChild(modal);
    }
    fillPatientLimitModal(modal);
    if (!modal.classList.contains('show')) {
        $(modal).modal('show');
    }
}

function buildPatientLimitModal()
{
    const element = (tag, className, text) => {
        const node = document.createElement(tag);
        if (className) {
            node.className = className;
        }
        if (text !== undefined) {
            node.textContent = text;
        }
        return node;
    };
    const modal = element('div', 'modal fade');
    modal.id = 'patient-tab-limit';
    modal.tabIndex = -1;
    modal.setAttribute('role', 'dialog');
    modal.setAttribute('aria-labelledby', 'patient-tab-limit-title');
    const dialog = element('div', 'modal-dialog');
    dialog.setAttribute('role', 'document');
    const content = element('div', 'modal-content');
    const header = element('div', 'modal-header');
    const title = element('h5', 'modal-title', xl('Too many patients open'));
    title.id = 'patient-tab-limit-title';
    const dismiss = element('button', 'close', '×');
    dismiss.type = 'button';
    dismiss.setAttribute('data-dismiss', 'modal');
    dismiss.setAttribute('aria-label', xl('Close'));
    header.append(title, dismiss);
    const body = element('div', 'modal-body');
    body.append(element('p', 'patient-tab-limit-message'), element('ul', 'list-group patient-tab-limit-list'));
    const footer = element('div', 'modal-footer');
    const ok = element('button', 'btn btn-primary', xl('OK'));
    ok.type = 'button';
    ok.setAttribute('data-dismiss', 'modal');
    footer.append(ok);
    content.append(header, body, footer);
    dialog.append(content);
    modal.append(dialog);
    return modal;
}

function fillPatientLimitModal(modal)
{
    const data = app_view_model.application_data;
    modal.querySelector('.patient-tab-limit-message').textContent = patientTabsFull()
        ? xl('You already have the most patients open that you can') + ' (' + data.patientTabsMax() + '). ' + xl('Close a patient to open another.')
        : xl('You can open another patient now.');
    const list = modal.querySelector('.patient-tab-limit-list');
    list.replaceChildren();
    for (const patientTab of data.patientTabs()) {
        const row = document.createElement('li');
        row.className = 'list-group-item d-flex justify-content-between align-items-center';
        const name = document.createElement('span');
        name.className = patientTab.markerClass;
        const marker = document.createElement('span');
        marker.className = 'patient-tab-marker mr-2';
        marker.setAttribute('aria-hidden', 'true');
        marker.textContent = patientTab.marker;
        name.append(marker, document.createTextNode(patientTab.label() + (patientTab.dob() ? '  ' + patientTab.dob() : '')));
        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'btn btn-sm btn-outline-secondary';
        close.textContent = xl('Close');
        close.addEventListener('click', async function () {
            close.disabled = true;
            await closePatientTab(patientTab);
            fillPatientLimitModal(modal);
        });
        row.append(name, close);
        list.append(row);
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
        // The bar's last pieces (the line under the name) arrive just after.
        releasePatientBarHeight(1500);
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
