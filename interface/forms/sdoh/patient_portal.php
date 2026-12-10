<?php

/**
 * sdoh form
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Char Miller <charjmiller@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2022 Char Miller <charjmiller@gmail.com>
 * @copyright Copyright (c) 2022 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../globals.php");
require_once(__DIR__ . "/report.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\PatientSessionUtil;

// Screening answers are clinical content; only users with patients/med and the
// form's own permission may read them, as on the encounter screen.
if (!AclMain::aclCheckCore('patients', 'med') || !AclMain::aclCheckForm('sdoh')) {
    AccessDeniedHelper::deny('ACL check failed for patients/med and the sdoh form: SDOH render');
}

$formid = CurrentRequest::get()->query->getInt('formid');
if ($formid <= 0) {
    exit;
}

$formMetaData = QueryUtils::querySingleRow(
    "SELECT `date` FROM `forms` WHERE `form_id` = ? AND `formdir` = ? AND `pid` = ?",
    [$formid, 'sdoh', PatientSessionUtil::getPid()]
);
$formDate = is_array($formMetaData) && is_string($formMetaData['date'] ?? null) ? $formMetaData['date'] : '';

ob_start();
echo "<h2>" . xlt("Social Screening Tool") . "</h2>";
echo text(oeFormatShortDate($formDate)) . "<br><br>";
sdoh_report('', '', '', $formid);
echo json_encode(ob_get_clean());
