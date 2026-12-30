<?php

/**
 * Ajax interface for popup of multi select patient.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Amiel Elboim <amielel@matrix.co.il>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2017 Amiel Elboim <amielel@matrix.co.il
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once('../../globals.php');

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AccessDeniedResponseFormat;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;


$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_GET, dieOnFail: true);

// Same permission as the Patient Finder (patients/demo).
if (!AclMain::aclCheckCore('patients', 'demo')) {
    AccessDeniedHelper::deny('multi_patients_finder_ajax.php: patients/demo required', format: AccessDeniedResponseFormat::Json);
}

$query = CurrentRequest::get()->query;
$type = $query->getString('type');
$search = $query->getString('search');
$results = [];

switch ($type) {
    case 'by-id':
        // load patients ids for select2.js library, expect receive 'text' and 'id'.
        $results = getPatientId("$search%", 'pubpid as text, pid as id', 'pubpid');
        foreach ($results as $key => $result) {
            // clean data using 'text' function
            $results[$key] = array_map(text(...), $result);
        }
        break;
    case 'by-name':
        // load patients names for select2.js library, expect receive 'text' and 'id'.
        $results = getPatientLnames("%$search%", 'pid as id, CONCAT(lname, ", ",fname)  as text', 'lname ASC, fname ASC');
        foreach ($results as $key => $result) {
            // clean data using 'text' function
            $results[$key] = array_map(text(...), $result);
        }
        break;
    case 'patient-by-id':
        $results = getPatientData($query->getInt('search'), 'id, pid, lname, fname, mname, pubpid, ss, DOB, phone_home');
        // clean data using 'text' function
        $results = array_map(text(...), $results);
        $results['DOB'] = oeFormatShortDate($results['DOB']);
        break;
}

$output = ['results' => $results];
echo json_encode($output);
die;
