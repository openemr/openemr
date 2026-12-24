<?php

/**
 * POST-NUKE Content Management System
 * Based on:
 * PHP-NUKE Web Portal System - http://phpnuke.org/
 * Thatware - http://thatware.org/
 *
 * Purpose of this file: Directs to the start page as defined in config.php
 *
 * @author    Francisco Burzi
 * @author    Post-Nuke Development Team
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2001 by the Post-Nuke Development Team <http://www.postnuke.com/>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Appointment\Reschedule\AppointmentChange;
use OpenEMR\Appointment\Reschedule\AppointmentMove;
use OpenEMR\Appointment\Reschedule\AppointmentReschedule;
use OpenEMR\Appointment\Reschedule\AppointmentSetNotice;
use OpenEMR\Appointment\Reschedule\LegacyChangeChoices;
use OpenEMR\Appointment\Reschedule\LegacyRescheduleStore;
use OpenEMR\Appointment\Reschedule\LegacyScheduleCheck;
use OpenEMR\Appointment\Reschedule\LegacyStatusTracker;
use OpenEMR\Appointment\Reschedule\RescheduleEndpoint;
use OpenEMR\Appointment\VisitList\VisitListService;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\HolidayService;
use OpenEMR\Services\PatientTrackerService;

require_once 'includes/pnAPI.php';

$session = SessionWrapperFactory::getInstance()->getActiveSession();

// A move or a line change from the hover box (library/js/calendarHoverCard.js), or a drag
// (library/js/calendarDragDrop.js).
if (array_intersect(['pc_reschedule', 'pc_change', 'pc_move'], CurrentRequest::get()->request->keys()) !== []) {
    if (!AclMain::aclCheckCore('patients', 'appt', '', ['write', 'wsome'])) {
        AccessDeniedHelper::deny('Calendar reschedule: patients/appt write required');
    }
    // todaysEncounterCheck(), for a check-in status that opens the day's encounter.
    require_once OEGlobalsBag::getInstance()->getString('srcdir') . '/encounter_events.inc.php';
    // fetchEvents(), for the provider's schedule.
    require_once OEGlobalsBag::getInstance()->getString('srcdir') . '/appointments.inc.php';
    $globals = OEGlobalsBag::getInstance();
    $rescheduleUser = $session->get('authUserID');
    $rescheduleUserName = $session->get('authUser');
    // One instant for the whole request: whether a block's date has passed is asked before the
    // save (the confirmation) and again when its patients move, and both must give one answer,
    // even when the request runs across midnight.
    $requestClock = new FrozenClock(ServiceContainer::getClock()->now());
    $visitLists = new VisitListService(clock: $requestClock);
    $rescheduleStore = new LegacyRescheduleStore(
        is_scalar($rescheduleUser) ? (string) $rescheduleUser : '',
        new LegacyStatusTracker(
            is_string($rescheduleUserName) ? $rescheduleUserName : '',
            $globals->getInt('auto_create_new_encounters') !== 0,
            ServiceContainer::getClock(),
            new PatientTrackerService()
        ),
        $visitLists
    );
    $scheduleCheck = new LegacyScheduleCheck(
        HolidayService::createForLegacyContext(),
        $globals->getInt('calendar_interval'),
        $globals->getInt('schedule_start'),
        $globals->getInt('schedule_end')
    );
    $appointmentSet = new AppointmentSetNotice($rescheduleStore, $globals->getKernel()->getEventDispatcher());
    // The user's own facilities when the calendar limits them, as it does below.
    $limitFacilities = $session->get('userauthorized') != 1 && $globals->getBoolean('restrict_user_facility');
    $changeChoices = new LegacyChangeChoices(
        $globals->getInt('time_display_format') === 1,
        $globals->getInt('schedule_start'),
        $globals->getInt('schedule_end'),
        $globals->getInt('calendar_interval'),
        $limitFacilities && is_numeric($rescheduleUser) ? (int) $rescheduleUser : null,
        new VisitListService()
    );
    (new RescheduleEndpoint(
        new AppointmentReschedule($rescheduleStore, $scheduleCheck, $appointmentSet, $requestClock),
        new AppointmentChange($rescheduleStore, $changeChoices, $scheduleCheck, $appointmentSet, $requestClock),
        new AppointmentMove($rescheduleStore, $scheduleCheck, $appointmentSet, $changeChoices, $requestClock),
        static fn(string $token): bool => CsrfUtils::verifyCsrfToken($token, $session),
        AclMain::aclCheckCore('patients', 'appt', '', 'write'),
        $globals->getBoolean('gbl_appt_followup_interval'),
        $globals->getBoolean('gbl_calendar_hover_box'),
        $globals->getBoolean('gbl_calendar_drag_drop')
    ))->respond(CurrentRequest::get())->send();
    exit();
}

// these will be used in below SessionUtil::setSession to set applicable session variables
$sessionSetArray = [];

// From Michael Brinson 2006-09-19:
if (isset($_POST['pc_username'])) {
    $sessionSetArray['pc_username'] = $_POST['pc_username'];
}

// (CHEMED) Facility filter
if (isset($_POST['all_users'])) {
    $sessionSetArray['pc_username'] = $_POST['all_users'];
}

// bug fix to allow default selection of a provider
// added 'if..POST' check -- JRM
if (isset($_REQUEST['pc_username']) && $_REQUEST['pc_username']) {
    $sessionSetArray['pc_username'] = $_REQUEST['pc_username'];
}

// FACILITY FILTERING (lemonsoftware) (CHEMED)
$sessionSetArray['pc_facility'] = 0;

if (OEGlobalsBag::getInstance()->getBoolean('login_into_facility')) {
    $sessionSetArray['pc_facility'] = $session->get('facilityId');
} else {
    if (isset($_COOKIE['pc_facility']) && OEGlobalsBag::getInstance()->getBoolean('set_facility_cookie')) {
        $sessionSetArray['pc_facility'] = $_COOKIE['pc_facility'];
    }
}

// override the cookie if the user doesn't have access to that facility any more
if ($session->get('userauthorized') != 1 && OEGlobalsBag::getInstance()->getBoolean('restrict_user_facility')) {
    $facilities = getUserFacilities($session->get('authUserID'));
    // use the first facility the user has access to, unless...
    $sessionSetArray['pc_facility'] = $facilities[0]['id'];
    // if the cookie is in the users' facilities, use that.
    foreach ($facilities as $facrow) {
        if (($facrow['id'] == $_COOKIE['pc_facility']) && OEGlobalsBag::getInstance()->getBoolean('set_facility_cookie')) {
            $sessionSetArray['pc_facility'] = $_COOKIE['pc_facility'];
        }
    }
}

if (isset($_POST['pc_facility'])) {
    $sessionSetArray['pc_facility'] = $_POST['pc_facility'];
}

/********************************************************************/

if (isset($_GET['pc_facility'])) {
    $sessionSetArray['pc_facility'] = $_GET['pc_facility'];
}

if (OEGlobalsBag::getInstance()->getBoolean('set_facility_cookie')) {
    $pc_facility = $session->get('pc_facility');
    if (!OEGlobalsBag::getInstance()->getBoolean('login_into_facility') && ($pc_facility ?? 0) > 0) {
        // If login_into_facility is turn on $_COOKIE['pc_facility'] was saved in the login process.
        // In the case that login_into_facility is turn on you don't want to save different facility than the selected in the login screen.
        setcookie("pc_facility", (string) $pc_facility, ['expires' => time() + (3600 * 365)]);
    }
}

// Simplifying by just using request variable instead of checking for both post and get - KHY
if (isset($_REQUEST['viewtype'])) {
    $sessionSetArray['viewtype'] = $_REQUEST['viewtype'];
}

// Set the session variables
SessionUtil::setSession($sessionSetArray);

// start PN
pnInit();

// Get variables
[$module, $func, $type] = pnVarCleanFromInput('module', 'func', 'type');

if ($module != "PostCalendar") {
    // exit if not using PostCalendar module
    exit;
}

if ($type == "admin") {
    if (!AclMain::aclCheckCore('admin', 'calendar')) {
        // exit if do not have access
        exit;
    }
    if (
        !in_array($func, ["modifyconfig", "clearCache", "testSystem", "categories", "categoriesConfirm", "categoriesUpdate"])
    ) {
        // only support certain functions in admin use
        exit;
    }
}

if (empty($type)) {
    $type = 'user';
}

if ($type == "user") {
    if (
        ($func != "view") &&
        ($func != "search")
    ) {
        // only support view and search functions in for non-admin use
        exit;
    }
}

if (($type != "user") && ($type != "admin")) {
    // only support admin and user type
    exit;
}

// Defaults for variables
if (isset($catid)) {
    pnVarCleanFromInput('catid');
}

if (pnModAvailable($module)) {
    if (pnModLoad($module, $type)) {
        // Run the function
        $return = pnModFunc($module, $type, $func);
    } else {
        $return = false;
    }
} else {
    $return = false;
}

// Sort out return of function.  Can be
// true - finished
// false - display error msg
// text - return information
if ((empty($return)) || ($return == false)) {
    // Failed to load the module
    $output = new pnHTML();
    $body  = $output->generateStartPage();
    $body .= $output->generateText('Failed to load module ' . text($module) . ' ( At function: "' . text($func) . '" )');
    $body .= $output->generateEndPage();
    $output->PrintPage($body);
    exit;
} elseif (strlen((string) $return) > 1) {
    // Text
    $output = new pnHTML();
    $output->SetInputMode(_PNH_VERBATIMINPUT);
    $body = $output->generateText($return);
    $output->SetInputMode(_PNH_PARSEINPUT);
    $output->PrintPage($body);
}

// $return === true means "finished"; fall through to exit.
exit;
