<?php

/**
 * Document Helper Functions for New Documents Module.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017-2018 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

// The patient picker lists patient names, so it takes the demographics permission.
if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::deny('document_helpers.php: patients/demo required', format: AccessDeniedResponseFormat::Json);
}

$query = CurrentRequest::get()->query;
$term = "%" . $query->getString('term') . "%";
$sqlLimit = $query->getInt('limit', 20);
$currentPid = OEGlobalsBag::getInstance()->get('pid');

$rows = QueryUtils::fetchRecords(
    "SELECT CONCAT(fname, ' ',lname,IF(IFNULL(deceased_date,0)=0,'','*')) as label, pid as value
        FROM patient_data
        HAVING label LIKE ?
        ORDER BY IF(IFNULL(deceased_date,0)=0, 0, 1) ASC, IFNULL(deceased_date,0) DESC, lname ASC, fname ASC
        LIMIT ?",
    [$term, $sqlLimit]
);
$resultpd = [];
foreach ($rows as $row) {
    if ($currentPid == $row['value']) {
        $row['value'] = "00";
        $row['label'] = xl("Locked") . "-" . xl("In Use") . ":" . $row['label'];
    }
    $resultpd[] = $row;
}
$resultpd[] = [
    'label' => "- " . xl("Reset to no patient") . " -",
    'value' => '00'
];

echo json_encode($resultpd);
