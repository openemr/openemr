/**
 * user_data_view_model.js
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Kevin Yeh <kevin.y@integralemr.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Ranganath Pathak <pathak@scrs1.org>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2016 Kevin Yeh <kevin.y@integralemr.com>
 * @copyright Copyright (c) 2016-2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Ranganath Pathak <pathak@scrs1.org>
 * @copyright Copyright (c) 2018-2023 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

function user_data_view_model(username, fname, lname, authGrp) {
    const self = this;
    self.username = ko.observable(username);
    self.fname = ko.observable(fname);
    self.lname = ko.observable(lname);
    self.authorization_group = ko.observable(authGrp);
    self.messages = ko.observable(false);
    self.tasks = ko.observable('');
    self.tasksOverdue = ko.observable(false);
    self.portal = ko.observable(isPortalEnabled);
    self.portalAlerts = ko.observable("");
    self.portalAudits = ko.observable("");
    self.portalMail = ko.observable("");
    self.portalChats = ko.observable("");
    self.portalPayments = ko.observable("");
    self.servicesOther = ko.observable(isServicesOther);
    self.serviceAlerts = ko.observable("");
    self.smsAlerts = ko.observable("");
    self.faxAlerts = ko.observable("");

    return this;

}

function viewPtFinder(myMessage, searchAnyType, data, event)
{
    event.stopImmediatePropagation();
    event.preventDefault();
    let srchBox = document.getElementById("anySearchBox");
    srchBox.focus();

    let finderUrl = webroot_url+"/interface/main/finder/dynamic_finder.php";
    let srchBoxVal = srchBox.value.trim();
    let srchBoxWidth = srchBox.offsetWidth;
    let srchBoxLength = srchBoxWidth < 50 ? 0 : srchBoxVal.length;// to let input box with values be displayed on mousedown on Smartphones

    if (srchBoxLength > 0 ) {
        finderUrl += "?search_any=" + encodeURIComponent(srchBoxVal);
        navigateTab(finderUrl,"fin", function () {
            activateTabByName("fin",true);
        });
        srchBox.blur();
    } else if (srchBoxLength == 0 && srchBoxWidth > 50) {
        // 'fixed is similar to dual'
        if (searchAnyType == 'dual' || searchAnyType == 'fixed' ) {
            srchBox.blur();
            navigateTab(finderUrl,"fin", function () {
                activateTabByName("fin",true);
            });
        } else if (searchAnyType == 'comprehensive') {
            alert(arguments[0] );
            srchBox.focus();
        }
    }

}

function viewTgFinder()
{
    navigateTab(webroot_url+"/interface/therapy_groups/index.php?method=listGroups","gfn", function () {
        activateTabByName("gfn",true);
    });
}

function viewMessages()
{
    navigateTab(webroot_url+"/interface/main/messages/messages.php?form_active=1","msg", function () {
        activateTabByName("msg",true);
    });
}

/**
 * Shows the counts the background poll (library/ajax/dated_reminders_counter.php) returned on the
 * Messages and Tasks buttons: messages and due reminders, and the open tasks in the user's inbox,
 * red when any is overdue.
 */
function showUserWorkCounts(user, data)
{
    user.messages(data.reminderText);
    // A poll whose task count failed leaves it out: the button keeps what it showed.
    if ('taskCount' in data) {
        user.tasks(data.taskCount || '');
        user.tasksOverdue(!!data.taskOverdue);
    }
}

function viewTasks()
{
    navigateTab(webroot_url+"/interface/main/tasks/tasks.php","tsk", function () {
        activateTabByName("tsk",true);
    });
}

function viewPortalAudits()
{
    navigateTab(webroot_url+"/portal/patient/onsiteactivityviews","msc", function () {
        activateTabByName("msc",true);
    });
}

function viewPortalMail()
{
    navigateTab(webroot_url+"/portal/messaging/messages.php","por", function () {
        activateTabByName("por",true);
    });
}

function viewPortalPayments()
{
    navigateTab(webroot_url+"/portal/patient/onsiteactivityviews?activity=payment","msc", function () {
        activateTabByName("msc",true);
    });
}

function editSettings()
{
    navigateTab(webroot_url+"/interface/super/edit_globals.php?mode=user","msc", function () {
        activateTabByName("msc",true);
    });
}

function changePassword()
{
    navigateTab(webroot_url+"/interface/usergroup/user_info.php","msc", function () {
        activateTabByName("msc",true);
    });
}

function changeMFA()
{
    navigateTab(webroot_url+"/interface/usergroup/mfa_registrations.php","msc", function () {
        activateTabByName("msc",true);
    });
}

function logout()
{
    top.restoreSession();
    document.getElementById("logoutinnerframe").src = logoutUrl(false);
}

function timeoutLogout()
{
    top.restoreSession();
    document.getElementById("logoutinnerframe").src = logoutUrl(true);
}

// Pass the window's site along: when the session is already gone (expired and
// garbage collected, or ended elsewhere) logout.php has no other way to know it,
// and would send the window to the default site's login page.
function logoutUrl(timedOut)
{
    const params = new URLSearchParams();
    if (timedOut) {
        params.set('timeout', '1');
    }
    if (typeof site_id_js === 'string' && site_id_js !== '') {
        params.set('site', site_id_js);
    }
    const query = params.toString();
    return webroot_url + "/interface/logout.php" + (query ? "?" + query : "");
}

// main.php sets smsInboxUrl and faxInboxUrl from the messaging module's ServiceInboxEvent listener.
function viewSmsCount()
{
    navigateTab(smsInboxUrl, "sms", function () {
        activateTabByName("sms",true);
    });
}

function viewFaxCount()
{
    navigateTab(faxInboxUrl, "fax", function () {
        activateTabByName("fax",true);
    });
}
