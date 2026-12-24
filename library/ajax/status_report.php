<?php

/**
 * Collect status of a report in report_results sql table.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2012-2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// Used by the clinical quality report (patients/med) and the patient reminder
// batch (admin/batchcom).
if (!AclMain::aclCheckCore('patients', 'med') && !AclMain::aclCheckCore('admin', 'batchcom')) {
    AccessDeniedHelper::deny('status_report.php: patients/med or admin/batchcom required');
}

$statusReportId = CurrentRequest::get()->request->getInt('status_report_id');

//  Collect/bookmark a new report id in report_results sql table and send it back.
if ($statusReportId > 0) {
    echo getStatusReportDatabase($statusReportId);
} else {
    echo "ERROR";
}
