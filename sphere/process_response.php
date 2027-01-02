<?php

/**
 * process_response.php
 *
 * Receives the middleman (initial_response.php) script from Sphere to avoid cross origin breakage.
 * Csrf prevention is maintained.
 * Works in both core and portal.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2021 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputInt;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Common\Session\PortalSessionPidGuard;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\PaymentProcessing\PaymentPagePatients;
use OpenEMR\PaymentProcessing\PaymentProcessing;

// Will start the (patient) portal OpenEMR session/cookie.
// Need access to classes, so run autoloader now instead of in globals.php.
require_once(__DIR__ . "/../vendor/autoload.php");
$session = SessionWrapperFactory::getInstance()->getActiveSession();

$isPortal = false;
if ($session->has('pid') && $session->has('patient_portal_onsite_two')) {
    $pid = $session->get('pid');
    $ignoreAuth_onsite_portal = true;
    $isPortal = true;
    require_once(__DIR__ . "/../interface/globals.php");
} else {
    SessionWrapperFactory::getInstance()->destroyPortalSession();
    $ignoreAuth = false;
    $session = SessionWrapperFactory::getInstance()->getCoreSession();
    require_once(__DIR__ . "/../interface/globals.php");
}

CsrfUtils::checkCsrfInput(INPUT_GET, key: 'csrf_token', subject: 'sphere', dieOnFail: true);

if (OEGlobalsBag::getInstance()->get('payment_gateway') != 'Sphere') {
    die(xlt("Feature not activated"));
}

// The response is for the patient who is signed in to the portal, or in the clinic for a patient
// whose payment page was opened in this session.
$responsePid = CurrentRequest::get()->query->getString('patient_id_cc');
if ($isPortal) {
    PortalSessionPidGuard::assertMatchesSession($responsePid, $pid);
} elseif (!AclMain::aclCheckCore('acct', 'bill', '', 'write')) {
    AccessDeniedHelper::deny('ACL check failed for acct/bill/write: Sphere payment response');
} elseif (PaymentPagePatients::find($responsePid) === null) {
    AccessDeniedHelper::deny('Sphere payment response: payment page was not opened for this patient');
}
?>

<html>
<head>
    <?php
    Header::setupHeader('opener');

    $auditData = ['get' => $_GET, 'post' => $_POST];

    if ($_GET['front'] == 'patient') {
        // will not show error descriptions in patient front
        $description = '';
    } else { // $_GET['front'] == 'clinic-phone' || $_GET['front'] == 'clinic-retail'
        $description = (!empty($_POST['description'])) ? ' (' . $_POST['description'] . ')' : '';
    }

    if (!empty($_GET['cancel']) && ($_GET['cancel'] == 'cancel')) {
        PaymentProcessing::saveAudit('sphere', $_GET['patient_id_cc'], 0, $auditData, $_POST['ticket']);
        echo "<script>opener.sphereNotSuccess(" . xlj("Transaction Cancelled") . ");dlgclose();</script>";
    } elseif (($_POST['status_name'] == 'baddata') || ($_POST['status_name'] == 'error')) {
        PaymentProcessing::saveAudit('sphere', $_GET['patient_id_cc'], 0, $auditData, $_POST['ticket'], $_POST['transid'] ?? null, $_POST['action_name'] ?? null, $_POST['amount'] ?? null);
        $msg = js_escape(xl("Transaction Error") . $description);
        echo "<script>opener.sphereNotSuccess(" . $msg . ");dlgclose();</script>";
    } elseif ($_POST['status_name'] == 'decline') {
        PaymentProcessing::saveAudit('sphere', $_GET['patient_id_cc'], 0, $auditData, $_POST['ticket'], $_POST['transid'], $_POST['action_name'], $_POST['amount']);
        $msg = js_escape(xl("Transaction Declined") . $description);
        echo "<script>opener.sphereNotSuccess(" . $msg . ");dlgclose();</script>";
    } elseif ($_POST['status_name'] == 'approved') {
        // Success!
        PaymentProcessing::saveAudit('sphere', $_GET['patient_id_cc'], 1, $auditData, $_POST['ticket'], $_POST['transid'], $_POST['action_name'], $_POST['amount']);
        if ($_GET['front'] == 'patient') {
            // Store payment result in session keyed by ticket - paylib.php retrieves it
            $ticket = InputString::of(CurrentRequest::get()->request, 'ticket') ?? '';
            $patientId = InputInt::of(CurrentRequest::get()->query, 'patient_id_cc') ?: 0;
            SessionUtil::setSession('sphere_payment_result_' . $ticket, [
                'patient_id' => $patientId,
                'transid' => InputString::of(CurrentRequest::get()->request, 'transid') ?? '',
                'authcode' => InputString::of(CurrentRequest::get()->request, 'authcode') ?? '',
                'name' => InputString::of(CurrentRequest::get()->request, 'name') ?? '',
                'status_name' => InputString::of(CurrentRequest::get()->request, 'status_name') ?? '',
                'cc' => InputString::of(CurrentRequest::get()->request, 'cc') ?? '',
                'ccBrand' => InputString::of(CurrentRequest::get()->request, 'ccBrand') ?? '',
                // What Sphere charged, so paylib.php can compare it with the invoice selection.
                'amount' => InputString::of(CurrentRequest::get()->request, 'amount') ?? '',
            ]);
            echo "<script>opener.sphereSuccess();dlgclose();</script>";
        } else { // $_GET['front'] == 'clinic-phone' || $_GET['front'] == 'clinic-retail'
            echo "<script>opener.sphereSuccess(" . js_escape($_POST['transid']) . ");dlgclose();</script>";
        }
    } else {
        PaymentProcessing::saveAudit('sphere', $_GET['patient_id_cc'], 0, $auditData, $_POST['ticket'], $_POST['transid'] ?? null, $_POST['action_name'] ?? null, $_POST['amount'] ?? null);
        $msg = js_escape(xl("Transaction Not Successful") . $description);
        echo "<script>opener.sphereNotSuccess(" . $msg . ");dlgclose();</script>";
    }
    ?>
</head>
<body>
</body>
</html>
