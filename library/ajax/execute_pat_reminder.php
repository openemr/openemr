<?php

/**
 * Process/send clinical reminders.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2012-2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../interface/globals.php");
require_once(__DIR__ . "/../reminders.php");

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

// Same permission as the batch reminder job (admin/batchcom); administrators
// run it from the Patient Reminders administration page.
if (!AclMain::aclCheckCore('admin', 'batchcom')) {
    AccessDeniedHelper::deny('execute_pat_reminder.php: admin/batchcom required');
}

// Remove time limit, since script can take many minutes
set_time_limit(0);

// Set the "nice" level of the process for these reports. When the "nice" level
// is increased, these cpu intensive reports will have less affect on the performance
// of other server activities, albeit it may negatively impact the performance
// of this report (note this is only applicable for linux).
if (!empty(OEGlobalsBag::getInstance()->get('pat_rem_clin_nice'))) {
    proc_nice(OEGlobalsBag::getInstance()->get('pat_rem_clin_nice'));
}

$request = CurrentRequest::get()->request;
$executeReportId = $request->getInt('execute_report_id');
$processType = $request->getString('process_type');

//  Start a report, which will be stored in the report_results sql table..
if ($executeReportId > 0 && ($processType === "process" || $processType === "process_send")) {
    if ($processType === "process_send") {
        update_reminders_batch_method('', '', $executeReportId, true);
    } else { // $processType === "process"
        update_reminders_batch_method('', '', $executeReportId);
    }
} else {
    echo "ERROR";
}
