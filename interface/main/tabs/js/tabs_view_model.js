/**
 * tabs_view_model.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2016 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2016 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

function tabStatus(title,url,name,loading_label,closable,visible,locked)
{
    var self=this;
    self.visible=ko.observable(visible);
    self.locked=ko.observable(locked);
    self.closable=ko.observable(closable);
    self.title=ko.observable(title);
    //Start Spinning motor
    self.spinner=ko.observable("fa-spin");
    self.url=ko.observable(url);
    self.name=ko.observable(name);
    self.loading_text=ko.observable(loading_label + "...");
    self.loading_text_status = ko.observable(true);
    self.title.subscribe(function() {
        self.loading_text_status(false);
        //Stop Spinning motor
        self.spinner("");
    });
    self.window=null;
    // The name the tab opened with; a parked tab's name() differs (see patient-tabs.js).
    self.homeName=name;
    // The patient tab whose chart this tab is part of, or null for a tab shared by all patients.
    self.owner=ko.observable(null);
    // Hidden because its patient is not the one shown.
    self.parked=ko.observable(false);
    return this;
}

/**
 *
 * @returns {tabs_view_model}
 *
 * Initial setup of the tabs view model to be an observable array
 */
function tabs_view_model()
{
    this.tabsList=ko.observableArray();
    return this;
}

function activateTab(data)
{
    for(var tabIdx=0;tabIdx<app_view_model.application_data.tabs.tabsList().length;tabIdx++)
    {
        var curTab=app_view_model.application_data.tabs.tabsList()[tabIdx];
        if(data!==curTab)
        {
            if(!curTab.locked())
            {
                curTab.visible(false);
            }
        }
        else
        {
            curTab.visible(true);
        }
    }
    // A page covered because it was built for another patient (patient-tabs.js) takes the
    // focus to its Reload button as it comes into view.
    if (typeof focusPatientPageCover === 'function' && data.window) {
        focusPatientPageCover(data.window);
    }
}

function activateTabByName(name,hideOthers)
{

    for(var tabIdx=0;tabIdx<app_view_model.application_data.tabs.tabsList().length;tabIdx++)
    {
        var curTab=app_view_model.application_data.tabs.tabsList()[tabIdx];
        if(curTab.name()===name)
        {
            curTab.visible(true);
        }
        else if(hideOthers)
        {
            if(!curTab.locked())
            {
                curTab.visible(false);
            }
        }
    }
}

function tabClicked(data,evt)
{
    activateTab(data);
}

function tabRefresh(data,evt)
{
    top.restoreSession();
    // To do: Consider modification if part of frame.
    try {
        /* eslint-disable-next-line no-self-assign */
        data.window.location = data.window.location;
        activateTab(data);
    } catch(e) {
        // Do nothing, but avoid exceptions caused by iFrames from different domain (ie Ensora)
    }
}

/**
 *  Given a name, refresh that tab. This code is used to support custom code where it is required
 *  to programmatically refresh a tab via javascript. This func may not be used by core code, please do not remove.
 *
 * @param name
 */
function tabRefreshByName(name) {
    for (var tabIdx = 0; tabIdx < app_view_model.application_data.tabs.tabsList().length; tabIdx++) {
        var curTab = app_view_model.application_data.tabs.tabsList()[tabIdx];
        if (curTab.name() === name) {
            tabRefresh(curTab);
        }
    }
}

/**
 * Whether the page in a tab, or any frame inside it, has edits that are not saved.
 *
 * Pages opt in with a global `somethingChanged` flag, the same one their
 * beforeunload prompts read. Removing a tab's iframe fires no beforeunload
 * prompt, so closing a tab has to check the flag itself.
 */
function tabHasUnsavedChanges(win)
{
    if (!win) {
        return false;
    }
    try {
        if (win.somethingChanged === true) {
            return true;
        }
        for (let i = 0; i < win.frames.length; i++) {
            if (tabHasUnsavedChanges(win.frames[i])) {
                return true;
            }
        }
    } catch {
        // A cross-origin frame can't be read, so there is nothing to check.
    }
    return false;
}

function tabClose(data,evt)
{
    // Ask only when the user closes the tab (evt is set). Pages close their own
    // tab through tabCloseByName after saving, which must not prompt.
    if (evt && !top.timed_out && tabHasUnsavedChanges(data.window)
        && !confirm(xl('You have unsaved changes. Do you want to proceed without saving?'))) {
        return;
    }
    //remove the tab
    app_view_model.application_data.tabs.tabsList.remove(data);
    //activate the next tab, never one parked with another patient's chart
    if(data.visible()) {
        const shown = app_view_model.application_data.tabs.tabsList().filter((tab) => !tab.parked());
        if (shown.length > 0) {
            activateTab(shown[shown.length-1]);
        }
    }
}

function tabCloseByName(name)
{
    for(var tabIdx=0;tabIdx<app_view_model.application_data.tabs.tabsList().length;tabIdx++)
    {
        var curTab=app_view_model.application_data.tabs.tabsList()[tabIdx];
        if(curTab.name()===name)
        {
            tabClose(curTab);
        }
    }
}

function navigateTab(url,name,afterLoadFunction,loading_label='')
{
    // The New Patient form at the most patients that may be open (patient-tabs.js).
    if (typeof patientTabsStopNewPatientForm === 'function' && patientTabsStopNewPatientForm(url)) {
        return;
    }
    top.restoreSession();
    if($("iframe[name='"+name+"']").length>0)
    {
        if(typeof afterLoadFunction !== 'function'){
            $( "body" ).off( "load", "iframe[name='"+name+"']");
        } else {
            $("iframe[name='"+name+"']").one('load', function () {
                afterLoadFunction();
            });
        }
        openExistingTab(url,name);
        $("iframe[name='"+name+"']").get(0).contentWindow.location=url;
    }
    else
    {
        let curTab=new tabStatus(xl("Loading") + "...",url,name,loading_label,true,false,false);
        if (isPatientChartTabName(name)) {
            curTab.owner(app_view_model.application_data.activePatientTabId());
        }
        app_view_model.application_data.tabs.tabsList.push(curTab);
        if(typeof afterLoadFunction === 'function'){
            afterLoadFunction();
        }
    }
}

function tabLockToggle(data,evt)
{
    data.locked(!data.locked());
    if(data.locked())
    {
        activateTab(data);
    }
    else
    {
        data.visible(false);
    }
}

function refreshPatient(data,evt)
{
    loadCurrentPatient();
}

function refreshGroup(data,evt)
{
    loadCurrentTherapyGroup();
}

function refreshEncounter(data,evt)
{
    loadCurrentEncounter();
}

function setEncounter(id)
{
    app_view_model.application_data[attendant_type]().selectedEncounterID(id);
}

function chooseEncounterEvent(data,evt)
{
    top.restoreSession();
    setEncounter(data.id());
    goToEncounter(data.id());
}

function goToEncounter(encId)
{
    const params = new URLSearchParams({set_encounter: encId, csrf_token_form: csrf_token_js});
    var url=webroot_url+'/interface/patient_file/encounter/encounter_top.php?' + params;

    navigateTab(url,"enc", function () {
        activateTabByName("enc",true);
    });

}

function reviewEncounter(encId)
{
    top.restoreSession();
    var url=webroot_url+'/interface/patient_file/encounter/forms.php?review_id=' + encId;
    navigateTab(url,"rev",function () {
        activateTabByName("rev",true);
    });

}

function reviewEncounterEvent(data,evt)
{
    reviewEncounter(data.id());
}
function clickNewEncounter(data,evt)
{
    newEncounter(data,evt);
}

function clickEncounterList(data,evt)
{
    encounterList();
}

function clickNewGroupEncounter(data,evt)
{
    newTherapyGroupEncounter();
}

// AI-generated code start (GitHub Copilot) - Refactored to use URLSearchParams
function newEncounter(data, evt) {
    const params = new URLSearchParams({
        autoloaded: '1',
        calenc: ''
    });
    if (typeof(data) === "object" && data.mode === "follow_up_encounter") {
        params.append('mode', 'followup');
        params.append('enc', data.encounterId);
    }
    const url = webroot_url + '/interface/forms/newpatient/new.php?' + params.toString();
    navigateTab(url, "enc", function () {
        activateTabByName("enc", true);
    });
}
// AI-generated code end

function newTherapyGroupEncounter()
{
    // AI-generated code (GitHub Copilot) - Refactored to use URLSearchParams
    const params = new URLSearchParams({
        autoloaded: '1',
        calenc: ''
    });
    const url = webroot_url + '/interface/forms/newGroupEncounter/new.php?' + params.toString();
    navigateTab(url, "enc", function () {
        activateTabByName("enc",true);
    });
}

/** The tab the visit history list gets while the encounter tab shows something else. */
const visitHistoryTab = 'ens';

const visitHistoryPath = '/interface/patient_file/history/encounters.php';

/** Whether a URL, absolute or relative to interface/ as loadFrame() takes it, is the list's. */
function isVisitHistoryPath(path)
{
    return typeof path === 'string' && /(^|\/)patient_file\/history\/encounters\.php$/.test(path.split(/[?#]/)[0]);
}

/**
 * The tab the visit history list opens in. The list used to take the encounter
 * tab whatever that held, so asking for it threw away an open encounter's view.
 * It still goes there when no encounter tab is open or it shows the list
 * already; while it shows anything else, the list gets a tab of its own.
 */
function visitHistoryTabName()
{
    const encounterTab = app_view_model.application_data.tabs.tabsList().find((tab) => tab.name() === 'enc');
    return !encounterTab || showsVisitHistory(encounterTab.window) ? 'enc' : visitHistoryTab;
}

/**
 * Whether a frame shows the visit history list now. Its live location is read:
 * pages navigate inside a tab without the tab's recorded URL changing. A frame
 * that can't be read, or isn't there yet, does not show it.
 */
function showsVisitHistory(win)
{
    try {
        return isVisitHistoryPath(win.location.pathname);
    } catch {
        return false;
    }
}

/**
 * The tab a row of the visit history list opens its encounter in: the encounter
 * tab when the list has a tab of its own, else the tab the list is in, which
 * gives way to the encounter.
 */
function encounterTabFromList(listTab)
{
    return listTab === visitHistoryTab ? 'enc' : listTab;
}

/**
 * A page that puts the visit history list in the encounter tab (a new visit
 * canceled, an encounter deleted, a billing screen's link) leaves one list:
 * the list's own tab is closed. Called once the tab has loaded, and it goes
 * by what the two tabs show then: nothing is closed when the encounter tab's
 * navigation was canceled (the encounter there has unsaved changes), or when
 * the list's own tab has moved on to another page, a document for one.
 */
function closeVisitHistoryTabFor(name)
{
    const tabs = app_view_model.application_data.tabs.tabsList();
    if (name !== 'enc' || !tabs.some((tab) => tab.name() === 'enc' && showsVisitHistory(tab.window))) {
        return;
    }
    tabs.filter((tab) => tab.name() === visitHistoryTab && showsVisitHistory(tab.window))
        .forEach((tab) => tabClose(tab));
}

/**
 * Shows the list in the encounter tab, in place of an encounter that is gone
 * (deleted), instead of beside it.
 */
function encounterListInEncounterTab()
{
    left_nav.loadFrame('ens1', 'enc', visitHistoryPath.replace('/interface/', ''));
}

function encounterList()
{
    const url = webroot_url + visitHistoryPath;
    const name = visitHistoryTabName();
    navigateTab(url, name, function () {
        activateTabByName(name, true);
    });
}

function loadCurrentPatient()
{
    var url=webroot_url+'/interface/patient_file/summary/demographics.php';
    navigateTab(url, "pat", function () {
        activateTabByName("pat",true);
    });
}

/**
 * Open the active therapy group's details in the group tab. The link sends
 * the CSRF token because opening the group closes any open patient.
 */
function loadCurrentTherapyGroup() {

    var params = new URLSearchParams({method: 'groupDetails', group_id: 'from_session', csrf_token_form: csrf_token_js});
    var url=webroot_url+'/interface/therapy_groups/index.php?' + params;
    navigateTab(url,"gdg", function () {
        activateTabByName("gdg",true);
    });
}

function loadCurrentEncounter()
{
    var url=webroot_url+'/interface/patient_file/encounter/encounter_top.php';
    navigateTab(url, "enc", function () {
        activateTabByName("enc",true);
    });
}

function popMenuDialog(url, title) {
    let notlike = title.toLowerCase();
    dlgopen(url, 'menupopup', 'modal-mlg', 500, '', title, {
        sizeHeight: notlike.search('label') !== -1 ? 'full' : 'auto'
    });
}

/**
 * Whether a menu URL, relative to the web root, opens a therapy group's
 * details page. Matches the route and method in any query order.
 *
 * @param {string} menuUrl
 * @returns {boolean}
 */
function isGroupDetailsUrl(menuUrl) {
    var parsed = new URL(menuUrl, window.location.origin);
    return parsed.origin === window.location.origin
        && parsed.pathname === '/interface/therapy_groups/index.php'
        && parsed.searchParams.get('method') === 'groupDetails';
}

/**
 * Handle a click on a main menu item: open it in a popup or in its target
 * tab, or alert when the item needs a patient, group, or encounter first.
 */
function menuActionClick(data,evt)
{
    // Yet another menu fixup for legacy 'popup'.
    // let's abandon a tab and call a support function from this view.
    // we'll take along uri and current menu label as title for dialog.
    // @TODO Possibly add global to allow tab or popup.
    if (data.target === 'pop') {
        let title = $(evt.currentTarget).text();
        return popMenuDialog(webroot_url + data.url(), title);
    }

    if(data.enabled())
    {
        // A locked (e-signed) encounter takes no new forms, but its fee sheet
        // stays available, as in the encounter's own form menu. The form is
        // read with the same match the navigation below uses to open it.
        var openedForm = data.url().match(/load_form.php\?formname=(\w+)/);
        if(data.requirement===2 && !(openedForm && openedForm[1] === 'fee_sheet'))
        {
            var encounterID=app_view_model.application_data[attendant_type]().selectedEncounterID();
            if(isEncounterLocked(encounterID))
            {
                alert(xl('This encounter is locked. No new forms can be added.'));
                return;
            }
        }

        // Fixups for loading a new encounter form, as these are now in tabs.
        var dataurl = data.url();
        var dataLabel = data.label();
        var matches = dataurl.match(/load_form.php\?formname=(\w+)/);
        if (matches) {
          // If the encounter frameset already exists, just tell it to add a tab for this form.
          for (var i = 0; i < frames.length; ++i) {
            if (frames[i].twAddFrameTab) {
              frames[i].twAddFrameTab('enctabs', data.label(), webroot_url + dataurl);
              activateTabByName(data.target,true);
              return;
            }
          }
          // Otherwise continue by creating the encounter frameset including this form.
          dataurl = '/interface/patient_file/encounter/encounter_top.php?formname=' +
            matches[1] + '&formdesc=' + encodeURIComponent(data.label());
        }

        // Opening the group closes a patient opened in another browser tab,
        // which the server allows only with the CSRF token.
        if (isGroupDetailsUrl(dataurl)) {
            dataurl += '&csrf_token_form=' + encodeURIComponent(csrf_token_js);
        }

        // Visit History names the encounter tab as its target; it gets its own
        // tab while an encounter is open there.
        const target = data.target === 'enc' && isVisitHistoryPath(dataurl) ? visitHistoryTabName() : data.target;

        navigateTab(webroot_url + dataurl, target, function () {
            activateTabByName(target,true);
            // Send telemetry event. This is sent after the tab is activated to ensure the tab is visible.
            if (top.telemetryEnabled) {
                reportMenuClickData(data);
            }
        },xl("Loading") + " " + dataLabel);

        var par = $(evt.currentTarget).closest("ul.menuEntries");
        par.wrap("<ul class='timedReplace' style='display:none;'></ul>");
        par.detach();
        setTimeout(function() {
           par.insertBefore(".timedReplace");
            $(".timedReplace").remove();
        }, 500);
    }
    else
    {
        if(data.requirement === 1)
        {
            alert((top.jsGlobals.enable_group_therapy == 1) ? xl('You must first select or add a patient or therapy group.') : xl('You must first select or add a patient.'));
        }
        else if((data.requirement === 2)||data.requirement === 3)
        {
            alert(xl('You must first select or create an encounter.'));
        }
    }

}

function reportMenuClickData(data, evt = 'menuClick') {
    top.restoreSession();
    const clickEventData = {
        action: 'reportMenuClickData',
        eventType: evt,
        eventLabel: data.label(),
        eventUrl: data.url(),
        eventTarget: data.target,
        csrf_token_form: top.csrf_token_js,
    };

    let url = top.webroot_url + '/library/ajax/track_events.php';
    fetch(url, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json'
        },
        body: JSON.stringify(clickEventData)
    }).catch(error => {
        console.error('reportMenu POST error:', error);
    });
}

/**
 * Whether the user may close the patient chart: true unless one of its tabs has
 * unsaved changes and the user declines to discard them.
 */
function patientChartCanClose()
{
    if (top.timed_out) {
        return true;
    }
    // The tabs clearPatient() closes along with the patient.
    const chartTabs = ['enc', visitHistoryTab, 'rev', 'pop', 'pat'];
    const dirty = app_view_model.application_data.tabs.tabsList().some(
        (tab) => chartTabs.includes(tab.name()) && tabHasUnsavedChanges(tab.window)
    );
    return !dirty || confirm(xl('You have unsaved changes. Do you want to proceed without saving?'));
}

// The user closes the patient chart (its close button or shortcut). Code that
// clears the patient itself, after a delete or to switch patients, calls
// clearPatient() directly and is not asked.
function closePatientChart()
{
    const patientTab = activePatientTab();
    if (patientTab) {
        // Closing the chart closes the patient's tab; it asks about unsaved changes itself.
        closePatientTab(patientTab);
        return;
    }
    if (patientChartCanClose()) {
        clearPatient();
    }
}

// clearSession false: the session already has no patient (another window closed it), so
// only the header and the chart tabs need clearing.
function clearPatient(openFinder = true, clearSession = true)
{
    top.restoreSession();
    const patientTab = activePatientTab();
    if (patientTab) {
        // The server closes the patient's tab and clears the session's patient (patient-tabs.js).
        closePatientTabOnServer(patientTab);
        closeChartTabsOf(patientTab.id);
        app_view_model.application_data.activePatientTabId(null);
    }
    app_view_model.application_data.patient(null);
    tabCloseByName('enc');
    tabCloseByName(visitHistoryTab);
    tabCloseByName('rev');
    tabCloseByName('pop');
    tabCloseByName('pat');
    if (openFinder) {
        navigateTab(webroot_url+'/interface/main/finder/dynamic_finder.php','fin', function () {
            activateTabByName('fin',true);
        });
    }

    if (WindowTitleAddPatient)
    {
        top.document.title = WindowTitleBase;
    }

    if (patientTab || !clearSession) {
        // Closing the patient tab already cleared the session's patient, or it had none.
        return;
    }
    // Clear the session's patient in turn with the patient tab changes (oneAtATime() in
    // patient-tabs.js, which also waits until this window is the one in use), so a patient
    // opened just after is not cleared by this request arriving late.
    oneAtATime(function () {
        return new Promise(function (resolve) {
            $.ajax({
                type: "POST",
                url: webroot_url+"/library/ajax/unset_session_ajax.php",
                data: {
                    func: "unset_pid",
                    csrf_token_form: csrf_token_js
                }
            }).always(resolve);
        });
    });
}

function clearTherapyGroup()
{
    top.restoreSession();
    app_view_model.application_data.therapy_group(null);
    tabCloseByName('gdg');
    tabCloseByName('enc');
    tabCloseByName(visitHistoryTab);
    navigateTab(webroot_url+'/interface/therapy_groups/index.php?method=listGroups','gfn', function () {
        activateTabByName('gfn',true);
    });

    //Ajax call to clear active patient in session
    $.ajax({
        type: "POST",
        url: webroot_url+"/library/ajax/unset_session_ajax.php",
        data: {
            func: "unset_gid",
            csrf_token_form: csrf_token_js
        },
        success:function( msg ) {


        }
    });
}

function openExistingTab(url, name) {
    for (let tabIdx = 0; tabIdx < app_view_model.application_data.tabs.tabsList().length; tabIdx++) {
        let currTab = app_view_model.application_data.tabs.tabsList()[tabIdx];
        let currTabUrl = currTab.url();
        let currTabName = currTab.name();
        //Check if URL is from $GLOBAL['default_tab']
        switch (currTabUrl) {
            case '../main_info.php':
                currTabUrl = webroot_url + '/interface/main/main_info.php';
                break;
            case '../../new/new.php':
                currTabUrl = webroot_url + '/interface/new/new.php';
                break;
            case '../../../interface/main/finder/dynamic_finder.php':
                currTabUrl = webroot_url + '/interface/main/finder/dynamic_finder.php';
                break;
            case '../../../interface/patient_tracker/patient_tracker.php?skip_timeout_reset=1':
                currTabUrl = webroot_url + '/interface/patient_tracker/patient_tracker.php?skip_timeout_reset=1';
                break;
            case '../../../interface/main/messages/messages.php?form_active=1':
                currTabUrl = webroot_url + '/interface/main/messages/messages.php?form_active=1';
                break;
        }
        if (url === currTabUrl) {
            currTab.visible(true);
            exist = true;
        }
        else if (url !== currTabUrl && currTabName == name) {
            currTab.visible(true);
            currTab.url(url);
        }
        else {
            if (!currTab.locked()) {
                currTab.visible(false);
            }
        }
    }
}
