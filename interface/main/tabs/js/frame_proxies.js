/**
 * frame_proxies.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2016 Kevin Yeh <kevin.y@integralemr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

var RTop = {
    set location(url)
    {
        // A link to a patient's dashboard opens the patient in a patient tab (patient-tabs.js).
        const parsed = new URL(url, window.location.href);
        const setPid = parseInt(parsed.searchParams.get('set_pid'), 10);
        if (parsed.pathname.endsWith('/patient_file/summary/demographics.php') && setPid > 0) {
            openPatientTab(setPid, parseInt(parsed.searchParams.get('set_encounterid'), 10) || 0);
            return;
        }
        navigateTab(url,"pat", function () {
            activateTabByName("pat",true);
        });

    }
};

var attendant_type = 'patient';

var left_nav = {

};

// The patient a hidden patient's page reports to while it finishes loading
// (see left_nav.setPatient()); null for the patient shown.
left_nav.hiddenPatient = null;
// Pages that report asks to open (left_nav.loadFrame()), held until it is
// known whether the patient was switched to; null when not holding.
left_nav.heldFrames = null;

// Where a page's encounter list and selected encounter go: a hidden patient's
// own patient, or the bar of the patient shown.
left_nav.encounterTarget = function()
{
    return left_nav.hiddenPatient || app_view_model.application_data[attendant_type]();
};

left_nav.setPatient = function(pname, pid, pubpid, frname, str_dob, hasPicture)
{
    // An open patient who is not the one shown. Either a hidden patient's page that
    // finished loading after the user switched away, or a link in the page shown that
    // went to that patient (the server then switched to them). Which page reported isn't
    // known here, so: the report goes on that patient's own tab (with the encounter calls
    // that follow in the same script), and pages it asks to open wait; then the server
    // says whether it switched (followPatientChange(), patient-tabs.js). Only then is the
    // patient shown and are those pages opened.
    const hiddenTab = hiddenPatientTabOf(pid);
    if (hiddenTab) {
        hiddenTab.patient = new patient_data_view_model(pname, pid, pubpid, str_dob, hasPicture);
        left_nav.hiddenPatient = hiddenTab.patient;
        const held = [];
        left_nav.heldFrames = held;
        setTimeout(function () {
            left_nav.hiddenPatient = null;
            left_nav.heldFrames = null;
        }, 0);
        followPatientChange(hiddenTab).then(function (switched) {
            // The report is over: stop holding before opening what it asked for.
            if (left_nav.heldFrames === held) {
                left_nav.hiddenPatient = null;
                left_nav.heldFrames = null;
            }
            if (switched) {
                held.forEach((frame) => left_nav.loadFrame(...frame));
            }
        });
        return;
    }

    // A placeholder (patient-tabs.js) shows the patient until here; replace it as a new patient.
    if((app_view_model.application_data.patient()!==null) && !app_view_model.application_data.patient().placeholder && (pid===app_view_model.application_data.patient().pid()))
    {
        app_view_model.application_data.patient().pname(pname);
        app_view_model.application_data.patient().pubpid(pubpid);
        app_view_model.application_data.patient().str_dob(str_dob);
        app_view_model.application_data.patient().loadInfo();

        return;
    }
    var new_patient=new patient_data_view_model(pname,pid,pubpid,str_dob,hasPicture);
    app_view_model.application_data.patient(new_patient);
    app_view_model.application_data.therapy_group(null);

    if (WindowTitleAddPatient)
    {
        top.document.title = WindowTitleBase + " - " + pname;
    }

    navigateTab(webroot_url+"/interface/patient_file/history/encounters.php","enc", function () {
        tabCloseByName('rev');
    });
    // The other patient's visit history, when it had a tab of its own.
    tabCloseByName(visitHistoryTab);

    /* close therapy group tabs */
    tabCloseByName('gdg');
    attendant_type = 'patient';
    app_view_model.attendant_template_type('patient-data-template');
    // Keep the patient tabs in step with a patient opened by a page in this tab.
    followPatientChange();
};

left_nav.setTherapyGroup = function(group_id, group_name){

    if((app_view_model.application_data.therapy_group()!==null) && (group_id===app_view_model.application_data.therapy_group().gid()))
    {
        app_view_model.application_data.therapy_group().gname(group_name);
        app_view_model.application_data.therapy_group().gid(group_id);
        navigateTab(webroot_url+"/interface/therapy_groups/index.php?method=listGroups","gfn", function () {
            activateTabByName('gdg',true);
        });
        return;
    }
    var new_therapy_group=new therapy_group_view_model(group_id,group_name);
    app_view_model.application_data.therapy_group(new_therapy_group);
    app_view_model.application_data.patient(null);
    navigateTab(webroot_url+"/interface/therapy_groups/index.php?method=listGroups","gfn");
    navigateTab(webroot_url+"/interface/therapy_groups/index.php?method=groupDetails&group_id=from_session","gdg", function () {
        activateTabByName('gdg',true);
    });
    navigateTab(webroot_url+"/interface/patient_file/history/encounters.php","enc");
    tabCloseByName(visitHistoryTab);
    tabCloseByName('gng');
    /* close patient tab */
    tabCloseByName('pat');
    attendant_type = 'therapy_group';
    app_view_model.attendant_template_type('therapy-group-template');
};

left_nav.setPatientEncounter = function(EncounterIdArray,EncounterDateArray,CalendarCategoryArray)
{

    const target = left_nav.encounterTarget();
    target.encounterArray.removeAll();
    for(var encIdx=0;encIdx<EncounterIdArray.length;encIdx++)
    {
        target.encounterArray.push(
            new encounter_data(EncounterIdArray[encIdx], EncounterDateArray[encIdx], CalendarCategoryArray[encIdx]));
    }
};

left_nav.setEncounter=function(edate, eid, frname)
{
    left_nav.encounterTarget().selectedEncounterID(eid);
};

left_nav.loadFrame=function(id,name,url)
{
    if (left_nav.heldFrames) {
        // Asked by a page reporting a patient who isn't shown: wait (see left_nav.setPatient()).
        left_nav.heldFrames.push([id, name, url]);
        return;
    }
    if(name==="")
    {
        name='enc';
    }
    navigateTab(webroot_url+"/interface/"+url,name, function () {
        activateTabByName(name,true);
        closeVisitHistoryTabFor(name);
    });
};

// Promise-based loadFrame function
function asyncLoadFrame(id, name, url) {
    return new Promise((resolve, reject) => {
        try {
            if (name === "") {
                name = 'enc';
            }
            navigateTab(webroot_url + "/interface/" + url, name, function () {
                activateTabByName(name, true);
                closeVisitHistoryTabFor(name);
                resolve(); // Resolve the Promise after successful tab activation
            });
        } catch (error) {
            reject(error); // Reject the Promise on error
        }
    });
}

left_nav.syncRadios = function()
{

};

left_nav.clearEncounter = function () {
    app_view_model.application_data[attendant_type]().selectedEncounterID('');
};

//Removes an item from the Encounter drop down.
left_nav.removeOptionSelected = function (EncounterId)
{
    var self = app_view_model.application_data[attendant_type]();
    for (var encIdx = 0; encIdx < self.encounterArray().length; encIdx++) {
        var curEnc = self.encounterArray()[encIdx];
        if (curEnc.id() === self.selectedEncounterID()) {
            self.encounterArray.remove(curEnc);
            return;
        }
    }
};
