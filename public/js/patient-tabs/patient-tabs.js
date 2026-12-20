/**
 * patient-tabs.js — several patients open at once, one shown at a time.
 *
 * Each open patient has a patient tab, drawn as a badge in the row above the
 * menu, after the home badges (Calendar, Finder, Flow Board, Recalls,
 * Messages, Tasks). A home badge shows its page with no patient: while one is
 * shown, the patient bar and the tab row are hidden, and those pages never
 * have a tab in the tab row.
 * The tabs of a patient's chart (see
 * PATIENT_CHART_TAB_NAMES) belong to the patient that was active when they
 * opened. Switching patients "parks" the old patient's chart tabs — hides them
 * and renames them so name lookups such as navigateTab('pat') only find the
 * active patient's — and unparks the new patient's. Parked tabs keep their
 * iframes, so unsaved work survives the switch.
 *
 * The server keeps the list (library/ajax/set_pt.php, mode patient_tabs) and sets the
 * session's main pid and encounter to the active patient's. Pages in a parked
 * tab name their tab on every request (request-tagging.js), and the server
 * refuses those requests, so a hidden tab can never write to the patient that
 * is shown. See docs/multi-patient-tabs.md.
 *
 * A classic script, not a module: the tabs page (tabs_template.html.twig)
 * loads it in its head, and it adds what the page's Knockout bindings use to
 * app_view_model before main.php applies them, which a module (run after the
 * page is parsed) would be too late for. Its functions are globals because
 * the bindings, other scripts of the tabs page, and pages in its frames call
 * them. The parts that need no page (look-alike.js) are modules with tests.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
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
// Multiple Patient Tabs (gbl_multi_patient_tabs, off by default). Off: one patient at a time,
// opening another replaces the one shown (the server closes it), no badge row, and the home
// views are menu items with tabs in the tab row, as before patient tabs.
app_view_model.application_data.multiplePatientTabs = ko.observable(document.currentScript?.dataset.multiplePatientTabs === '1');
// The tab row shows the shown patient's chart tabs right after the patient tabs,
// then the tabs shared by all patients.
app_view_model.application_data.tabs.chartTabs = ko.pureComputed(function () {
    return app_view_model.application_data.tabs.tabsList().filter((tab) => tab.owner() !== null && !tab.parked());
});
app_view_model.application_data.tabs.sharedTabs = ko.pureComputed(function () {
    const multiple = app_view_model.application_data.multiplePatientTabs();
    return app_view_model.application_data.tabs.tabsList().filter((tab) => tab.owner() === null && !(multiple && isHomeViewName(tab.homeName)));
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

// The home views (OpenEMR\Tabs\HomeView): the tabs of the Calendar, the Finder, the Flow
// Board, Recalls, Messages and Tasks. With Multiple Patient Tabs on, they never show in the
// tab row, as the home badges open them; while one is shown no patient is shown, and the
// patient bar and the tab row are hidden (main_frames.html.twig). Flow Board, Recalls, Messages
// and Tasks are worklists: their badges are on the row once the user adds them (the Worklists
// menu, or any other way of opening them) and until the user removes them with their x. Flow
// Board is on the row until the user first changes their worklists (HomeView::defaultWorklists()).
const HOME_VIEW_NAMES = ['cal', 'fin', 'flb', 'rcb', 'msg', 'tsk'];
const HOME_VIEW_ICONS = {cal: 'fa-calendar', fin: 'fa-search', flb: 'fa-columns', rcb: 'fa-bell', msg: 'fa-envelope', tsk: 'fa-check-square'};

function isHomeViewName(name)
{
    return HOME_VIEW_NAMES.includes(name);
}

// The home badges this user may open, in order, as the page lists them (data-home-badges on
// this script's tag, tabs_template.html.twig), each with whether it is on the row now.
function readHomeBadges(script)
{
    let list = [];
    try {
        list = JSON.parse(script?.dataset.homeBadges ?? '[]');
    } catch (e) {
        list = [];
    }
    return (Array.isArray(list) ? list : [])
        .filter((badge) => badge && isHomeViewName(badge.name) && typeof badge.url === 'string')
        .map((badge) => ({
            name: badge.name,
            url: badge.url,
            label: String(badge.label ?? badge.name),
            icon: HOME_VIEW_ICONS[badge.name],
            home: true,
            removable: badge.removable === true,
            pinned: ko.observable(badge.removable !== true || badge.pinned === true),
        }));
}

// Every home badge the user may open; homeBadges are the ones on the row.
app_view_model.application_data.availableHomeBadges = ko.observableArray(readHomeBadges(document.currentScript));
app_view_model.application_data.homeBadges = ko.pureComputed(function () {
    return app_view_model.application_data.availableHomeBadges().filter((badge) => badge.pinned());
});

function findHomeBadge(name)
{
    return app_view_model.application_data.availableHomeBadges().find((badge) => badge.name === name) || null;
}

// The home view shown (its tab name), or null when the tab shown is another (always null
// with Multiple Patient Tabs off: the home views are ordinary tabs then).
app_view_model.application_data.homeViewShown = ko.pureComputed(function () {
    if (!app_view_model.application_data.multiplePatientTabs()) {
        return null;
    }
    // A locked tab stays visible beside the one selected, so look for a home view's tab.
    const shown = app_view_model.application_data.tabs.tabsList().find((tab) => tab.visible() && isHomeViewName(tab.name()));
    return shown ? shown.name() : null;
});

// A home view shown some other way than its badge (the Worklists menu, a shortcut, a page):
// a worklist gets its badge, and no patient is shown, as its badge would have done.
app_view_model.application_data.homeViewShown.subscribe(function (name) {
    if (name === null) {
        return;
    }
    const badge = findHomeBadge(name);
    if (badge && !badge.pinned()) {
        badge.pinned(true);
        saveWorklists();
    }
    if (activePatientTab() !== null) {
        oneAtATime(async function () {
            // Work queued before this may have changed what is shown: clear the patient only
            // while this home view is still the one shown.
            if (app_view_model.application_data.homeViewShown() !== name || activePatientTab() === null) {
                return;
            }
            if (!(await showNoPatientNow())) {
                // The server kept the patient: show their chart again rather than leaving the
                // home view over a patient who is still the active one.
                showChartOf(activePatientTab());
            }
        });
    }
});

// Show the chart of patientTab, the active patient, in place of a home view.
function showChartOf(patientTab)
{
    if (patientTab === null) {
        return;
    }
    const chart = chartTabsOf(patientTab.id);
    const name = chart.some((tab) => tab.homeName === patientTab.lastShownTabName) ? patientTab.lastShownTabName : chart[0]?.homeName;
    if (name) {
        activateTabByName(name, true);
    } else {
        openPatientDashboard(patientTab.pid(), 0);
    }
}

// Remember the worklists on this user's row, for the next login (HomeView::PINNED_SETTING).
// The saves go one after another, each with the row as it is when it is sent, so the last
// change is the one stored; a failed save doesn't stop the next.
let worklistSaves = Promise.resolve();
function saveWorklists()
{
    const send = () => new Promise(function (resolve) {
        const names = app_view_model.application_data.availableHomeBadges()
            .filter((badge) => badge.removable && badge.pinned())
            .map((badge) => badge.name);
        $.ajax({
            type: 'POST',
            url: webroot_url + '/library/ajax/user_settings.php',
            data: {csrf_token_form: csrf_token_js, lab: 'patient_tabs_worklists', val: names.join(',')},
        }).always(() => resolve());
    });
    worklistSaves = worklistSaves.then(send, send);
    return worklistSaves;
}

/**
 * A worklist badge's x: take it off the row and close its page. Unsaved changes there are
 * asked about first. When its page was shown, the first badge's page (Calendar) is shown.
 */
function removeHomeBadge(badge)
{
    const tab = app_view_model.application_data.tabs.tabsList().find((t) => t.name() === badge.name);
    if (tab && tabHasUnsavedChanges(tab.window) && !confirm(xl('You have unsaved changes. Do you want to proceed without saving?'))) {
        return false;
    }
    const wasShown = app_view_model.application_data.homeViewShown() === badge.name;
    badge.pinned(false);
    saveWorklists();
    if (tab) {
        app_view_model.application_data.tabs.tabsList.remove(tab);
    }
    const first = app_view_model.application_data.homeBadges()[0];
    if (wasShown && first) {
        openHomeView(first);
    }
    return true;
}

// The badge row in keyboard order: the home badges, then the open patients.
function patientBadges()
{
    return [...app_view_model.application_data.homeBadges(), ...app_view_model.application_data.patientTabs()];
}

/**
 * The badge the keyboard reaches with Tab: the shown patient's, else the home view's
 * shown, else the first. The others are reached with the arrow keys.
 */
function patientTabFocusable(badge)
{
    const shown = activePatientTab();
    if (shown) {
        return shown === badge;
    }
    const home = app_view_model.application_data.homeViewShown();
    if (home !== null && app_view_model.application_data.homeBadges().some((b) => b.name === home)) {
        return badge.home === true && badge.name === home;
    }
    return patientBadges()[0] === badge;
}

/**
 * Keys on a badge: Enter or Space opens it; the arrow keys, Home and End move
 * between badges. Other keys do what they normally do.
 */
function patientTabKeydown(badge, event)
{
    const tabs = patientBadges();
    const index = tabs.indexOf(badge);
    let next = null;
    switch (event.key) {
        case 'Enter':
        case ' ':
            if (badge.home === true) {
                homeBadgeClicked(badge);
            } else {
                patientTabClicked(badge);
            }
            return false;
        case 'ArrowRight':
            next = tabs[(index + 1) % tabs.length];
            break;
        case 'ArrowLeft':
            next = tabs[(index - 1 + tabs.length) % tabs.length];
            break;
        case 'Home':
            next = tabs[0];
            break;
        case 'End':
            next = tabs[tabs.length - 1];
            break;
        default:
            return true;
    }
    const elements = document.querySelectorAll('.patient-badges .patient-badge');
    const element = elements[tabs.indexOf(next)];
    if (element) {
        element.focus();
    }
    return false;
}

/**
 * The tab of an open patient who is not the one shown, or null. A page of a
 * hidden patient that finished loading after the user switched away reports
 * its patient to the patient bar (left_nav.setPatient() in frame_proxies.js);
 * that must go to its own tab, not to the bar of the patient shown.
 */
function hiddenPatientTabOf(pid)
{
    const shown = activePatientTab();
    const wanted = parseInt(pid, 10);
    // With no patient shown (a home view), every open patient is hidden.
    if (shown !== null && shown.pid() === wanted) {
        return null;
    }
    return app_view_model.application_data.patientTabs().find((tab) => tab.pid() === wanted) || null;
}

// Dialog frame name -> the patient tab of the page that opened the dialog
// (null for a page with no patient). See notePatientTabOfDialog().
const dialogPatientTabs = new Map();

/**
 * The patient tab whose chart holds this window (a tab's iframe, a frame
 * inside one, or a dialog opened from one), or null.
 * request-tagging.js asks this so each request can name its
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
        // A dialog opened from the main window (a Popups menu item) is about the patient
        // shown, if any: it belongs to that patient's tab.
        patientTab = opener === window ? (activePatientTab()?.id ?? null) : patientTabIdForWindow(opener);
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
            url: webroot_url + '/library/ajax/set_pt.php?csrf_token_form=' + encodeURIComponent(csrf_token_js),
            data: Object.assign({mode: 'patient_tabs', action: action}, fields),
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

// look-alike.js, from beside this script and with its cache-busting version,
// loaded when first needed.
const PATIENT_TABS_SCRIPT_URL = document.currentScript ? document.currentScript.src : '';
let lookAlikeModule = null;

function loadLookAlike()
{
    if (lookAlikeModule === null) {
        if (PATIENT_TABS_SCRIPT_URL === '') {
            // Not loaded from a file (a test): no look-alike marks.
            lookAlikeModule = Promise.resolve({markLookAlikes: (patients) => patients.map(() => false)});
        } else {
            const url = new URL('look-alike.js', PATIENT_TABS_SCRIPT_URL);
            url.search = new URL(PATIENT_TABS_SCRIPT_URL).search;
            lookAlikeModule = import(url.href);
        }
    }
    return lookAlikeModule;
}

/**
 * Mark each open patient that could be mistaken for another open patient
 * (look-alike.js). The patient tab shows a small icon; nothing pops up.
 */
function markSimilarNames()
{
    loadLookAlike().then(function ({markLookAlikes}) {
        const tabs = app_view_model.application_data.patientTabs();
        const marks = markLookAlikes(tabs.map((tab) => ({fname: tab.fname(), lname: tab.lname(), dob: tab.dob()})));
        tabs.forEach((tab, index) => tab.similarName(marks[index]));
    });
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
    replayHeldNavigations(patientTab);
}

/**
 * A request from patientTabId's pages was refused because another patient was
 * shown (PatientTabGuard, X-OpenEMR-Patient-Tab-Refused). Mark that patient
 * tab "not saved" until the user switches back to it. Called by
 * request-tagging.js and the guard's "not saved" page.
 */
function notePatientTabRefusal(patientTabId)
{
    const patientTab = typeof patientTabId === 'string' ? findPatientTab(patientTabId) : null;
    if (patientTab && !patientTab.isActive()) {
        patientTab.notSaved(true);
    }
}

// Frame window -> the navigation it asked for while its patient tab was hidden:
// {doc, url, type}, the latest one only. See holdPatientTabNavigation().
const heldNavigations = new Map();

/**
 * Called by request-tagging.js when a page in this window's frames starts to go to another
 * page (the Navigation API's navigate event). A page in a hidden patient's tab does not
 * change pages: the server shows another patient now, so the new page would be built (and
 * a link that changes data would act) for that patient. The navigation is held instead,
 * and made when the user switches back to the patient (replayHeldNavigations()). A page
 * that refreshes itself, or moves on after a save that finished after the switch, then
 * does so for its own patient.
 *
 * Returns true when the navigation is held, so the page cancels it.
 */
function holdPatientTabNavigation(win, url, type)
{
    const patientTabId = patientTabIdForWindow(win);
    const patientTab = patientTabId === null ? null : findPatientTab(patientTabId);
    if (patientTab === null || patientTab.isActive()) {
        return false;
    }
    heldNavigations.set(win, {doc: win.document, url: url, type: type});
    return true;
}

// Make the navigations patientTab's pages asked for while it was hidden. The server has
// already made it the active patient.
function replayHeldNavigations(patientTab)
{
    for (const [win, held] of heldNavigations) {
        try {
            if (win.closed || win.document !== held.doc) {
                // The frame closed, or went to another page since.
                heldNavigations.delete(win);
                continue;
            }
            if (patientTabIdForWindow(win) !== patientTab.id) {
                continue;
            }
            heldNavigations.delete(win);
            if (held.type === 'reload') {
                win.location.reload();
            } else if (held.type === 'replace') {
                win.location.replace(held.url);
            } else {
                win.location.assign(held.url);
            }
        } catch (e) {
            // The frame went to another site since, so its page can't be read: the held
            // navigation is stale. The switch goes on with the other frames.
            heldNavigations.delete(win);
        }
    }
}

/**
 * Called by request-tagging.js as each page in this window's frames loads, with the patient
 * tab its stamp names (PatientPageStamp): the tab that was shown when the server built it.
 * A page in a patient tab's frame that was built for another tab (it loaded while that other
 * patient was shown) shows and would save the other patient's data, so it is covered until
 * the user reloads it. The server refuses its requests too (PatientTabGuard).
 *
 * The check waits for the page's other load handlers and then for the patient changes they
 * asked for: a link to another patient builds that patient's page in this frame, and the
 * page's own load handler (left_nav.setPatient()) switches to that patient's tab and parks
 * this one. The returned promise is for tests.
 */
function checkPatientPage(win, stampTabId)
{
    const doc = win.document;
    return new Promise((resolve) => setTimeout(resolve, 0)).then(() => oneAtATime(() => {
        if (win.closed || win.document !== doc) {
            return;
        }
        const patientTab = patientTabIdForWindow(win);
        if (patientTab === null || patientTab === stampTabId) {
            return;
        }
        // The pages that say a request was refused belong to no patient.
        if (doc.body && doc.body.dataset.patientTabRefusal) {
            return;
        }
        coverPatientPage(win);
        if (inView(win, patientTab)) {
            focusPatientPageCover(win);
        }
    }));
}

// Whether win (a chart tab's page, a frame in one, or a dialog) is in view: its patient tab
// is shown, and so is its chart tab.
function inView(win, patientTabId)
{
    const patientTab = findPatientTab(patientTabId);
    if (patientTab === null || !patientTab.isActive()) {
        return false;
    }
    let w = win;
    while (w.parent !== window && w.parent !== w) {
        w = w.parent;
    }
    const tab = app_view_model.application_data.tabs.tabsList().find((t) => t.window === w);
    // Not in a chart tab: a dialog, shown over everything.
    return tab === undefined || tab.visible();
}

/**
 * Give the cover's Reload button the focus, if win or a frame in it is covered. Called as a
 * page in view is covered, and as a frame comes into view (showPatientTab(), and
 * activateTab() in tabs_view_model.js), but never for a frame out of view: that would take
 * the focus from what the user is doing.
 */
function focusPatientPageCover(win)
{
    try {
        const cover = win.document.getElementById(PATIENT_PAGE_COVER_ID);
        if (cover) {
            cover.querySelector('button').focus();
            return true;
        }
        for (let i = 0; i < win.frames.length; i++) {
            if (focusPatientPageCover(win.frames[i])) {
                return true;
            }
        }
    } catch (e) {
        // A frame from another site: not ours to cover.
    }
    return false;
}

const PATIENT_PAGE_COVER_ID = 'oe-patient-page-cover';

function coverPatientPage(win)
{
    const doc = win.document;
    if (!doc.body || doc.getElementById(PATIENT_PAGE_COVER_ID)) {
        return;
    }
    // Nothing under the cover can be reached, by mouse or by keyboard.
    for (const child of doc.body.children) {
        child.setAttribute('inert', '');
    }
    const cover = doc.createElement('div');
    cover.id = PATIENT_PAGE_COVER_ID;
    cover.setAttribute('role', 'alertdialog');
    cover.setAttribute('aria-modal', 'true');
    Object.assign(cover.style, {
        position: 'fixed',
        inset: '0',
        zIndex: '2147483647',
        display: 'flex',
        alignItems: 'center',
        justifyContent: 'center',
        background: 'rgba(0, 0, 0, 0.5)',
    });
    const box = doc.createElement('div');
    box.className = 'alert alert-warning m-3';
    const message = doc.createElement('p');
    message.textContent = xl('This page was opened for another patient, so it cannot be used here. Reload it to see this patient.');
    const reload = doc.createElement('button');
    reload.type = 'button';
    reload.className = 'btn btn-primary';
    reload.textContent = xl('Reload');
    reload.addEventListener('click', () => win.location.reload());
    box.append(message, reload);
    cover.append(box);
    cover.setAttribute('aria-label', message.textContent);
    doc.body.append(cover);
}

/**
 * Show patientTab's chart in place of the one shown now. The server has
 * already made it the active patient.
 */
function showPatientTab(patientTab, encounter = 0)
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

    // The chart tab shown when the patient was left, or another of theirs if that one was closed.
    const chart = chartTabsOf(patientTab.id);
    const shown = chart.some((tab) => tab.homeName === patientTab.lastShownTabName) ? patientTab.lastShownTabName : (chart[0]?.homeName ?? 'pat');
    if (chart.length === 0 || patientTab.patient === null || patientTab.patient.placeholder) {
        // Nothing of this patient's chart is open yet: open the dashboard (on the
        // encounter asked for, as from the Flow Board).
        openPatientDashboard(patientTab.pid(), encounter);
    } else {
        activateTabByName(shown, true);
        const shownTab = app_view_model.application_data.tabs.tabsList().find((t) => t.name() === shown);
        if (shownTab && shownTab.window) {
            focusPatientPageCover(shownTab.window);
        }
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
    // A dashboard that loads after the user moved to another patient must not change their view.
    const owner = app_view_model.application_data.activePatientTabId();
    navigateTab(webroot_url + '/interface/patient_file/summary/demographics.php?' + params, 'pat', function () {
        if (app_view_model.application_data.activePatientTabId() === owner) {
            activateTabByName('pat', true);
        }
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
// Opening, switching to and closing patients run one at a time, each through
// its own update of the tab row, so two quick clicks can't leave the patient
// shown different from the session's.
let patientTabsQueue = Promise.resolve();

function oneAtATime(work)
{
    // Nothing changes the patient until this window is the one in use
    // (window-lock.js): until then requests name no window.
    const claimed = () => window.oeWindowClaimed || undefined;
    const run = patientTabsQueue.then(claimed, claimed).then(work, work);
    patientTabsQueue = run.catch(() => undefined);
    return run;
}

/**
 * Close patientTab on the server, in turn with the other patient changes, so a
 * late answer can't undo a patient opened after it. For clearPatient()
 * (tabs_view_model.js), which has already cleared the screen.
 */
function closePatientTabOnServer(patientTab)
{
    return oneAtATime(() => patientTabsRequest('close', {tab: patientTab.id}).then((answer) => syncPatientTabs(answer.body)));
}

function openPatientTab(pid, encounter = 0)
{
    return oneAtATime(() => openPatientTabNow(pid, encounter));
}

async function openPatientTabNow(pid, encounter)
{
    pid = parseInt(pid, 10);
    encounter = parseInt(encounter, 10) || 0;
    // One patient at a time: the patient open now is closed by this, so their unsaved
    // work is asked about first, as closing them would.
    const replaced = app_view_model.application_data.multiplePatientTabs() ? [] : app_view_model.application_data.patientTabs().filter((tab) => tab.pid() !== pid);
    const dirty = replaced.some((tab) => chartTabsOf(tab.id).some((chartTab) => tabHasUnsavedChanges(chartTab.window)));
    if (dirty && !top.timed_out && !confirm(xl('You have unsaved changes. Do you want to proceed without saving?'))) {
        return;
    }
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
    showPatientTab(patientTab, encounter);
    if (!isNew && encounter > 0) {
        openPatientDashboard(pid, encounter);
    }
}

/**
 * Called by navigateTab() before it loads a page: the New Patient form
 * (New/Search) opens in the shown patient's chart tab, and closing that patient
 * to make room would close the form and what was typed in it. So at the max the
 * limit dialog shows first and the form doesn't open. Returns whether it stopped.
 */
function patientTabsStopNewPatientForm(url)
{
    let path;
    try {
        path = new URL(url, window.location.href).pathname;
    } catch (e) {
        return false;
    }
    return /\/interface\/new\/new(_comprehensive)?\.php$/.test(path) && showPatientLimitIfFull();
}

/**
 * Whether opening a patient who is not open yet would pass the max.
 */
function patientTabsFull()
{
    const data = app_view_model.application_data;
    // One patient at a time: a new patient replaces the one open, so it is never full.
    return data.multiplePatientTabs() && data.patientTabs().length >= data.patientTabsMax();
}

/**
 * The one dialog of the patient tabs: the most patients that may be open
 * already are. It lists them, each with a Close button, so the user can make
 * room; nothing is closed unless they choose it. Shown for every way of
 * opening a patient (patient-tabs.js, a page that sets the pid itself, a new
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
        // The dialog's markup and text: tabs_template.html.twig.
        modal = document.getElementById('patient-tab-limit-template').content.firstElementChild.cloneNode(true);
        document.body.appendChild(modal);
    }
    fillPatientLimitModal(modal);
    if (!modal.classList.contains('show')) {
        $(modal).modal('show');
    }
}

function fillPatientLimitModal(modal)
{
    const data = app_view_model.application_data;
    const message = modal.querySelector('.patient-tab-limit-message');
    message.textContent = patientTabsFull()
        ? message.dataset.full + ' (' + data.patientTabsMax() + '). ' + message.dataset.fullAfter
        : message.dataset.room;
    const list = modal.querySelector('.patient-tab-limit-list');
    const rowTemplate = document.getElementById('patient-tab-limit-row-template').content.firstElementChild;
    list.replaceChildren();
    for (const patientTab of data.patientTabs()) {
        const row = rowTemplate.cloneNode(true);
        row.querySelector('.patient-tab-limit-patient').classList.add(patientTab.markerClass);
        row.querySelector('.patient-tab-marker').textContent = patientTab.marker;
        row.querySelector('.patient-tab-limit-name').textContent = patientTab.label() + (patientTab.dob() ? '  ' + patientTab.dob() : '');
        const close = row.querySelector('button');
        close.addEventListener('click', async function () {
            close.disabled = true;
            await closePatientTab(patientTab);
            fillPatientLimitModal(modal);
        });
        list.append(row);
    }
}

function patientTabClicked(patientTab)
{
    return oneAtATime(() => patientTabClickedNow(patientTab));
}

async function patientTabClickedNow(patientTab)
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

function closePatientTab(patientTab, evt)
{
    if (evt) {
        evt.stopPropagation();
    }
    return oneAtATime(() => closePatientTabNow(patientTab));
}

async function closePatientTabNow(patientTab)
{
    const dirty = chartTabsOf(patientTab.id).some((tab) => tabHasUnsavedChanges(tab.window));
    if (dirty && !top.timed_out && !confirm(xl('You have unsaved changes. Do you want to proceed without saving?'))) {
        return false;
    }
    const wasActive = patientTab.isActive();
    const answer = await patientTabsRequest('close', {tab: patientTab.id});
    // Not closed on the server (a 404 means it was already closed there): keep the
    // patient's pages so the user can try again.
    if (answer.status !== 200 && answer.status !== 404) {
        syncPatientTabs(answer.body);
        return false;
    }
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
 * A home badge (Calendar, Finder, Flow Board, Recalls, Messages, Tasks): show no patient, then its page. The shown
 * patient stays open, with their chart tabs parked as on a switch, so unsaved work is
 * kept; the server clears the session's patient, so their pages' requests are refused
 * until the user picks them again.
 */
function homeBadgeClicked(badge)
{
    return oneAtATime(async function () {
        if (!(await showNoPatientNow())) {
            return false;
        }
        openHomeView(badge);
        return true;
    });
}

// Show no patient. Resolves false when the server kept the patient shown.
async function showNoPatientNow()
{
    const shown = activePatientTab();
    if (shown === null) {
        return true;
    }
    const answer = await patientTabsRequest('show_none');
    if (answer.status !== 200) {
        syncPatientTabs(answer.body);
        return false;
    }
    parkChartTabsOf(shown);
    app_view_model.application_data.activePatientTabId(null);
    app_view_model.application_data.patient(null);
    if (WindowTitleAddPatient) {
        top.document.title = WindowTitleBase;
    }
    syncPatientTabs(answer.body);
    return true;
}

// Show a home view's tab, opening it if it isn't open. An open one keeps its page.
function openHomeView(badge)
{
    if (app_view_model.application_data.tabs.tabsList().some((tab) => tab.name() === badge.name)) {
        activateTabByName(badge.name, true);
        return;
    }
    navigateTab(badge.url, badge.name, function () {
        activateTabByName(badge.name, true);
    });
}

/**
 * Called after left_nav.setPatient(): keep the patient tabs in step when a
 * page changed the patient some other way (a set_pid link in this tab).
 * $reportedTab is the open patient whose report left_nav.setPatient() put on
 * its tab, when that patient wasn't the one shown. Resolves whether the shown
 * patient changed. Runs in turn with opening, switching and closing.
 */
function followPatientChange(reportedTab = null)
{
    return oneAtATime(() => followPatientChangeNow(reportedTab));
}

async function followPatientChangeNow(reportedTab)
{
    const answer = await patientTabsRequest('list');
    const before = activePatientTab();
    syncPatientTabs(answer.body);
    const serverActive = findPatientTab(answer.body.active);
    if (!serverActive) {
        return false;
    }
    if (before === null && reportedTab === null) {
        // The first patient of this window: the chart tabs already open are theirs.
        // (An open patient's page that reported while none was shown is a switch to
        // that patient, made below, which also brings back their parked chart tabs.)
        app_view_model.application_data.activePatientTabId(serverActive.id);
        adoptOrphanChartTabs(serverActive.id);
    }
    if (serverActive.id === app_view_model.application_data.activePatientTabId()) {
        if (reportedTab === null) {
            serverActive.patient = app_view_model.application_data.patient();
            // The bar's last pieces (the line under the name) arrive just after.
            releasePatientBarHeight(1500);
        }
        // Otherwise a hidden patient's page reported late: it stays on that patient's tab.
        return false;
    }
    // The page opened a patient that already had a tab: the server switched to
    // it. This tab's dashboard now shows that patient, so it is reloaded when
    // the user returns to its own patient.
    const stale = activePatientTab();
    if (reportedTab !== null && reportedTab !== serverActive) {
        // A hidden patient's page reported while something else switched the server to a
        // third patient: show that patient as their tab knows them. The report stays on its
        // own tab, and the pages it asked to open don't open in the third patient's chart.
        showPatientTab(serverActive);
        if (stale) {
            stale.patient = null;
        }
        return false;
    }
    // The patient as the page reported it: on its tab when it wasn't the one shown
    // (left_nav.setPatient()), else in the bar.
    const reportedPatient = reportedTab === serverActive && serverActive.patient ? serverActive.patient : app_view_model.application_data.patient();
    showPatientTab(serverActive);
    serverActive.patient = reportedPatient;
    app_view_model.application_data.patient(reportedPatient);
    if (stale) {
        stale.patient = null;
    }
    return true;
}

// Restore the patient tabs after the main screen reloads; their pages are gone, so
// each one reopens its dashboard when chosen. In turn with the other changes, so a
// late answer can't undo a patient opened meanwhile.
$(function () {
    oneAtATime(() => patientTabsRequest('list').then(function (answer) {
        syncPatientTabs(answer.body);
    }));
});
