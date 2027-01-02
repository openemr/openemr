<?php

/**
 * AJAX handler for logging a printing action.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2015 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../interface/globals.php");

use Html2Text\Html2Text;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\PrintAuditPatient;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\PatientDemographics\ViewEvent;

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

$postedRaw = CurrentRequest::get()->request->all()['patient_id'] ?? null;
$postedPid = PrintAuditPatient::postedId($postedRaw);
$rawPid = $session->get('pid', 0);
$sessionPid = 0;
if (is_int($rawPid) && $rawPid > 0) {
    $sessionPid = $rawPid;
} elseif (is_string($rawPid) && ctype_digit($rawPid)) {
    $sessionPid = (int) $rawPid;
}
$mayViewChart = false;
if ($postedPid > 0 && $sessionPid > 0 && $postedPid !== $sessionPid && AclMain::aclCheckCore('patients', 'med')) {
    $viewEvent = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(
        new ViewEvent($postedPid),
        ViewEvent::EVENT_HANDLE
    );
    $mayViewChart = $viewEvent->authorized() === true;
}
$patientId = PrintAuditPatient::accept($sessionPid, $postedPid, $mayViewChart);

EventAuditLogger::getInstance()->newEvent(
    "print",
    $session->get('authUser'),
    $session->get('authProvider'),
    1,
    (new Html2Text($_POST['comments'], ['do_links' => 'none', 'width' => 0]))->getText(),
    $patientId
);
