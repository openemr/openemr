<?php

/**
 * This contains the tab set for encounter forms.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2017 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

// globals.php decides read-only vs writable session before it hands control
// back, so the request has to be read here. globals.php calls CurrentRequest::get()
// itself, so this is the same instance, not a second one.
require_once dirname(__DIR__, 3) . '/vendor/autoload.php';

use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Tabs\TabsWrapper;

// When invoked with set_encounter this script writes pid/encounter to the
// session, so declare the write intent up front and take the session lock once.
// Without it globals.php opens the session read-only (read_and_close) and each
// setpid()/setencounter() call has to reopen it mid-request, which logs a
// "Session reopened for writing after read_and_close" warning per write.
// Requests without set_encounter (returning from an encounter form) do not
// write, so they stay lock-free.
$request = CurrentRequest::get();
$sessionAllowWrite = $request->query->has('set_encounter');

require_once(__DIR__ . '/../../globals.php');
$srcdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir();

$session = SessionWrapperFactory::getInstance()->getActiveSession();
$encounter = $session->get('encounter', 0);
$rootdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getString('rootdir');

if ($request->query->has('set_encounter')) {
    // The billing page might also be setting a new pid.
    $setPid = $request->query->getInt('set_pid') ?: $request->query->getInt('pid');
    $setEncounter = $request->query->getInt('set_encounter');
    // Switching to another patient or encounter needs a CSRF token in the link.
    PatientSessionUtil::requireCsrfForLinkSwitch($request, $setPid ?: PatientSessionUtil::getPid(), $setEncounter);
    // Encounter forms show whatever encounter the session names, so the session may only
    // name one whose sensitivity the user holds.
    (new EncounterSensitivityGuard())->requireMayOpen($setPid ?: PatientSessionUtil::getPid(), $setEncounter);

    if ($setPid > 0 && $setPid !== PatientSessionUtil::getPid()) {
        setpid($setPid);
    }

    setencounter($setEncounter);
    $encounter = $setEncounter;
    $shellPid = $setPid > 0 ? $setPid : PatientSessionUtil::getPid();
    $shellPatient = sqlQuery(
        "SELECT fname, lname, pubpid, DOB, DATE_FORMAT(DOB,'%Y-%m-%d') AS DOB_YMD FROM patient_data WHERE pid = ?",
        [$shellPid]
    );
    $shellDate = getEncounterDateByEncounter($encounter);
    $shellWhen = '';
    if (is_array($shellDate) && isset($shellDate['date'])) {
        $shellWhen = oeFormatShortDate(date("Y-m-d", strtotime((string) $shellDate['date'])));
    }
}

$tabset = new TabsWrapper('enctabs');
$tabset->declareInitialTab(
    xl('Summary'),
    "<iframe class='w-100' style='height:94.5vh;border: 0;' src='forms.php'>" . xlt('Problem loading.') . "</iframe>"
);
// We might have been invoked to load a particular encounter form.
// In that case it will be the second tab, and removable.
if (!empty($_GET['formname'])) {
    $url = $rootdir . "/patient_file/encounter/load_form.php?" . QueryString::buildUntyped(['formname' => $_GET['formname']]);
    $tabset->declareInitialTab(
        $_GET['formdesc'],
        "<iframe name='enctabs-2' class='w-100' style='height:94.5vh;border: 0;' src='$url'>" . xlt('Problem loading.') . "</iframe>",
        true
    );
}

// This is for making the page title which will be picked up as the tab label.
$dateres = getEncounterDateByEncounter($encounter);
$encounter_date = date("Y-m-d", strtotime((string) $dateres["date"]));
?>
<!DOCTYPE html>
<html>
<head>
<title><?php echo text(oeFormatShortDate($encounter_date)) . ' ' . xlt('Encounter'); ?></title>
    <?php Header::setupHeader(); ?>
<?php echo $tabset->genCss(); ?>
<?php echo $tabset->genJavaScript(); ?>
<script>

$(function () {
  // Initialize support for the tab set.
  twSetup('enctabs');
});

<?php if ($request->query->has('set_encounter') && is_array($shellPatient ?? null)) {
    $shellName = trim(($shellPatient['fname'] ?? '') . ' ' . ($shellPatient['lname'] ?? ''));
    $shellDob = (string) ($shellPatient['DOB_YMD'] ?? '');
    $shellDied = is_patient_deceased((int) $shellPid);
    $shellDiedOn = is_array($shellDied) ? ($shellDied['date_deceased'] ?? '') : '';
    if ($shellDiedOn === '' || $shellDiedOn === null) {
        $shellDobLine = " " . xl('DOB') . ": " . oeFormatShortDate($shellDob) . " " . xl('Age') . ": " . getPatientAgeDisplay($shellDob);
    } else {
        $shellDobLine = " " . xl('DOB') . ": " . oeFormatShortDate($shellDob) . " " . xl('Age at death') . ": " . oeFormatAge($shellDob, (string) $shellDiedOn);
    }
    $shellPicture = (new \OpenEMR\Services\PatientService())->hasPictureForPid((int) $shellPid);
    ?>
$(window).on('load', function () {
  var nav = parent.left_nav;
  var model = parent.app_view_model;
  if (!nav || !model || !model.application_data || typeof parent.patient_data_view_model !== 'function') {
    return;
  }
  var pname = <?php echo js_escape($shellName); ?>;
  var pid = <?php echo js_escape((string) $shellPid); ?>;
  var pubpid = <?php echo js_escape((string) ($shellPatient['pubpid'] ?? '')); ?>;
  var dob = <?php echo js_escape($shellDobLine); ?>;
  var picture = <?php echo $shellPicture ? 'true' : 'false'; ?>;
  var current = model.application_data.patient();
  if (current && String(current.pid()) === String(pid)) {
    current.pname(pname);
    current.pubpid(pubpid);
    current.str_dob(dob);
    if (typeof current.loadInfo === 'function') {
      current.loadInfo();
    }
  } else {
    model.application_data.patient(new parent.patient_data_view_model(pname, pid, pubpid, dob, picture));
    model.application_data.therapy_group(null);
    if (parent.WindowTitleAddPatient) {
      parent.document.title = parent.WindowTitleBase + " - " + pname;
    }
    parent.attendant_type = 'patient';
    if (typeof model.attendant_template_type === 'function') {
      model.attendant_template_type('patient-data-template');
    }
  }
  var patient = model.application_data.patient();
  var eid = <?php echo js_escape((string) $encounter); ?>;
  var edate = <?php echo js_escape((string) $shellWhen); ?>;
  if (patient && typeof parent.encounter_data === 'function') {
    var found = false;
    var list = patient.encounterArray();
    for (var i = 0; i < list.length; i++) {
      if (String(list[i].id()) === String(eid)) {
        found = true;
        break;
      }
    }
    if (!found) {
      patient.encounterArray.push(new parent.encounter_data(eid, edate, ''));
    }
  }
  nav.setEncounter(edate, eid, 'enc');
});
<?php } ?>

// This is called to refresh encounter display data after something has changed it.
// Currently only the encounter summary tab will be refreshed.
function refreshVisitDisplay() {
  for (var i = 0; i < window.frames.length; ++i) {
    if (window.frames[i].refreshVisitDisplay) {
      window.frames[i].refreshVisitDisplay();
    }
  }
}

// Called from the individual iframes when their forms want to close.
// The iframe window name is passed and identifies which tab it is.
// The "refresh" argument indicates if encounter data may have changed.
function closeTab(winname, refresh) {
  twCloseTab('enctabs', winname);
  if (refresh) {
    refreshVisitDisplay();
  }
}

</script>
</head>
<body class='m-0'>
<?php echo $tabset->genHtml(); ?>
</body>
</html>
