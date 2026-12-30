<?php

/**
 * load_form.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\EncounterSensitivityGuard;
use OpenEMR\Common\Forms\FormLocator;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\EncounterSessionUtil;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Telemetry\TelemetryService;
use Symfony\Component\HttpFoundation\Response;

/**
 * @gloal $incdir the include directory
 */
$incdir ??= "";

$requestQuery = CurrentRequest::get()->query;
$sessionPid = PatientSessionUtil::getPid();
// Each [pid, encounter] pair the included form may render must pass the sensitivity check
// below: always the session's, plus the request's when it overrides them, since some forms
// still render the session pair.
$sensitivityChecks = [[$sessionPid, EncounterSessionUtil::getEncounter()]];

$pageName = "new.php";
if (!str_starts_with((string) $_GET["formname"], 'LBF')) {
    $requestPid = EncounterFormAccess::requestId($requestQuery, 'pid');
    if ($requestPid === null) {
        AccessDeniedHelper::deny('load_form.php: malformed pid', 'security-access', Response::HTTP_NOT_FOUND);
    }
    if ($requestPid > 0) {
        $requestEncounter = EncounterFormAccess::requestId($requestQuery, 'encounter');
        if ($requestEncounter === null) {
            AccessDeniedHelper::deny('load_form.php: malformed encounter', 'security-access', Response::HTTP_NOT_FOUND);
        }
        $pid = $requestPid;
        $encounter = $requestEncounter;
        $sensitivityChecks[] = [$requestPid, $requestEncounter];
    }

    // ensure the path variable has no illegal characters
    check_file_dir_name($_GET["formname"]);

    // ensure authorized to see the form
    if (!AclMain::aclCheckForm($_GET["formname"])) {
        $formLabel = xl_form_title(getRegistryEntryByDirectory($_GET["formname"], 'name')['name'] ?? '');
        $formLabel = $formLabel !== '' ? (string) $formLabel : (string) $_GET["formname"];
        AccessDeniedHelper::denyWithTemplate("ACL check failed for form: " . $formLabel, $formLabel);
    }
}
// Deny an id the included form would read differently from this guard
// (`00042`, `42abc`, `id[]=`), so the ownership check covers that form.
$formId = EncounterFormAccess::requestId($requestQuery, 'id');
if ($formId === null) {
    AccessDeniedHelper::deny('load_form.php: malformed form id', 'security-access', Response::HTTP_NOT_FOUND);
}
$formDir = $requestQuery->getString('formname');

if ($formId > 0) {
    $formOwner = EncounterFormAccess::fetchFormOwner($formId, $formDir);
    if ($formOwner === null || !EncounterFormAccess::isFormOwnedBySession($formOwner['pid'], $sessionPid)) {
        AccessDeniedHelper::deny(
            sprintf('Form %d/%s not accessible by session pid %d', $formId, $formDir, $sessionPid),
            'security-access',
            Response::HTTP_NOT_FOUND,
        );
    }
    // The form may render both its own encounter and the request's, so check both.
    $sensitivityChecks[] = [$formOwner['pid'], $formOwner['encounter']];
}

$sensitivityGuard = new EncounterSensitivityGuard();
foreach ($sensitivityChecks as [$checkPid, $checkEncounter]) {
    $sensitivityGuard->requireMayOpen($checkPid, $checkEncounter);
}

$formLocator = new FormLocator();
$file = $formLocator->findFile($_GET['formname'], $pageName, 'load_form.php');
require_once($file);

$telemetryService = new TelemetryService();
if ($telemetryService->isTelemetryEnabled()) {
    $telemetryService->reportClickEvent([
        'eventType' => 'encounterForm',
        'eventLabel' => $_GET['formname'] ?? 'Unknown',
        'eventUrl' => str_replace(OEGlobalsBag::getInstance()->getProjectDir(), '', $file),
        'eventTarget' => $pageName,
    ]);
}

if (OEGlobalsBag::getInstance()->getBoolean('text_templates_enabled') && $_GET['formname'] != 'fee_sheet') { ?>
    <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/library/js/CustomTemplateLoader.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>
<?php } ?>
