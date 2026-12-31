<?php

/**
 * view_form.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2024 Sophisticated Acquisitions <sophisticated.acquisitions@gmail.com>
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
use Symfony\Component\HttpFoundation\Response;

$clean_id = sanitizeNumber($_GET["id"]);

$pageName = 'view.php';
$isLBF = false;
/**
 * @global $incdir
 */
if (!str_starts_with((string) $_GET["formname"], 'LBF')) {
    // ensure the path variable has no illegal characters
    check_file_dir_name($_GET["formname"]);

    // ensure authorized to see the form
    if (!AclMain::aclCheckForm($_GET["formname"])) {
        $formLabel = xl_form_title(getRegistryEntryByDirectory($_GET["formname"], 'name')['name'] ?? '');
        $formLabel = $formLabel !== '' ? (string) $formLabel : (string) $_GET["formname"];
        AccessDeniedHelper::denyWithTemplate("ACL check failed for form: " . $formLabel, $formLabel);
    }
}

// Mirror load_form.php: drive pid/encounter from the session and confirm any
// requested form id belongs to the session's opened patient. The prior code
// let $_GET['pid'] / $_GET['encounter'] override session context directly.
$request = CurrentRequest::get();
$requestQuery = $request->query;
// Deny an id the included form would read differently from this guard
// (`00042`, `42abc`, `id[]=`), so the ownership check covers that form.
$formId = EncounterFormAccess::requestId($requestQuery, 'id');
if ($formId === null) {
    AccessDeniedHelper::deny('view_form.php: malformed form id', 'security-access', Response::HTTP_NOT_FOUND);
}
$formDir = $requestQuery->getString('formname');

$accessPid = PatientSessionUtil::getPid();
$accessEncounter = null;
$viewEncounter = EncounterSessionUtil::getEncounter();
// Each [pid, encounter] pair the included form may render must pass the sensitivity check
// below: always the session's, since some forms still render it, plus the link's and the
// form's own.
$sensitivityChecks = [[$accessPid, $viewEncounter]];

// The Billing Manager opens Misc Billing Options for a claim whose patient is
// often not the open chart, and the form switches to it when it loads. Check
// the request against the link's patient and encounter, which the link may
// only name with a CSRF token.
$billingLink = EncounterFormAccess::billingLinkTarget($requestQuery, $formDir);
if ($billingLink !== null) {
    PatientSessionUtil::requireCsrfForLinkSwitch($request, $billingLink['pid'], $billingLink['encounter']);
    $accessPid = $billingLink['pid'];
    $accessEncounter = $billingLink['encounter'];
    $viewEncounter = $billingLink['encounter'];
    $sensitivityChecks[] = [$accessPid, $viewEncounter];
}

if ($formId > 0) {
    $formOwner = EncounterFormAccess::fetchFormOwner($formId, $formDir);
    if (
        $formOwner === null
        || !EncounterFormAccess::isFormOwnedBySession($formOwner['pid'], $accessPid, $formOwner['encounter'], $accessEncounter)
    ) {
        AccessDeniedHelper::deny(
            sprintf('Form %d/%s not accessible by pid %d', $formId, $formDir, $accessPid),
            'security-access',
            Response::HTTP_NOT_FOUND,
        );
    }
    $viewEncounter = $formOwner['encounter'];
    $sensitivityChecks[] = [$formOwner['pid'], $viewEncounter];
}

$sensitivityGuard = new EncounterSensitivityGuard();
foreach ($sensitivityChecks as [$checkPid, $checkEncounter]) {
    $sensitivityGuard->requireMayOpen($checkPid, $checkEncounter);
}

$pid = $accessPid;
$encounter = $viewEncounter;

$formLocator = new FormLocator();
$file = $formLocator->findFile($_GET['formname'], $pageName, 'load_form.php');
require_once($file);

$id = $clean_id;
if (OEGlobalsBag::getInstance()->getBoolean('text_templates_enabled')) { ?>
    <script src="<?php echo attr(OEGlobalsBag::getInstance()->getWebRoot() . '/library/js/CustomTemplateLoader.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>
<?php } ?>
