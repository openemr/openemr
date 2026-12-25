<?php

/**
 * namespace OnsitePortal
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2006-2020 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2016-2019 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2019 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\FormatMoney;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\PaymentProcessing\Recorder;
use OpenEMR\PaymentProcessing\Sphere\SpherePayment;
use OpenEMR\Services\PatientReview\Portal\PaymentPostingLock;
use OpenEMR\Services\PatientReview\Portal\PortalPaymentAmount;
use OpenEMR\Services\PatientReview\Portal\PortalReviewWorkflows;
use OpenEMR\Services\PatientReview\Portal\SessionReviewActor;
use OpenEMR\Services\PatientReview\ReviewQueueFactory;
use OpenEMR\Services\PatientReview\ReviewStatus;

// Will start the (patient) portal OpenEMR session/cookie.
// Need access to classes, so run autoloader now instead of in globals.php.
require_once(__DIR__ . "/../vendor/autoload.php");
$globalsBag = OEGlobalsBag::getInstance();
$v_js_includes = $globalsBag->get('v_js_includes');
$session = SessionWrapperFactory::getInstance()->getActiveSession();

$isPortal = false;
$pid = null;
if (!empty($session->get('pid')) && !empty($session->get('patient_portal_onsite_two'))) {
    $pid = $session->get('pid');
    $ignoreAuth_onsite_portal = true;
    $isPortal = true;
    require_once(__DIR__ . "/../interface/globals.php");
} else {
    SessionWrapperFactory::getInstance()->destroyPortalSession();
    $ignoreAuth = false;
    $session = SessionWrapperFactory::getInstance()->getCoreSession();
    require_once(__DIR__ . "/../interface/globals.php");
    if (!$session->has('authUserID')) {
        $landingpage = "index.php";
        header('Location: ' . $landingpage);
        exit();
    }
}
$portalAssetRoot = $globalsBag->getString('webroot') . '/portal';

if (!$isPortal) {
    if (!AclMain::aclCheckCore('acct', 'bill', '', 'write') && !AclMain::aclCheckCore('acct', 'eob', '', 'write')) {
        AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill or acct/eob: Portal Payment", xl("Record Payment"));
    }
}

$srcdir = $globalsBag->getString('srcdir');
require_once("$srcdir/options.inc.php");
require_once("$srcdir/encounter_events.inc.php");

$code_types = CodeTypeRegistry::codeTypes();

$twig = ServiceContainer::getTwig();

$cryptoGen = ServiceContainer::getCrypto();

// The keys the card gateway's browser script needs. A key that cannot be decrypted (the site's
// keys were replaced after it was saved) is logged and left empty, so the page still opens for
// staff review and for a payment already pending; the gateway's script is then not loaded and
// the patient is not offered a card payment that cannot work.
$cardGateway = $globalsBag->getString('payment_gateway');
$gatewayPublicKey = '';
$gatewayApiKey = '';
$gatewayKeysReadable = true;
if ($cardGateway === 'AuthorizeNet' || $cardGateway === 'Stripe') {
    try {
        $gatewayPublicKey = $cryptoGen->decryptFromDatabase($globalsBag->getString('gateway_public_key'));
        if ($cardGateway === 'AuthorizeNet') {
            $gatewayApiKey = $cryptoGen->decryptFromDatabase($globalsBag->getString('gateway_api_key'));
        }
    } catch (CryptoGenException $e) {
        $gatewayKeysReadable = false;
        $gatewayPublicKey = '';
        ServiceContainer::getLogger()->error('Payment gateway keys could not be decrypted', [
            'gateway' => $cardGateway,
            'exception' => $e,
        ]);
    }
}

$recorder = new Recorder();

$reviewWorkflows = ReviewQueueFactory::portalWorkflows();
$request = CurrentRequest::get();
$recid = $request->query->getInt('recid');

// Staff open a patient's portal payment from Portal Activity (recid). It is that
// record's patient's payment, whichever chart is open in the session (or none), so
// the page and the posting use the record's patient. The form carries recid on its
// action, so the save finds the same patient. A recid that isn't a payment record
// (deleted or changed since the dialog opened) is refused rather than falling back
// to the open chart. A portal patient stays on the session patient.
// Only a payment still pending is opened or posted: one the patient has since replaced cannot
// post its old invoice selection, and one already posted cannot be posted twice.
// A staff save holds the patient's posting lock from this check until the request is closed
// below. Two saves of the same payment at once cannot both post it, and the patient cannot
// replace it mid-posting (paylib.php takes the same lock): whoever comes second waits, then sees
// what the first left. The record is read once to find its patient, then again under the lock.
$isSave = $request->request->getString('form_save') !== '';
$isStaffSave = !$isPortal && $isSave;
$postingLock = null;
if (!$isPortal && $recid) {
    $paymentRecord = $reviewWorkflows->payment($recid);
    if ($isStaffSave && $paymentRecord !== null) {
        $postingLock = new PaymentPostingLock();
        $postingLock->acquire($paymentRecord->pid);
        $paymentRecord = $reviewWorkflows->payment($recid);
    }
    if ($paymentRecord === null || $paymentRecord->status !== ReviewStatus::Pending) {
        // Usually a stale row in the review list: another user posted the payment, or the
        // patient replaced it, after the list loaded. Say so rather than failing the page; a save
        // stops here too, before anything is written. The posting lock is released on shutdown.
        echo "<!DOCTYPE html><html><body><p>"
            . xlt('This portal payment has already been posted or was replaced by the patient. Refresh the review list.')
            . "</p></body></html>";
        exit;
    }
    $pid = $paymentRecord->pid;
}
// Otherwise $pid is the session patient, set by globals.php (PHPStan can't see through require_once).
if (!isset($pid)) {
    throw new \RuntimeException('$pid must be set by globals.php before requiring this script');
}
// String form of $pid for the hidden form fields below.
$pidField = (is_int($pid) || is_string($pid)) ? (string) $pid : '';
$adminUser = '';
$portalPatient = '';

$query = "SELECT pao.portal_username as recip_id, Concat_Ws(' ', patient_data.fname, patient_data.lname) as username FROM patient_data " .
    "LEFT JOIN patient_access_onsite pao ON pao.pid = patient_data.pid " .
    "WHERE patient_data.pid = ? AND pao.portal_pwd_status = 1";
$portalPatient = sqlQueryNoLog($query, [$pid]);
if ($session->get('authUserID', '')) {
    $query = "SELECT users.username as recip_id, users.authorized as dash, CONCAT(users.fname,' ',users.lname) as username  " .
        "FROM users WHERE id = ?";
    $adminUser = sqlQueryNoLog($query, [$session->get('authUserID')]);
}

// The payment staff opened (recid), or the patient's own pending payment. A portal patient can
// only open their own.
$sessionPid = is_numeric($pid) ? intval($pid) : 0;

// Sphere's patient script carries its decrypted credentials. It is built before the page so
// credentials that cannot be read are handled as unreadable gateway keys are: logged, with no
// card payment offered, rather than failing the page.
$sphereScript = '';
if ($cardGateway === 'Sphere' && $session->has('patient_portal_onsite_two')) {
    try {
        $sphereScript = (new SpherePayment('patient', $sessionPid))->renderSphereJs();
    } catch (\RuntimeException $e) {
        $gatewayKeysReadable = false;
        ServiceContainer::getLogger()->error('Payment gateway keys could not be decrypted', [
            'gateway' => $cardGateway,
            'exception' => $e,
        ]);
    }
}

// The portal payment request a staff save closes once it is posted. From the chart (no recid)
// it is the patient's pending payment, if any, read again under the patient's posting lock: a
// payment posted or replaced while this save waited is refused before writing to the ledger, and
// none can change until the save finishes. Without a pending payment the save closes nothing.
$postingRequestId = $recid;
if ($isStaffSave && !$recid) {
    $pendingAtSave = $reviewWorkflows->pendingPayment($sessionPid);
    $postingLock = new PaymentPostingLock();
    $postingLock->acquire($sessionPid);
    $pendingUnderLock = $reviewWorkflows->pendingPayment($sessionPid);
    if ($pendingUnderLock?->id !== $pendingAtSave?->id) {
        // Posted or replaced while this save waited. Nothing is written yet; the posting lock is
        // released on shutdown.
        echo "<!DOCTYPE html><html><body><p>"
            . xlt('This portal payment has already been posted or was replaced by the patient. Refresh and try again.')
            . "</p></body></html>";
        exit;
    }
    $postingRequestId = $pendingUnderLock->id ?? 0;
}
if ($isStaffSave && $postingRequestId) {
    $postingRequest = $reviewWorkflows->payment($postingRequestId, $sessionPid);
    $postingBlock = $postingRequest === null
        ? null
        : PortalReviewWorkflows::postingBlock($postingRequest, $reviewWorkflows->paymentCardDetails($postingRequest));
    if ($postingBlock !== null) {
        // Nothing is written; the posting lock is released on shutdown.
        echo "<!DOCTYPE html><html><body><p>" . text($postingBlock->message()) . "</p></body></html>";
        exit;
    }
}

$payment = $recid
    ? $reviewWorkflows->payment($recid, $isPortal ? $sessionPid : null)
    : $reviewWorkflows->pendingPayment($sessionPid);
// When the payment was submitted, shown as "Pending since".
$pendingSince = $payment?->createdAt->format('Y-m-d H:i:s') ?? '';
$ccdata = [];
$invdata = [];
$cardUnreadable = false;
$paymentCharged = $payment !== null && PortalReviewWorkflows::isChargedPayment($payment);
// Why staff cannot post this open payment, if they cannot.
$postingBlock = null;
if ($payment !== null) {
    // Readable only while the payment waits to be posted; deleted once it is.
    $cardDetails = $reviewWorkflows->paymentCardDetails($payment);
    $cardUnreadable = $cardDetails === null;
    if ($payment->status->isOpen()) {
        $postingBlock = PortalReviewWorkflows::postingBlock($payment, $cardDetails);
    }
    $ccdata = $cardDetails ?? [];
    $invoiceValues = $reviewWorkflows->paymentInvoiceValues($payment);
    $invdata = json_decode($invoiceValues, true);
    echo "<script>var jsondata=" . js_escape($invoiceValues) . ";</script>";
}

$now = time();
$today = date('Y-m-d', $now);
$timestamp = date('Y-m-d H:i:s', $now);

$patdata = sqlQuery("SELECT " . "p.fname, p.mname, p.lname, p.postal_code, p.pubpid,p.pid, i.copay " . "FROM patient_data AS p " . "LEFT OUTER JOIN insurance_data AS i ON " . "i.pid = p.pid AND i.type = 'primary' " . "WHERE p.pid = ? ORDER BY i.date DESC LIMIT 1", [$pid
]);

$alertmsg = ''; // anything here pops up in an alert box

// getRealMethod(), not isMethod(): a POST carrying X-HTTP-Method-Override must not skip the check.
if ($request->getRealMethod() === 'POST') {
    CsrfUtils::checkCsrfInput(INPUT_POST, subject: 'portal-payment', dieOnFail: true);
}

$radio_type_of_payment = $request->request->getString('radio_type_of_payment');

// If the Save button was clicked...
if ($isSave) {
    // Pin the payment to the session patient; ignore any body-supplied form_pid.
    $form_pid = $pid;
    $form_method = trim($request->request->getString('form_method'));
    $form_source = trim($request->request->getString('form_source'));
    $patdata = getPatientData($form_pid, 'fname,mname,lname,pubpid');
    $NameNew = $patdata['fname'] . " " . $patdata['lname'] . " " . $patdata['mname'];
    // Set once a payment is written to the ledger; a save that writes none closes nothing.
    $paymentRecorded = false;

    if ($radio_type_of_payment === 'pre_payment') {
        // At most two decimals, as the payment page allows: the amount posted is the amount charged.
        $prepaymentInput = trim($request->request->getString('form_prepayment'));
        $prepayment = preg_match('/^\d+(\.\d{1,2})?$/', $prepaymentInput) === 1
            ? ValidationUtils::parsePositiveAmount($prepaymentInput)
            : null;
        if ($prepayment === null) {
            $alertmsg = xl('Prepayment amount must be a positive number.');
        } else {
            $payment_id = sqlInsert(
                <<<'SQL'
                INSERT INTO ar_session
                SET
                    payer_id = ?,
                    patient_id = ?,
                    user_id = ?,
                    closed = ?,
                    reference = ?,
                    check_date = NOW(),
                    deposit_date = NOW(),
                    pay_total = ?,
                    payment_type = 'patient',
                    description = ?,
                    adjustment_code = 'pre_payment',
                    post_to_date = NOW(),
                    payment_method = ?
                SQL,
                [0, $form_pid, $session->get('authUserID'), 0, $form_source, $prepayment, $NameNew, $form_method]
            );

            frontPayment($form_pid, 0, $form_method, $form_source, $prepayment, 0, $timestamp);// insertion to 'payments' table.
            $paymentRecorded = true;
        }
    }

    // Read form_upay only for an invoice payment: all() throws on a scalar, and a prepayment is already recorded.
    $upay = $radio_type_of_payment === 'pre_payment' ? [] : $request->request->all('form_upay');
    if ($upay !== []) {
        foreach ($upay as $enc => $payment) {
            if (!is_numeric($payment) || (float) $payment <= 0) {
                continue;
            }
            $amount = (float) $payment;

            $zero_enc = $enc;

            //----------------------------------------------------------------------------------------------------
            // Fetching the existing code and modifier
            $ResultSearchNew = sqlStatement(
                "SELECT * FROM billing LEFT JOIN code_types ON billing.code_type=code_types.ct_key " .
                "WHERE code_types.ct_fee=1 AND billing.activity!=0 AND billing.pid =? AND encounter=? ORDER BY billing.code,billing.modifier",
                [$form_pid, $enc]
            );
            if ($RowSearch = sqlFetchArray($ResultSearchNew)) {
                $Codetype = $RowSearch['code_type'];
                $Code = $RowSearch['code'];
                $Modifier = $RowSearch['modifier'] ?? '';
            } else {
                $Codetype = '';
                $Code = '';
                $Modifier = '';
            }

            //----------------------------------------------------------------------------------------------------
            if ($radio_type_of_payment === 'copay') {// copay saving to ar_session and ar_activity tables
                $session_id = sqlInsert(
                    "INSERT INTO ar_session (payer_id,user_id,reference,check_date,deposit_date,pay_total," .
                    " global_amount,payment_type,description,patient_id,payment_method,adjustment_code,post_to_date) " .
                    " VALUES ('0',?,?,now(),now(),?,'','patient','COPAY',?,?,'patient_payment',now())",
                    [$session->get('authUserID'), $form_source, $amount, $form_pid, $form_method]
                );

                $recorder->recordActivity([
                    'patientId' => $form_pid,
                    'encounterId' => $enc,
                    'codeType' => $Codetype,
                    'code' => $Code,
                    'modifier' => $Modifier,
                    'payerType' => '0',
                    'postUser' => $session->get('authUserID'),
                    'sessionId' => $session_id,
                    'payAmount' => $amount,
                    'adjustmentAmount' => '0.0',
                    'memo' => '',
                    'accountCode' => 'PCP',
                ]);

                frontPayment($form_pid, $enc, $form_method, $form_source, $amount, 0, $timestamp);// insertion to 'payments' table.
                $paymentRecorded = true;
            }

            if ($radio_type_of_payment === 'invoice_balance' || $radio_type_of_payment === 'cash') {                // Payment by patient after insurance paid, cash patients similar to do not bill insurance in feesheet.
                if ($radio_type_of_payment === 'cash') {
                    sqlStatement(
                        "update form_encounter set last_level_closed=? where encounter=? and pid=? ",
                        [4, $enc, $form_pid]
                    );
                    sqlStatement(
                        "update billing set billed=? where encounter=? and pid=?",
                        [1, $enc, $form_pid]
                    );
                }

                $adjustment_code = 'patient_payment';
                $payment_id = sqlInsert(
                    "insert into ar_session set " .
                    "payer_id = ?" .
                    ", patient_id = ?" .
                    ", user_id = ?" .
                    ", closed = ?" .
                    ", reference = ?"   .
                    ", check_date =  now() , deposit_date = now() " .
                    ",  pay_total = ?" .
                    ", payment_type = 'patient'" .
                    ", description = ?" .
                    ", adjustment_code = ?" .
                    ", post_to_date = now() " .
                    ", payment_method = ?",
                    [0, $form_pid, $session->get('authUserID'), 0, $form_source, $amount, $NameNew, $adjustment_code, $form_method]
                );

                //--------------------------------------------------------------------------------------------------------------------

                frontPayment($form_pid, $enc, $form_method, $form_source, 0, $amount, $timestamp);// insertion to 'payments' table.

                //--------------------------------------------------------------------------------------------------------------------

                $resMoneyGot = sqlStatement(
                    "SELECT sum(pay_amount) as PatientPay FROM ar_activity where deleted IS NULL AND pid =? and " .
                    "encounter =? and payer_type=0 and account_code='PCP'",
                    [$form_pid, $enc]
                );// new fees screen copay gives account_code='PCP'
                $rowMoneyGot = sqlFetchArray($resMoneyGot);
                $Copay = $rowMoneyGot['PatientPay'];

                //--------------------------------------------------------------------------------------------------------------------

                // Looping the existing code and modifier
                $ResultSearchNew = sqlStatement(
                    "SELECT * FROM billing LEFT JOIN code_types ON billing.code_type=code_types.ct_key WHERE code_types.ct_fee=1 " .
                    "AND billing.activity!=0 AND billing.pid =? AND encounter=? ORDER BY billing.code,billing.modifier",
                    [$form_pid, $enc]
                );
                while ($RowSearch = sqlFetchArray($ResultSearchNew)) {
                    $Codetype = $RowSearch['code_type'];
                    $Code = $RowSearch['code'];
                    $Modifier = $RowSearch['modifier'] ?? '';
                    $Fee = $RowSearch['fee'];

                    $resMoneyGot = sqlStatement(
                        "SELECT sum(pay_amount) as MoneyGot FROM ar_activity where deleted IS NULL AND pid = ? " .
                        "and code_type=? and code=? and modifier=? and encounter =? and !(payer_type=0 and account_code='PCP')",
                        [$form_pid, $Codetype, $Code, $Modifier, $enc]
                    );
                    // new fees screen copay gives account_code='PCP'
                    $rowMoneyGot = sqlFetchArray($resMoneyGot);
                    $MoneyGot = $rowMoneyGot['MoneyGot'];

                    $resMoneyAdjusted = sqlStatement(
                        "SELECT sum(adj_amount) as MoneyAdjusted FROM ar_activity where deleted IS NULL AND " .
                        "pid =? and code_type=? and code=? and modifier=? and encounter =?",
                        [$form_pid, $Codetype, $Code, $Modifier, $enc]
                    );
                    $rowMoneyAdjusted = sqlFetchArray($resMoneyAdjusted);
                    $MoneyAdjusted = $rowMoneyAdjusted['MoneyAdjusted'];

                    $Remainder = $Fee - $Copay - $MoneyGot - $MoneyAdjusted;
                    $Copay = 0;
                    if (round($Remainder, 2) != 0 && $amount != 0) {
                        if ($amount - $Remainder >= 0) {
                            $insert_value = $Remainder;
                            $amount -= $Remainder;
                        } else {
                            $insert_value = $amount;
                            $amount = 0;
                        }

                        $recorder->recordActivity([
                            'patientId' => $form_pid,
                            'encounterId' => $enc,
                            'codeType' => $Codetype,
                            'code' => $Code,
                            'modifier' => $Modifier,
                            'payerType' => 0,
                            'postUser' => $session->get('authUserID'),
                            'sessionId' => $payment_id,
                            'payAmount' => $insert_value,
                            'adjustmentAmount' => '0.0',
                            'memo' => '',
                            'accountCode' => 'PP',
                        ]);
                    }// if
                }// while
                if ($amount != 0) {// if any excess is there.
                    $recorder->recordActivity([
                        'patientId' => $form_pid,
                        'encounterId' => $enc,
                        'codeType' => $Codetype,
                        'code' => $Code,
                        'modifier' => $Modifier,
                        'payerType' => 0,
                        'postUser' => $session->get('authUserID'),
                        'sessionId' => $payment_id,
                        'payAmount' => $amount,
                        'adjustmentAmount' => '0.0',
                        'memo' => '',
                        'accountCode' => 'PP',
                    ]);
                }

                $paymentRecorded = true;
                //--------------------------------------------------------------------------------------------------------------------
            }// invoice_balance
        }// foreach
    }// if ($upay)

    // A payment was recorded; close the portal request staff were posting, and only now, so a
    // posting that failed above, or a save with no amount to post, leaves it pending (with its
    // card details) to post again. With no recid, staff were posting from the chart: close the
    // patient's pending payment locked above, if any.
    if ($paymentRecorded && $alertmsg === '' && !$isPortal && $postingRequestId) {
        $closed = $reviewWorkflows->completePaymentRequest($postingRequestId, $sessionPid, SessionReviewActor::staff($session));
        // Not expected while the lock is held. If it happens, the ledger rows are written but the
        // request is still open (or another one is): say so instead of showing a receipt, so the
        // payment is not posted a second time from the review list.
        if ($closed === null) {
            ServiceContainer::getLogger()->error('Portal payment posted but its review request could not be closed', [
                'request_id' => $postingRequestId,
                'pid' => $sessionPid,
            ]);
            $alertmsg = xl('The payment was recorded, but its portal payment request could not be closed. Check the patient ledger and the review list before posting it again.');
        }
    }
    // Posted and closed, or refused: either way the next save of this payment may go ahead.
    $postingLock?->release();
}// if ($isSave)

// Skip the receipt when the payment was rejected; there is nothing to receipt for.
$isReceipt = $request->query->getString('receipt') !== '';
if ($alertmsg === '' && ($isSave || $isReceipt)) {
    if ($isReceipt) {
        $form_pid = $pid;
        $timestamp = decorateString('....-..-.. ..:..:..', $request->query->getString('time'));
    }

// Get details for what we guess is the primary facility.
    $frow = sqlQuery("SELECT * FROM facility " . "ORDER BY billing_location DESC, accepts_assignment DESC, id LIMIT 1");

// Get the patient's name and chart number.
    $patdata = getPatientData($form_pid, 'fname,mname,lname,pubpid');

// Re-fetch payment info.
    $payrow = sqlQuery("SELECT " . "SUM(amount1) AS amount1, " . "SUM(amount2) AS amount2, " . "MAX(method) AS method, " . "MAX(source) AS source, " . "MAX(dtime) AS dtime, " .
// "MAX(user) AS user " .
        "MAX(user) AS user, " . "MAX(encounter) as encounter " . "FROM payments WHERE " . "pid = ? AND dtime = ?", [$form_pid, $timestamp
    ]);

// get facility from encounter
    $tmprow = sqlQuery("SELECT facility_id FROM form_encounter WHERE encounter = ?", [$payrow['encounter']]);
    $frow = sqlQuery("SELECT * FROM facility " . " WHERE id = ?", [$tmprow['facility_id']
    ]);

// Now proceed with printing the receipt.
    ?>

    <title><?php echo xlt('Receipt for Payment'); ?></title>
    <script src="<?php echo $globalsBag->getString('assets_static_relative'); ?>/jquery/dist/jquery.min.js?v=<?php echo attr_url($globalsBag->getString('v_js_includes')); ?>"></script>
    <script>

        function goHome() {
            window.location.replace("./patient/onsiteactivityviews");
        }

        function notifyPatient() {
            let pid = <?php echo js_escape($pid); ?>;
            let note = $('#pop_receipt').html();
            let formURL = './messaging/handle_note.php';
            let owner = <?php echo js_escape($adminUser['recip_id']); ?>;
            let sn = <?php echo js_escape($adminUser['username']); ?>;
            let rid = <?php echo js_escape($portalPatient['recip_id']); ?>;
            let rn = <?php echo js_escape($portalPatient['username']); ?>;
            $.ajax({
                url: formURL,
                type: "POST",
                data: {
                    'csrf_token_form': <?php echo js_escape(CsrfUtils::collectCsrfToken($session, 'messages-portal')); ?>,
                    'task': 'add',
                    'pid': pid,
                    'inputBody': note,
                    'title': 'Bill/Collect',
                    'recipient_name': rn,
                    'recipient_id': rid,
                    'sender_id': owner,
                    'sender_name': sn
                },
                success: function (data, textStatus, jqXHR) {
                    alert('Receipt sent to patient via Messages.')
                },
                error: function (jqXHR, status, error) {
                    console.log(status + ": " + error);
                }
            });
        }
    </script>
    <?php
    ob_start();
    echo '<htlm><head></head><body style="text-align: center; margin: auto;">';
    ?>
    <div id='pop_receipt' style='display: block'>
        <p>
        <h2><?php echo xlt('Receipt for Payment'); ?></h2>
        <p><?php echo text($frow['name']) ?>
            <br /><?php echo text($frow['street']) ?>
            <br /><?php echo text($frow['city'] . ', ' . $frow['state']) . ' ' . text($frow['postal_code']) ?>
            <br /><?php echo text($frow['phone']) ?>
        <p>
        <div class="text-center" style="margin: auto;">
            <table border='0' cellspacing='8' class="text-center" style="margin: auto;">
                <tr>
                    <td><?php echo xlt('Date'); ?>:</td>
                    <td><?php echo text(oeFormatSDFT(strtotime((string) $payrow['dtime']))) ?></td>
                </tr>
                <tr>
                    <td><?php echo xlt('Patient'); ?>:</td>
                    <td><?php echo text($patdata['fname']) . " " . text($patdata['mname']) . " " . text($patdata['lname']) . " (" . text($patdata['pubpid']) . ")" ?></td>
                </tr>
                <tr>
                    <td><?php echo xlt('Paid Via'); ?>:</td>
                    <td><?php echo generate_display_field(['data_type' => '1', 'list_id' => 'payment_method'], $payrow['method']); ?></td>
                </tr>
                <tr>
                    <td><?php echo xlt('Authorized Id'); ?>:</td>
                    <td><?php echo text($payrow['source']) ?></td>
                </tr>
                <tr>
                    <td><?php echo xlt('Amount for This Visit'); ?>:</td>
                    <td><?php echo text(oeFormatMoney($payrow['amount1'])) ?></td>
                </tr>
                <tr>
                    <td><?php echo xlt('Amount for Past Balance'); ?>:</td>
                    <td><?php echo text(oeFormatMoney($payrow['amount2'])) ?></td>
                </tr>
                <tr>
                    <td><?php echo xlt('Received By'); ?>:</td>
                    <td><?php echo text($payrow['user']) ?></td>
                </tr>
            </table>
        </div>
    </div>
    <button class='btn btn-sm' type='button' onclick='goHome()' id='returnhome'><?php echo xla('Return Home'); ?></button>
    <button class='btn btn-sm' type='button' onclick="notifyPatient()"><?php echo xla('Notify Patient'); ?></button>
    </body></html>
    <?php
    ob_end_flush();
} else {
//
// Here we display the form for data entry.
//
    ?>
    <title><?php echo xlt('Record Payment'); ?></title>
    <style>
        .dehead {
            color: #000000;
            font-weight: bold
        }
        .detail {
            padding: 1px 1px;
            color: #000000;
            font-weight: normal
        }
    </style>
    <script src="<?php echo $globalsBag->getString('assets_static_relative'); ?>/jquery-creditcardvalidator/jquery.creditCardValidator.js?v=<?php echo attr_url($globalsBag->getString('v_js_includes')); ?>"></script>
    <script src="<?php echo $globalsBag->getString('webroot') ?>/library/textformat.js?v=<?php echo $v_js_includes; ?>"></script>
    <script src="<?php echo attr($portalAssetRoot); ?>/portal_payment.js?v=<?php echo attr_url($globalsBag->getString('v_js_includes')); ?>"></script>
    <script>
        var chargeMsg = <?php $amsg = xl('Payment was successfully authorized and your card is charged.') . "\n" .
                xl("You will be notified when your payment is applied for this invoice.") . "\n" .
                xl('Until then you will continue to see payment details here.') . "\n" . xl('Thank You.');
            echo json_encode($amsg);
        ?>;
        var [publicKey, stripeAppVersion] = <?php echo json_encode([$gatewayPublicKey, \OpenEMR\Billing\StripeAppInfoClient::openemrVersion()]); ?>;

        function isPrepaymentAmount(value) {
            return /^\d+(\.\d{1,2})?$/.test(value);
        }

        function calctotal() {
            var flag = 0;
            var f = document.forms["invoiceForm"];
            var total = 0;
            for (var i = 0; i < f.elements.length; ++i) {
                var elem = f.elements[i];
                var ename = elem.name;
                if (ename.indexOf('form_upay[') == 0 || ename.indexOf('form_bpay[') == 0) {
                    if (elem.value.length > 0) {
                        total += Number(elem.value);
                        if (total < 0) flag = 1;
                    }
                }
            }
            if (document.getElementById('radio_type_of_payment4').checked) {
                // A prepayment is not paid against invoice lines; its amount is the total. Only a
                // plain amount (at most two decimals) counts, so the amount charged is exactly
                // the amount posted.
                const prepayment = f.form_prepayment.value.trim();
                total = isPrepaymentAmount(prepayment) ? Number(prepayment) : 0;
            }
            f.form_paytotal.value = Number(total).toFixed(2);
            if (flag) {
                $('#invoiceForm')[0].reset();
                alert(<?php echo xlj('Negative payments not accepted'); ?>)
            }
            return true;
        }

        function validate() {
            var f = document.forms["invoiceForm"];
            ok = -1;
//no checks taken here....
            issue = 'no';
            if (document.getElementById('radio_type_of_payment_self1').checked == false &&
                document.getElementById('radio_type_of_payment1').checked == false
                && document.getElementById('radio_type_of_payment2').checked == false
                && document.getElementById('radio_type_of_payment4').checked == false) {
                alert("<?php // echo addslashes( xl('Please Select Type Of Payment.')) ?>");
                return false;
            }
            if (document.getElementById('radio_type_of_payment_self1').checked == true || document.getElementById('radio_type_of_payment1').checked == true) {
                for (var i = 0; i < f.elements.length; ++i) {
                    var elem = f.elements[i];
                    var ename = elem.name;
                    if (ename.indexOf('form_upay[0') == 0) //Today is this text box.
                    {
                        if (elem.value * 1 > 0) {//A warning message, if the amount is posted with out encounter.
                            if (confirm(<?php echo xlj('Are you sure to post for today?'); ?>)) {
                                ok = 1;
                            }
                            else {
                                elem.focus();
                                return false;
                            }
                        }
                        break;
                    }
                }
            }
            else if (document.getElementsByName('form_paytotal')[0].value <= 0)//total 0
            {
                alert(<?php echo xlj('Invalid Total!'); ?>)
                return false;
            }
            if (ok == -1) {
                if (confirm(<?php echo xlj('Payment Validated: Save?'); ?>)) {
                    return true;
                }
                else {
                    return false;
                }
            }
        }

        $('#paySubmit').click(async function (e) {
            e.preventDefault();e.stopPropagation();
            if (typeof $.fn.validateCreditCard !== 'function') {
                try {
                    await $.getScript(<?php echo js_escape(
                        $globalsBag->getString('assets_static_relative') .
                        '/jquery-creditcardvalidator/jquery.creditCardValidator.js?v=' .
                        rawurlencode($globalsBag->getString('v_js_includes'))
                                      ); ?>);
                } catch (error) {
                    alert(<?php echo xlj('Unable to load credit card validation. Please reload and try again.'); ?>);
                    return;
                }
            }
            $("#mode").val("portal-save");
            let inv_values = JSON.stringify(getFormObj('invoiceForm'));
            let extra_values = JSON.stringify(getFormObj('paymentForm'));
            const params = new URLSearchParams({
                extra_values: extra_values,
                inv_values: inv_values
            });
            let extra = "&" + params;
            let flag = 0
            let liburl = './lib/paylib.php';
            $.ajax({
                type: "POST",
                url: liburl,
                data: $("#invoiceForm").serialize() + extra,
                beforeSend: function (xhr) {
                    if (validateCC() !== true) return false;
                    if ($('#cardCode').val() == "" || $('#cardHolderName').val() == "" || $('#expYear').val() == "" || $('#expMonth').val() == "") {
                        alert(<?php echo xlj('Invalid Credit Card Values: Please correct'); ?>)
                        return false;
                    }
                    if (validate() != true) {
                        flag = 1;
                        alert(<?php echo xlj('Validation error: Fix and resubmit. This popup info is preserved!'); ?>)
                        return false;
                    }
                    $("#openPayModal .close").click()
                },
                error: function (qXHR, textStatus, errorThrow) {
                    console.log("There was an error:" + errorThrow);
                },
                success: function (templateHtml, textStatus, jqXHR) {
                    let msg = <?php $amsg = xl('Payment successfully sent for review and posting to your account.') . "\n" .
                        xl("You will be notified when the payment transaction is confirmed.") . "\n" .
                        xl('Until then you will continue to see payment details here.') . "\n" . xl('Thank You.');
                        echo json_encode($amsg); // backward compatible 5.0.1
                    ?>;
                    alert(msg);
                    window.location.reload(false);
                }
            });
            if (flag) {
                $("#openPayModal .close").click();
            }
        });

        // The card dialog opens from here, not from a data-toggle button: the portal page loads
        // Bootstrap more than once, and each copy would open the dialog even when this check fails.
        $(function () {
            $('#paynowbutton').on('click', function (e) {
                calctotal();
                let total = $("#form_paytotal").val();
                const prepayment = document.getElementById('form_prepayment').value.trim();
                if (document.getElementById('radio_type_of_payment4').checked && prepayment !== '' && !isPrepaymentAmount(prepayment)) {
                    alert(<?php echo xlj("Enter the prepayment as an amount such as 50.00"); ?>);
                    return;
                }
                if (!Number.isFinite(Number(total)) || Number(total) < 1) {
                    alert(<?php echo xlj("Please enter a payment amount"); ?>);
                    return;
                }
                $("#payTotal").text(total);
                $("#paymentAmount").val(total);
                // A gateway that starts its payment from this button (Rainforest) runs only now.
                if (typeof window.portalGatewayPay === 'function') {
                    window.portalGatewayPay.call(this, e);
                }
                $('#openPayModal').modal('show');
            });
        });

        // Posting records the payment and closes the portal payment request in one request
        // (portal_payment.php form_save), so a failed posting leaves the request pending.
        $("#invoiceForm").on('submit', function (e) {
            e.preventDefault();
            if (validate() != true) {
                alert(<?php echo xlj('Validation error: Fix and resubmit.'); ?>);
                return false;
            }
            this.submit();
        });

        function getAuth() {
            let authnum = document.getElementById("check_number").value;
            authnum = prompt(<?php echo xlj('Please enter card confirmation authorization'); ?>, authnum);
            if (authnum != null) {
                document.getElementById("check_number").value = authnum;
            }
        }

        let alert_msg = <?php echo js_escape($alertmsg); ?>;
        if (alert_msg) {
            document.addEventListener('DOMContentLoaded', function () {
                alert(alert_msg);
            });
        }
    </script>

    <body class="skin-blue" onunload='imclosing()' onLoad="cursor_pointer();"
          style="text-align: center; margin: auto;">

    <?php
    // A staff posting carries the payment record, so the save finds the same patient.
    $invoiceAction = $globalsBag->getString('webroot') . '/portal/portal_payment.php';
    if ($recid) {
        $invoiceAction .= '?recid=' . urlencode((string) $recid);
    }
    ?>
    <form id="invoiceForm" method='post' action='<?php echo attr($invoiceAction); ?>'>
        <input type='hidden' name='csrf_token_form' value='<?php echo attr(CsrfUtils::collectCsrfToken($session, 'portal-payment')); ?>'/>
        <input type='hidden' name='form_pid' value='<?php echo attr($pidField) ?>'/>
        <input type='hidden' name='form_save' value='<?php echo xla('Invoice'); ?>'/>
        <table>
            <tr height="10">
                <td colspan="3">&nbsp;</td>
            </tr>
            <tr>
                <td colspan='3' align='center' class='text'>
                    <b><?php echo xlt('Accept Payment for'); ?>&nbsp;:&nbsp;&nbsp;<?php
                    echo text($patdata['fname']) . " " .
                        text($patdata['lname']) . " " .
                        text($patdata['mname']) . " (" .
                        text($patdata['pid']) . ")" ?></b>
                    <?php $NameNew = $patdata['fname'] . " " . $patdata['lname'] . " " . $patdata['mname']; ?>
                </td>
            </tr>
            <tr height="15">
                <td colspan='3'></td>
            </tr>
            <tr>
                <td class='text'>
                    <?php echo xlt('Payment Method'); ?>:
                </td>
                <td colspan='2'><select name="form_method" id="form_method" class="form-control" onChange='CheckVisible("yes")'>
                        <?php
                        $query1112 = "SELECT * FROM list_options where list_id=?  ORDER BY seq, title ";
                        $bres1112 = sqlStatement($query1112, ['payment_method']);
                        while ($brow1112 = sqlFetchArray($bres1112)) {
                            if ($brow1112['option_id'] != 'credit_card' || $brow1112['option_id'] == 'debit' || $brow1112['option_id'] == 'bank_draft') {
                                continue;
                            }
                            echo "<option value='" . attr($brow1112['option_id']) . "'>" .
                                text(xl_list_label($brow1112['title'])) . "</option>";
                        }
                        ?>
                    </select></td>
            </tr>
            <?php if ($session->has('authUserID')) { ?>
                <tr height="5">
                    <td colspan='3'></td>
                </tr>
                <tr>
                    <td class='text'>
                        <?php echo xlt('Authorized'); ?>:
                    </td>
                    <td colspan='2'>
                        <?php if ($ccdata['authCode'] && empty($payrow['source'])) {
                            $payrow['source'] = $ccdata['authCode'] . " : " . $ccdata['transId'];
                        }
                        ?>
                        <input class="form-control form-control-sm" id='check_number' name='form_source' style='' value='<?php echo attr($payrow['source']) ?>' />
                    </td>
                </tr>
            <?php } ?>
                <?php if ($session->has('authUserID')) {
                        $hide = '';
                        echo '<tr height="5"><td colspan="3"></td></tr><tr">';
                } else {
                    $hide = 'hidden';
                    echo '<tr class="hidden">';
                }
                ?>
                <td class='text' valign="middle">
                    <?php echo xlt('Patient Coverage'); ?>:
                </td>
                <td class='text' colspan="2">
                    <input type="radio" name="radio_type_of_coverage" id="radio_type_of_coverage1"
                           value="self" onClick="make_visible_radio();make_self();calctotal();"/>
                    <?php echo xlt('Self'); ?>
                    <input type="radio" name="radio_type_of_coverage" id="radio_type_of_coverag2" value="insurance"
                           checked="checked"
                           onClick="make_hide_radio();make_insurance();calctotal();"/>
                    <?php echo xlt('Insurance'); ?>
                </td>
            </tr>
            <tr height="5">
                <td colspan='3'></td>
            </tr>
            <tr id="tr_radio1" style="display: none">
                <!-- For radio Insurance -->
                <td class='text' valign="top">
                    <?php echo xlt('Payment against'); ?>:
                </td>
                <td class='text' colspan="2">
                    <input type="radio" name="radio_type_of_payment" id="radio_type_of_payment_self1"
                           value="cash" onClick="make_visible_row();make_it_hide_enc_pay();cursor_pointer();calctotal();"/>
                    <?php echo xlt('Encounter Payment'); ?>
                </td>
            </tr>
            <tr id="tr_radio2">
                <!-- For radio self -->
                <td class='text' valign="top"><?php echo xlt('Payment against'); ?>:</td>
                <td class='text' colspan="2">
                    <input type="radio" name="radio_type_of_payment" id="radio_type_of_payment1" class="<?php echo $hide ?: ''; ?>"
                           value="copay" onClick="make_visible_row();cursor_pointer();calctotal();"/><?php echo !$hide ? xlt('Co Pay') : ''; ?>
                    <input type="radio" name="radio_type_of_payment" id="radio_type_of_payment2" checked="checked"
                           value="invoice_balance" onClick="make_visible_row();calctotal();"/><?php echo xlt('Invoice Balance'); ?>
                    <?php if ($globalsBag->getString('payment_gateway') === 'Rainforest' && !$session->has('authUserID')) {
                        // A patient paying through Rainforest, which charges against invoice
                        // encounters, cannot prepay; staff still can. The radio stays (disabled)
                        // for the scripts that look it up.
                        ?>
                        <input type="radio" name="radio_type_of_payment" id="radio_type_of_payment4" value="pre_payment" class="d-none" disabled />
                    <?php } else { ?>
                    <input type="radio" name="radio_type_of_payment" id="radio_type_of_payment4" value="pre_payment"
                           onClick="make_hide_row();calctotal();"/><?php echo xlt('Pre Pay'); ?>
                    <?php } ?>
                </td>
            </tr>
            <tr height="15">
                <td colspan='3'></td>
            </tr>
        </table>
        <table width="20%" border="0" cellspacing="0" cellpadding="0" id="table_display_prepayment" style="margin-bottom: 10px; display: none">
            <tr>
                <td class='detail'><?php echo xlt('Pre Payment'); ?></td>
                <td><input class="form-control" type='text' id='form_prepayment' name='form_prepayment' oninput="calctotal()" /></td>
            </tr>
        </table>
        <table id="table_display" style="background: #eee;" class="table table-sm table-striped table-bordered w-100">
            <thead>
            </thead>
            <tbody>
            <tr bgcolor="#cccccc" id="tr_head">
                <td class="dehead" width="60">
                    <?php echo xlt('DOS') ?>
                </td>
                <td class="dehead" width="120">
                    <?php echo xlt('Visit Reason') ?>
                </td>
                <td class="dehead" align="center" width="70" id="td_head_total_charge">
                    <?php echo xlt('Total Charge') ?>
                </td>
                <td class="dehead" align="center" width="70" id="td_head_rep_doc" style='display: none'>
                    <?php echo xlt('Report/ Form') ?>
                </td>
                <td class="dehead" align="center" width="200" id="td_head_description" style='display: none'>
                    <?php echo xlt('Description') ?>
                </td>
                <td class="dehead" align="center" width="70" id="td_head_insurance_payment">
                    <?php echo xlt('Insurance Payment') ?>
                </td>
                <td class="dehead" align="center" width="70" id="td_head_patient_payment">
                    <?php echo xlt('Patient Payment') ?>
                </td>
                <td class="dehead" align="center" width="55" id="td_head_patient_co_pay">
                    <?php echo xlt('Co Pay Paid') ?>
                </td>
                <td class="dehead" align="center" width="55" id="td_head_co_pay">
                    <?php echo xlt('Required Co Pay') ?>
                </td>
                <td class="dehead" align="center" width="70" id="td_head_insurance_balance">
                    <?php echo xlt('Insurance Balance') ?>
                </td>
                <td class="dehead" align="center" width="70" id="td_head_patient_balance">
                    <?php echo xlt('Patient Balance') ?>
                </td>
                <td class="dehead" align="center" width="50">
                    <?php echo xlt('Paying') ?>
                </td>
            </tr>
            <?php
            $encs = [];
            // Get the unbilled service charges and payments by encounter for this patient.
            //
            $query = "SELECT fe.encounter, fe.reason, b.code_type, b.code, b.modifier, b.fee, " .
                "LEFT(fe.date, 10) AS encdate ,fe.last_level_closed " . "FROM  form_encounter AS fe left join billing AS b  on " .
                "b.pid = ? AND b.activity = 1  AND " . "b.code_type != 'TAX' AND b.fee != 0 " . "AND fe.pid = b.pid AND fe.encounter = b.encounter " .
                "where fe.pid = ? " . "ORDER BY b.encounter";
            $bres = sqlStatement($query, [$pid, $pid]);
            //
            while ($brow = sqlFetchArray($bres)) {
                $key = (int)$brow['encounter'];
                if (empty($encs[$key])) {
                    $encs[$key] = [
                        'encounter' => $brow['encounter'],
                        'date' => $brow['encdate'],
                        'last_level_closed' => $brow['last_level_closed'],
                        'charges' => 0,
                        'payments' => 0,
                        'reason' => $brow['reason'],
                        'code_type' => $brow['code_type'],
                        'code' => $brow['code'],
                    ];
                }

                if ($brow['code_type'] !== 'COPAY') {
                    $encs[$key]['charges'] += $brow['fee'];
                    // Add taxes.
                    $sql_array = [];
                    $query = "SELECT taxrates FROM codes WHERE " . "code_type = ? AND " . "code = ? AND ";
                    array_push($sql_array, $code_types[$brow['code_type']]['id'] ?? '', $brow['code'] ?? '');
                    if ($brow['modifier'] ?? '') {
                        $query .= "modifier = ?";
                        $sql_array[] = $brow['modifier'] ?? '';
                    } else {
                        $query .= "(modifier IS NULL OR modifier = '')";
                    }

                    $query .= " LIMIT 1";
                    $trow = sqlQuery($query, $sql_array);
                    $encs[$key]['charges'] += calcTaxes($trow, $brow['fee']);
                }
            }

            // Do the same for unbilled product sales.
            //
            $query = "SELECT fe.encounter, fe.reason, s.drug_id, s.fee, " .
                "LEFT(fe.date, 10) AS encdate,fe.last_level_closed " .
                "FROM form_encounter AS fe left join drug_sales AS s " .
                "on s.pid = ? AND s.fee != 0 " .
                "AND fe.pid = s.pid AND fe.encounter = s.encounter " .
                "where fe.pid = ? " . "ORDER BY s.encounter";

            $dres = sqlStatement($query, [$pid, $pid]);
            //
            while ($drow = sqlFetchArray($dres)) {
                $key = (int)$drow['encounter'];
                if (empty($encs[$key])) {
                    $encs[$key] = [
                        'encounter' => $drow['encounter'], 'date' => $drow['encdate'],
                        'last_level_closed' => $drow['last_level_closed'],
                        'charges' => 0, 'payments' => 0
                    ];
                }

                $encs[$key]['charges'] += $drow['fee'];
                // Add taxes.
                $trow = sqlQuery(
                    "SELECT taxrates FROM drug_templates WHERE drug_id = ? " .
                    "ORDER BY selector LIMIT 1",
                    [$drow['drug_id']]
                );
                $encs[$key]['charges'] += calcTaxes($trow, $drow['fee']);
            }

            ksort($encs, SORT_NUMERIC);

            // Don't use $encs key as index, it's an identifier not a sequential
            // value
            $idx = 0;
            $sum_charges = 0;
            $sum_ptpaid = 0;
            $sum_inspaid = 0;
            $sum_duept = 0;
            $sum_copay = 0;
            $sum_patcopay = 0;
            $sum_balance = 0;
            foreach ($encs as $value) {
                $idx++;
                $enc = $value['encounter'];
                $reason = $value['reason'];
                $dispdate = $value['date'];

                $inscopay = BillingUtilities::getCopay($pid, $dispdate);
                $patcopay = BillingUtilities::getPatientCopay($pid, $enc);
                // Insurance Payment
                //
                $drow = sqlQuery(
                    "SELECT  SUM(pay_amount) AS payments, " .
                    "SUM(adj_amount) AS adjustments FROM ar_activity WHERE " .
                    "deleted IS NULL AND pid = ? and encounter = ? AND " .
                    "payer_type != 0 AND account_code != 'PCP'",
                    [$pid, $enc]
                );
                $dpayment = $drow['payments'];
                $dadjustment = $drow['adjustments'];
                // Patient Payment
                //
                $drow = sqlQuery(
                    "SELECT  SUM(pay_amount) AS payments, SUM(adj_amount) AS adjustments " .
                    "FROM ar_activity WHERE deleted IS NULL AND pid = ? and encounter = ? and " .
                    "payer_type = 0 and account_code != 'PCP'",
                    [$pid, $enc]
                );
                $dpayment_pat = $drow['payments'];

                // NumberOfInsurance
                //
                $ResultNumberOfInsurance = sqlStatement(
                    "SELECT COUNT( DISTINCT TYPE ) NumberOfInsurance FROM insurance_data where pid = ? and provider>0 ",
                    [$pid]
                );
                $RowNumberOfInsurance = sqlFetchArray($ResultNumberOfInsurance);
                $NumberOfInsurance = $RowNumberOfInsurance['NumberOfInsurance'] * 1;
                $duept = 0;
                if ((($NumberOfInsurance == 0 || $value['last_level_closed'] == 4 || $NumberOfInsurance == $value['last_level_closed']))) { // Patient balance
                    $brow = sqlQuery("SELECT SUM(fee) AS amount FROM billing WHERE " . "pid = ? and encounter = ? AND activity = 1", [$pid, $enc
                    ]);
                    $srow = sqlQuery("SELECT SUM(fee) AS amount FROM drug_sales WHERE " . "pid = ? and encounter = ? ", [$pid, $enc
                    ]);
                    $drow = sqlQuery(
                        "SELECT SUM(pay_amount) AS payments, SUM(adj_amount) AS adjustments " .
                        "FROM ar_activity WHERE deleted IS NULL AND pid = ? and encounter = ? ",
                        [$pid, $enc]
                    );
                    $duept = $brow['amount'] + $srow['amount'] - $drow['payments'] - $drow['adjustments'];
                }

                $balance = 0;
                if ($duept == 0) {
                    $balance = $value['charges'] - (float)$dpayment_pat - $dpayment - $dadjustment;
                }

                // Update running totals before rendering the table row
                $sum_charges += $value['charges'];
                $sum_ptpaid += -1 * (float)$dpayment_pat;
                $sum_inspaid += (float)($dpayment + $dadjustment);
                $sum_duept += (float)$duept;
                $sum_patcopay += (float)$patcopay;
                $sum_copay += (float)$inscopay;
                $sum_balance += $balance;
                ?>
<tr id="tr_<?=attr((string)$idx)?>">
    <td class="detail"><?=text(oeFormatShortDate($dispdate))?></td>
    <td class="detail" id="<?=attr($dispdate)?>" align='left'><?=text($enc)?>: <?=text($reason)?></td>
    <td class="detail" align="center" id="td_charges_<?=attr((string)$idx)?>"><?=text(FormatMoney::getBucks($value['charges']))?></td>
    <td class="detail" align="center" id="td_inspaid_<?=attr((string)$idx)?>"><?=text(FormatMoney::getBucks(($dpayment + $dadjustment) * -1))?></td>
    <td class="detail" align="center" id="td_ptpaid_<?=attr((string)$idx)?>"><?=text(FormatMoney::getBucks($dpayment_pat * -1))?></td>
    <td class="detail" align="center" id="td_patient_copay_<?=attr((string)$idx)?>"><?=text(FormatMoney::getBucks($patcopay))?></td>
    <td class="detail" align="center" id="td_copay_<?=attr((string)$idx)?>"><?=text(FormatMoney::getBucks($inscopay))?></td>
    <td class="detail" align="center" id="balance_<?=attr((string)$idx)?>"><?=text(FormatMoney::getBucks($balance))?></td>
    <td class="detail" align="center" id="duept_<?=attr((string)$idx)?>"><?=text(FormatMoney::getBucks($duept))?></td>
    <td class="detail" align="center">
        <input
            class="form-control amount_field"
            data-encounter-id="<?=attr($enc)?>"
            data-code="<?=attr($value['code'])?>"
            data-code-type="<?=attr($value['code_type'])?>"
            name="form_upay[<?=attr($enc)?>]"
            id="paying_<?=attr((string)$idx)?>"
            value=""
            onchange="coloring();calctotal()"
            autocomplete="off"
            onkeyup="calctotal()"
        />
    </td>
</tr>
                <?php
            } // end foreach($encs)

            // Continue with display of the data entry form.
            ?>
            <tr>
                <td class="dehead" align="center"><?php echo xlt('Total'); ?></td>
                <td class="dehead" id='td_total_1' align="center"></td>
                <td class="dehead" id='td_total_2' align="center"><?php echo text(FormatMoney::getBucks($sum_charges)) ?></td>
                <td class="dehead" id='td_total_3' align="center"><?php echo text(FormatMoney::getBucks($sum_inspaid)) ?></td>
                <td class="dehead" id='td_total_4' align="center"><?php echo text(FormatMoney::getBucks($sum_ptpaid)) ?></td>
                <td class="dehead" id='td_total_5' align="center"><?php echo text(FormatMoney::getBucks($sum_patcopay)) ?></td>
                <td class="dehead" id='td_total_6' align="center"><?php echo text(FormatMoney::getBucks($sum_copay)) ?></td>
                <td class="dehead" id='td_total_7' align="center"><?php echo text(FormatMoney::getBucks($sum_balance)) ?></td>
                <td class="dehead" id='td_total_8' align="center"><?php echo text(FormatMoney::getBucks($sum_duept)) ?></td>
                <td class="dehead" align="center">
                    <input class="form-control" name='form_paytotal' id='form_paytotal' value='' style='color: #3b9204;' readonly />
                </td>
            </tr>
        </table>
        <?php
        if (isset($ccdata["cardHolderName"])) {
            echo '<div class="col-5"><div class="card panel-default height">';
            if (!$session->has('authUserID')) {
                echo '<div class="card-heading">' . xlt("Payment Information") .
                    '<span style="color: #cc0000"><em> ' . xlt("Pending Auth since") . ': </em>' . text($pendingSince) . '</span></div>';
            } else {
                echo '<div class="card-heading">' . xlt("Audit Payment") .
                    '<span style="color: #cc0000"><em> ' . xlt("Pending since") . ': </em>' . text($pendingSince) . '</span>' .
                    ' <button type="button" class="btn btn-warning btn-sm" onclick="getAuth()">' . xlt("Authorize") . '</button></div>';
            }
        } else {
            echo '<div style="display:none" class="col-6"><div class="card panel-default height">' .
                '<div class="card-heading">' . xlt("Payment Information") . ' </div>';
        }
        ?>
        <div class="card-body">
            <span class="font-weight-bold"><?php echo xlt('Card Name'); ?>: </span><span id="cn"><?php echo text($ccdata["cc_type"] ?? '') ?></span><br />
            <span class="font-weight-bold"><?php echo xlt('Name on Card'); ?>: </span><span id="nc"><?php echo text($ccdata["cardHolderName"] ?? '') ?></span>
            <span class="font-weight-bold"><?php echo xlt('Card Holder Zip'); ?>: </span><span id="czip"><?php echo text($ccdata["zip"] ?? '') ?></span><br />
            <span class="font-weight-bold"><?php echo xlt('Card Number'); ?>: </span><span id="ccn">
        <?php
        if ($session->has('authUserID') || isset($ccdata["transId"])) {
            echo text($ccdata["cardNumber"]) . "</span><br />";
        } elseif (strlen($ccdata["cardNumber"] ?? '') > 4) {
            echo "**********  " . text(substr((string) $ccdata["cardNumber"], -4)) . "</span><br />";
        }
        ?>
        <?php
        if (!isset($ccdata["transId"])) { ?>
                <span class="font-weight-bold"><?php echo xlt('Exp Date'); ?>:  </span><span id="ed"><?php echo text($ccdata["month"] ?? '') . "/" . text($ccdata["year"] ?? '') ?></span>
                <span class="font-weight-bold"><?php echo xlt('CVV'); ?>:  </span><span id="cvvpin"><?php echo text($ccdata["cardCode"] ?? '') ?></span><br />
        <?php } else { ?>
                <span class="font-weight-bold"><?php echo xlt('Transaction Id'); ?>:  </span><span id="ed"><?php echo text($ccdata["transId"]) . "/" . text($ccdata["year"] ?? '') ?></span>
                <span class="font-weight-bold"><?php echo xlt('Authorization'); ?>:  </span><span id="cvvpin"><?php echo text($ccdata["authCode"] ?? '') ?></span><br />
        <?php } ?>
        <span class="font-weight-bold"><?php echo xlt('Charge Total'); ?>:  </span><span id="ct"><?php echo text($invdata["form_paytotal"] ?? '') ?></span><br />
        <?php
        // Staff only: what the gateway's callback reported, which OpenEMR has not confirmed with it.
        $amountMismatch = ($ccdata[PortalPaymentAmount::MISMATCH] ?? false) === true;
        $amountUnverified = ($ccdata[PortalPaymentAmount::UNVERIFIED] ?? false) === true;
        if ($session->has('authUserID') && ($amountMismatch || $amountUnverified)) { ?>
            <span class="font-weight-bold"><?php echo xlt('Amount Reported by Gateway'); ?>:  </span><span id="ca"><?php echo text(is_string($ccdata['amount'] ?? null) ? $ccdata['amount'] : '') ?></span><br />
            <?php if ($amountMismatch) { ?>
            <div class="alert alert-warning"><?php echo xlt('The amount the gateway reported does not match this invoice selection, or could not be checked. Check the transaction at the gateway and correct the amounts before posting.'); ?></div>
            <?php } else { ?>
            <div class="alert alert-info"><?php echo xlt('The gateway does not confirm this amount to OpenEMR. Check the transaction amount at the gateway before posting.'); ?></div>
            <?php } ?>
        <?php } ?>
        </div>
        </div>
        </div>
        <div>
        <?php
        if (!$session->has('authUserID')) {
            // A charged payment stays locked even when its card details cannot be read: paying
            // again would charge the card a second time.
            // No new payment while one is pending with card details, or while any open payment was
            // already charged (paying again would charge the card a second time).
            // A pending payment staff cannot post (its card details are missing or incomplete) is
            // not locked: paying again replaces it.
            if ((!isset($ccdata["cardHolderName"]) || $postingBlock !== null) && !$reviewWorkflows->hasOpenChargedPayment($sessionPid)) {
                if (!$gatewayKeysReadable) {
                    echo '<div class="alert alert-warning">' . xlt('Card payments are not available right now. Please contact the clinic.') . '</div>';
                } elseif ($globalsBag->get('payment_gateway') === 'Sphere') {
                    echo SpherePayment::renderSphereHtml('patient');
                } else {
                    echo '<button type="button" id="paynowbutton" class="btn btn-primary">' . xlt("Pay Invoice") . '</button>';
                }
            } else {
                echo '<h4><span class="bg-danger">' . xlt("Locked Payment Pending") . '</span></h4>';
            }
        } else {
            if ($postingBlock !== null) {
                echo '<div class="alert alert-warning">' . text($postingBlock->message()) . '</div>';
            } else {
                if ($cardUnreadable && $paymentCharged) {
                    echo '<div class="alert alert-warning">' . xlt('The card details of this payment could not be read. The card was charged by the payment gateway: check the transaction there before posting.') . '</div>';
                }
                echo "<button type='submit' class='btn btn-success' form='invoiceForm'>" . xlt('Post Payment') . "</button>";
            }
        }
        ?>
        </div>
        <input type="hidden" name="hidden_patient_code" id="hidden_patient_code" value="<?php echo attr($pidField); ?>"/>
        <input type='hidden' name='mode' id='mode' value=''/>
    </form>

    <script>
        if (typeof jsondata !== 'undefined') {
            formRepopulate(jsondata);
        }
        if (document.getElementById('radio_type_of_payment4').checked) {
            make_hide_row();
        }
        calctotal();
    </script>
    <!-- credit payment modal -->
    <div id="openPayModal" class="modal fade" role="dialog">
        <div class="modal-dialog">
            <div class="modal-content">
                <div class="modal-header">
                    <h4><?php echo xlt('Submit Payment for Authorization'); ?></h4>
                    <!--<button type="button" class="close" data-dismiss="modal">&times;</button>-->
                </div>
                <div class="modal-body">
                    <?php if (!in_array($globalsBag->get('payment_gateway'), ['Stripe', 'Sphere', 'Rainforest'], true)) { ?>
                    <form id='paymentForm' method='post' action='<?php echo $globalsBag->getString("webroot") ?>/portal/lib/paylib.php'>
                        <input type='hidden' name='csrf_token_form' value='<?php echo attr(CsrfUtils::collectCsrfToken($session, 'portal-payment')); ?>'/>
                        <input type='hidden' name='form_pid' value='<?php echo attr($pidField) ?>'/>
                        <fieldset>
                            <div class="form-group">
                                <label label-default="label-default"
                                       class="control-label"><?php echo xlt('Name on Card'); ?></label>
                                <div class="controls">
                                    <?php /** @phpstan-ignore-next-line */ ?>
                                    <input name="cardHolderName" id="cardHolderName" type="text" class="form-control" pattern="\w+ \w+.*" title="<?php echo xla('Fill your first and last name'); ?>" value="<?php echo attr($patdata['fname'] ?? '') . ' ' . attr($patdata['lname'] ?? '') ?>" />
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="control-label"><?php echo xlt('Card Number'); ?></label>
                                <div class="controls">
                                    <div class="row">
                                        <div class="col-sm-12">
                                            <input name="cardNumber" id="cardNumber" type="text" class="form-control inline col-sm-4" autocomplete="off" maxlength="19" pattern="\d" onchange="validateCC()" title="<?php echo xla('Card Number'); ?>" value="" />&nbsp;&nbsp;
                                            <h4 name="cardtype" id="cardtype" style="display: inline-block; color:#cc0000;"><?php echo xlt('Validating') ?></h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="form-group">
                                <label label-default="label-default"><?php echo xlt('Card Expiry Date and Card Holders Zip'); ?></label>
                                <div class="controls">
                                    <div class="row">
                                        <div class="col-md-4">
                                            <select name="month" id="expMonth" class="form-control">
                                                <option value=""><?php echo xlt('Select Month'); ?></option>
                                                <?=$twig->render('forms/month_dropdown.html.twig')?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <select name="year" id="expYear" class="form-control">
                                                <option value=""><?php echo xlt('Select Year'); ?></option>
                                                <?=$twig->render('forms/exp_year_dropdown.html.twig')?>
                                            </select>
                                        </div>
                                        <div class="col-md-4">
                                            <input name="zip" id="cczip" type="text" class="form-control" pattern="\d" title="<?php echo xla('Enter Your Zip'); ?>" placeholder="<?php echo xla('Card Holder Zip'); ?>" value="<?php echo attr($patdata['postal_code']) ?>"/>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <div class="form-group">
                                <label label-default="label-default" class="control-label"><?php echo xlt('Card CVV'); ?></label>
                                <div class="controls">
                                    <div class="row">
                                        <div class="col-md-3">
                                            <input name="cardCode" id="cardCode" type="text" class="form-control" autocomplete="off" maxlength="4" onfocus="validateCC()" title="<?php echo xla('Three or four digits at back of your card'); ?>" value="" />
                                        </div>
                                        <div class="col-md-3">
                                            <img src='<?php echo attr($portalAssetRoot); ?>/images/img_cvc.png' style='height: 40px; width: auto' />
                                        </div>
                                        <div class="col-md-6">
                                            <h4 style="display: inline-block;"><?php echo xlt('Payment Amount'); ?>:&nbsp;
                                                <span class="font-weight-bold"><span id="payTotal"></span></span></h4>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <input type='hidden' name='pid' id='pid' value='<?php echo attr($pidField) ?>'/>
                            <input type='hidden' name='mode' id='mode' value=''/>
                            <input type='hidden' name='cc_type' id='cc_type' value=''/>
                            <input type='hidden' name='payment' id='paymentAmount' value=''/>
                            <input type='hidden' name='invValues' id='invValues' value=''/>
                            <input type="hidden" name="dataValue" id="dataValue" />
                            <input type="hidden" name="dataDescriptor" id="dataDescriptor" />
                        </fieldset>
                    </form>
                    <?php } else { // stripe/sphere/rainforest ?>
                        <form method="post" name="payment-form" id="payment-form">
                            <input type='hidden' name='csrf_token_form' value='<?php echo attr(CsrfUtils::collectCsrfToken($session, 'portal-payment')); ?>'/>
                            <input type='hidden' name='form_pid' value='<?php echo attr($pidField) ?>'/>
                            <fieldset>
                                <div class="form-group">
                                    <label label-default="label-default"><?php echo xlt('Name on Card'); ?></label>
                                    <div class="controls">
                                        <?php /** @phpstan-ignore-next-line */ ?>
                                        <input name="cardHolderName" id="cardHolderName" type="text" class="form-control" pattern="\w+ \w+.*" title="<?php echo xla('Fill your first and last name'); ?>" value="<?php echo attr($patdata['fname'] ?? '') . ' ' . attr($patdata['lname'] ?? '') ?>" />
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label for="card-element"><?php echo xlt('Credit or Debit Card') ?></label>
                                    <div class="form-group" id="card-element"></div>
                                    <div id="card-errors" role="alert"></div>
                                </div>
                                <div class="col-md-6">
                                    <h4 style="display: inline-block;"><?php echo xlt('Payment Amount'); ?>:&nbsp;
                                        <strong><span id="payTotal"></span></strong></h4>
                                </div>
                                <input type='hidden' name='mode' id='mode' value=''/>
                                <input type='hidden' name='cc_type' id='cc_type' value=''/>
                                <input type='hidden' name='payment' id='paymentAmount' value=''/>
                                <input type='hidden' name='invValues' id='invValues' value=''/>
                            </fieldset>
                        </form>
                    <?php } ?>
                </div>
                <!-- Body  -->
                <div class="modal-footer">
                    <div class="button-group">
                        <button type="button" class="btn btn-secondary" data-dismiss="modal"><?php echo xlt('Cancel'); ?></button>
                        <?php
                        if ($globalsBag->get('payment_gateway') === 'InHouse') { ?>
                            <button id="paySubmit" class="btn btn-primary"><?php echo xlt('Send Payment'); ?></button>
                        <?php } elseif ($globalsBag->get('payment_gateway') === 'AuthorizeNet') { ?>
                            <button id="payAurhorizeNet" class="btn btn-primary"
                                    onclick="sendPaymentDataToAnet(event)"><?php echo xlt('Pay Now'); ?></button>
                        <?php }
                        if ($globalsBag->get('payment_gateway') === 'Stripe') { ?>
                            <button id="stripeSubmit" class="btn btn-primary"><?php echo xlt('Pay Now'); ?></button>
                                                <?php } ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
    <script>
        var ccerr = <?php echo xlj('Invalid Credit Card Number'); ?>;

        // In House CC number Validation
        /*$('#cardNumber').validateCreditCard(function (result) {
            var r = (result.card_type === null ? '' : result.card_type.name.toUpperCase())
            var v = (result.valid === true ? ' Valid Number' : ' Validating')
            if (result.valid === true) {
                document.getElementById("cardtype").style.color = "#00aa00";
            } else {
                document.getElementById("cardtype").style.color = "#aa0000";
            }
            $('#cardtype').text(r + v);
        });*/

        // In House CC Validation
        function validateCC() {
            if (typeof $.fn.validateCreditCard !== 'function') {
                return false;
            }
            var result = $('#cardNumber').validateCreditCard();
            var r = (result.card_type == null ? '' : result.card_type.name.toUpperCase())
            var v = (result.valid == true ? ' Valid Card Number' : ' Invalid Card Number')
            if (result.valid === true) {
                document.getElementById("cardtype").style.color = "#00aa00";
            } else {
                document.getElementById("cardtype").style.color = "#aa0000";
            }
            $('#cardtype').text(r + v);
            $('#cc_type').val(r);
            if (!result.valid) {
                alert(ccerr);
                return false;
            }
            else {
                return true;
            }
        }
    </script>

    <?php if ($globalsBag->get('payment_gateway') === 'AuthorizeNet' && $gatewayKeysReadable && $session->has('patient_portal_onsite_two')) {
        // Include Authorize.Net dependency to tokenize card.
        // Will return a token to use for payment request keeping
        // credit info off the server.
        //
        // Important: gateway_api_key is NOT a sensitive value when used with Authorize.net (not true for other gateways!)
        ?>
        <script>
            var apiLoginID = <?php echo json_encode($gatewayApiKey); ?>;
        </script>
        <script src="<?php echo attr($portalAssetRoot); ?>/portal_payment.authorizenet.js?v=<?php echo attr_url($globalsBag->getString('v_js_includes')); ?>"></script>
    <?php }  // end authorize.net ?>

    <?php if ($globalsBag->get('payment_gateway') === 'Stripe' && $gatewayKeysReadable && $session->has('patient_portal_onsite_two')) { // Begin Include Stripe ?>
        <script src="<?php echo attr($portalAssetRoot); ?>/portal_payment.stripe.js?v=<?php echo attr_url($globalsBag->getString('v_js_includes')); ?>"></script>
    <?php } ?>

    <?php
    if ($globalsBag->get('payment_gateway') === 'Sphere' && $session->has('patient_portal_onsite_two')) {
        echo $sphereScript;
    }
    if ($globalsBag->get('payment_gateway') === 'Rainforest' && $session->has('patient_portal_onsite_two')) {
        if ($globalsBag->getBoolean('gateway_mode_production')) {
            echo '<script type="module" src="https://static.rainforestpay.com/payment.js"></script>';
        } else {
            echo '<script type="module" src="https://static.rainforestpay.com/sandbox.payment.js"></script>';
        }
        echo '<script type="text/javascript">';
        echo $twig->render('payments/rainforest.js', [
            'csrf' => CsrfUtils::collectCsrfToken($session, 'rainforest'),
            'endpoint' => 'portal_payment.rainforest.php',
        ]);
        // Rainforest starts its payment from the Pay Invoice button. Hand that to the button's
        // own handler, so it runs only after the amount is checked.
        echo "\n(function () { const button = document.getElementById('paynowbutton'); if (button) { window.portalGatewayPay = button.onclick; button.onclick = null; } })();\n";
        echo '</script>';
    }
    ?>

    </body>
    <?php } // end else display ?>
