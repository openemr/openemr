<?php

/**
 * Questionnaire form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2022 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
require_once(__DIR__ . "/report.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\PatientSessionUtil;

// Assessments are clinical content; only users with patients/med may read them.
if (!AclMain::aclCheckCore('patients', 'med')) {
    AccessDeniedHelper::deny('ACL check failed for patients/med: Questionnaire assessment render');
}

$formid = CurrentRequest::get()->query->getInt('formid');
if ($formid <= 0) {
    exit;
}

$formMetaData = QueryUtils::querySingleRow(
    "SELECT `date`, `form_name` FROM `forms` WHERE `form_id` = ? AND `formdir` = ? AND `pid` = ?",
    [$formid, 'questionnaire_assessments', PatientSessionUtil::getPid()]
);
$formName = is_array($formMetaData) && is_string($formMetaData['form_name'] ?? null) ? $formMetaData['form_name'] : '';
$formDate = is_array($formMetaData) && is_string($formMetaData['date'] ?? null) ? $formMetaData['date'] : '';

ob_start();
echo "<h3>" . text($formName) . "</h3>";
echo xlt("Dated") . ' ' . text(oeFormatShortDate($formDate)) . "<br><br>";
try {
    questionnaire_assessments_report('', '', '', $formid);
} catch (\Throwable $e) {
    ServiceContainer::getLogger()->error('Questionnaire assessment render failed', ['exception' => $e]);
    echo xlt("An error was encountered.");
}
echo json_encode(ob_get_clean());
