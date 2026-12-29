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

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Services\LBF\EncounterShellSync;
use OpenEMR\Services\PatientService;
use OpenEMR\Tabs\TabsWrapper;

// When invoked with set_encounter this script writes pid/encounter to the
// session, so declare the write intent up front and take the session lock once.
// Without it globals.php opens the session read-only (read_and_close) and each
// setpid()/setencounter() call has to reopen it mid-request, which logs a
// "Session reopened for writing after read_and_close" warning per write.
// Requests without set_encounter (returning from an encounter form) do not
// write, so they stay lock-free.
$request = CurrentRequest::get();
$shellSync = '';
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
        if ($session->has('therapy_group')) {
            \OpenEMR\Common\Session\SessionUtil::unsetSession('therapy_group');
        }
        $attendant_type = 'pid';
        \OpenEMR\Core\OEGlobalsBag::getInstance()->set('attendant_type', 'pid');
    }

    setencounter($setEncounter);
    $encounter = EncounterSessionUtil::getEncounter();
    $attendantType = \OpenEMR\Core\OEGlobalsBag::getInstance()->getString('attendant_type');
    $shellPid = $setPid > 0 ? $setPid : PatientSessionUtil::getPid();
    if ($attendantType !== 'gid' && $shellPid > 0) {
        $shellPatient = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT
                fname,
                lname,
                pubpid,
                DOB,
                DATE_FORMAT(DOB, '%Y-%m-%d') AS DOB_YMD
            FROM patient_data
            WHERE pid = ?
            SQL,
            [$shellPid]
        );
        $shellDate = getEncounterDateByEncounter($encounter);
        $shellWhen = '';
        $rawDate = is_array($shellDate) ? ($shellDate['date'] ?? null) : null;
        if (is_string($rawDate)) {
            $stamp = strtotime($rawDate);
            if ($stamp !== false) {
                $formatted = oeFormatShortDate(date('Y-m-d', $stamp));
                if (is_string($formatted)) {
                    $shellWhen = $formatted;
                }
            }
        }
        $died = is_patient_deceased($shellPid);
        $diedOn = '';
        if (is_array($died)) {
            $rawDied = $died['date_deceased'] ?? null;
            $diedOn = is_string($rawDied) ? $rawDied : '';
        }
        $dobRaw = is_array($shellPatient) ? ($shellPatient['DOB_YMD'] ?? null) : null;
        $dobYmd = is_string($dobRaw) ? $dobRaw : '';
        $fname = is_array($shellPatient) && is_string($shellPatient['fname'] ?? null) ? $shellPatient['fname'] : '';
        $lname = is_array($shellPatient) && is_string($shellPatient['lname'] ?? null) ? $shellPatient['lname'] : '';
        $pubpid = is_array($shellPatient) && is_string($shellPatient['pubpid'] ?? null) ? $shellPatient['pubpid'] : '';
        $text = static function (mixed $value): string {
            if (is_string($value)) {
                return $value;
            }
            return is_int($value) ? sprintf('%d', $value) : '';
        };
        $dobText = $text(oeFormatShortDate($dobYmd));
        if ($diedOn === '') {
            $dobLine = " " . $text(xl('DOB')) . ": " . $dobText . " " . $text(xl('Age')) . ": " . $text(getPatientAgeDisplay($dobYmd));
        } else {
            $dobLine = " " . $text(xl('DOB')) . ": " . $dobText . " " . $text(xl('Age at death')) . ": " . ($dobYmd === '' ? '' : $text(oeFormatAge($dobYmd, $diedOn)));
        }
        $encounterId = sprintf('%d', $encounter);
        $shellSync = ServiceContainer::getTwig()->render(
            'encounter/shell_sync.html.twig',
            (new EncounterShellSync(
                name: trim($fname . ' ' . $lname),
                pid: sprintf('%d', $shellPid),
                pubpid: $pubpid,
                dobLine: $dobLine,
                hasPicture: (new PatientService())->hasPictureForPid($shellPid),
                encounterId: $encounterId,
                encounterWhen: $shellWhen,
            ))->context()
        );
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
<?php echo $tabset->genJavaScript() . $shellSync; ?>
<script>

$(function () {
  // Initialize support for the tab set.
  twSetup('enctabs');
});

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
