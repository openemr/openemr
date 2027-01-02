<?php

/**
 * Front payment gui.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Stephen Waite <stephen.waite@open-emr.org>
 * @author    Meghana Chowdary Ainampudi <33152427+ameghana@users.noreply.github.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2006-2020 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2017-2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2024 Stephen Waite <stephen.waite@open-emr.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");
$srcdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir();
$session = \OpenEMR\Common\Session\SessionWrapperFactory::getInstance()->getActiveSession();
$encounter = $session->get('encounter', 0);
$pid = $session->get('pid', 0);
require_once($srcdir . "/options.inc.php");
require_once($srcdir . "/encounter_events.inc.php");

use Composer\Pcre\Preg;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\CodeTypes\CodeTypeRegistry;
use OpenEMR\Common\Crypto\CryptoGen;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Common\Utils\FormatMoney;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\Header;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Billing\Payments\PostFrontPayment;
use OpenEMR\OeUI\OemrUI;
use OpenEMR\PaymentProcessing\PaymentPagePatients;
use OpenEMR\PaymentProcessing\Recorder;
use OpenEMR\PaymentProcessing\Sphere\SpherePayment;
use OpenEMR\Services\FacilityService;
use Symfony\Component\HttpFoundation\Response;


$globalsBag = OEGlobalsBag::getInstance();
$twig = ServiceContainer::getTwig();
$code_types = CodeTypeRegistry::codeTypes();

if (!empty($_REQUEST['receipt']) && empty($_POST['form_save'])) {
    if (!AclMain::aclCheckCore('acct', 'bill') && !AclMain::aclCheckCore('acct', 'rep_a') && !AclMain::aclCheckCore('patients', 'rx')) {
        AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill or acct/rep_a or patients/rx: Receipt for Payment", xl("Receipt for Payment"));
    }
} else {
    if (!AclMain::aclCheckCore('acct', 'bill', '', 'write')) {
        $pageTitle = !empty($_POST['form_save']) ? xl("Receipt for Payment") : xl("Record Payment");
        AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill/write: " . $pageTitle, $pageTitle);
    }
}

$pid = PatientSessionUtil::getPid();

$facilityService = new FacilityService();
$recorder = new Recorder();
$cryptoGen = new CryptoGen();
$form_pid = $_POST['form_pid'] ?? ($_GET['patient'] ?? $pid);
$payment_id = 0;
$session_id = 0;

// A payment is saved for a patient whose payment page was opened in this session, which need
// not be the patient open now, and never against another patient's visit.
$paymentRequest = CurrentRequest::get();
// Read from the form or the link, as the save below does.
$paymentField = static fn(string $name): string => $paymentRequest->request->getString($name, $paymentRequest->query->getString($name));
$savingPayment = !in_array($paymentRequest->request->getString('form_save'), ['', '0'], true);
if ($savingPayment) {
    CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
    // A card may have been charged already, so a refusal says which payment it was.
    $refusePayment = static function (string $reason) use ($paymentField): never {
        $details = Json::encode(array_map($paymentField, [
            'method' => 'form_method',
            'reference' => 'form_source',
            'total' => 'form_paytotal',
            'prepayment' => 'form_prepayment',
        ]));
        AccessDeniedHelper::denyWithTemplate($reason . ' ' . $details, xl('Record Payment'));
    };
    $paymentPid = PaymentPagePatients::find($paymentField('form_pid'));
    if ($paymentPid === null) {
        $refusePayment('Payment page was not opened for this patient');
    }
    $pid = $paymentPid;
    $postedVisits = $paymentRequest->request->all()['form_upay'] ?? [];
    if (!is_array($postedVisits)) {
        $refusePayment('Payment visits are not a list');
    }
    // Only the visits being paid: the page sends a blank amount for each of the others, and a
    // visit can be deleted while the page is open.
    $paidVisits = $paymentField('radio_type_of_payment') === 'pre_payment'
        ? []
        : array_filter($postedVisits, static fn(mixed $amount): bool => !is_scalar($amount) || (float) $amount !== 0.0);
    foreach (array_keys($paidVisits) as $visit) {
        if ($visit === 0) {
            continue; // today's visit, found or added when the payment is saved
        }
        // A visit deleted since the page was opened is nobody's; the payment is still recorded.
        $isAnothers = is_int($visit) ? QueryUtils::fetchSingleValue(
            'SELECT fe.encounter FROM form_encounter AS fe WHERE fe.encounter = ? AND fe.pid != ? ' .
            'AND NOT EXISTS (SELECT 1 FROM form_encounter AS own WHERE own.encounter = fe.encounter AND own.pid = ?) LIMIT 1',
            'encounter',
            [$visit, $pid, $pid]
        ) !== null : true;
        if ($isAnothers) {
            $refusePayment("Payment visit is not this patient's");
        }
    }
} elseif (in_array($paymentField('receipt'), ['', '0'], true)) {
    if ($pid <= 0) {
        (new RequestTerminator())->error(Response::HTTP_BAD_REQUEST, xlt('Please select a patient.'));
    }
    PaymentPagePatients::add($pid);
}

?>
<!DOCTYPE html>
<html>
<head>
<?php Header::setupHeader(['opener']);?>
    <?php if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'Stripe') { ?>
        <script src="https://js.stripe.com/v3/"></script>
    <?php } ?>
    <?php if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'AuthorizeNet') {
        // Must be loaded from their server
        $script = "https://jstest.authorize.net/v1/Accept.js"; // test script
        if (OEGlobalsBag::getInstance()->getBoolean('gateway_mode_production')) {
            $script = "https://js.authorize.net/v1/Accept.js"; // Production script
        } ?>
        <script src=<?php echo $script; ?> charset="utf-8"></script>
    <?php } ?>
<?php

$now = time();
$today = date('Y-m-d', $now);
$timestamp = date('Y-m-d H:i:s', $now);

$patdata = sqlQuery("SELECT " .
    "p.fname, p.mname, p.lname, p.pubpid,p.pid, i.copay " .
    "FROM patient_data AS p " .
    "LEFT OUTER JOIN insurance_data AS i ON " .
    "i.pid = p.pid AND i.type = 'primary' " .
    "WHERE p.pid = ? ORDER BY i.date DESC LIMIT 1", [$pid]);

$invoice_refno = BillingUtilities::updateInvoiceRefNumber();

$alertmsg = ''; // anything here pops up in an alert box

// If the Save button was clicked...
if (!empty($_POST['form_save'])) {
    $form_pid = $pid;
    $form_method = trim((string) $_POST['form_method']);
    $form_source = trim($_POST['form_source'] ?? ''); // check number not always entered

    // Server-side validation: require check/reference number for check and bank draft payments
    if (($form_method === 'check_payment' || $form_method === 'bank_draft') && $form_source === '') {
        $alertmsg = xl('Check or Reference Number is required for this payment method.');
    }

    // The amount as the page's card dialogs accept it, so a charged prepayment always passes.
    $prepayment = trim($paymentField('form_prepayment'));
    if (
        $alertmsg === '' && $paymentField('radio_type_of_payment') === 'pre_payment'
        && (!Preg::isMatch('/^(\d+(\.\d{1,2})?|\.\d{1,2})$/D', $prepayment) || (float) $prepayment <= 0)
    ) {
        $alertmsg = xl('Enter a prepayment amount greater than zero.');
    }

    // In House card dialog: its approval code and the card's last four digits arrive as their
    // own fields and are checked as the dialog checks them; together they are the reference.
    $inHouseCard = CurrentRequest::get()->request;
    if ($alertmsg === '' && $globalsBag->getString('payment_gateway') === 'InHouse' && $inHouseCard->getString('inhouse_card') === '1') {
        $inHouseAuthCode = trim($inHouseCard->getString('inhouse_auth_code'));
        $inHouseLast4 = trim($inHouseCard->getString('inhouse_last4'));
        if (
            $form_method !== 'credit_card'
            || $inHouseAuthCode === ''
            || mb_strlen($inHouseAuthCode) > 40
            || ($inHouseLast4 !== '' && preg_match('/^\d{4}$/', $inHouseLast4) !== 1)
        ) {
            $alertmsg = xl('The card approval code is required, and the last four digits must be four numbers.');
        } else {
            $form_source = $inHouseLast4 === '' ? $inHouseAuthCode : $inHouseAuthCode . ' : ' . $inHouseLast4;
        }
    }

    if ($alertmsg === '') {
        $patdata = getPatientData($form_pid, 'fname,mname,lname,pubpid');
        $NameNew = $patdata['fname'] . " " . $patdata['lname'] . " " . $patdata['mname'];

        // Update the invoice_refno
        sqlStatement(
            "update form_encounter set invoice_refno=? where encounter=? and pid=? ",
            [$invoice_refno, $encounter, $form_pid]
        );
    }

    if ($alertmsg === '' && $_REQUEST['radio_type_of_payment'] == 'pre_payment') {
            $payment_id = sqlInsert(
                "insert into ar_session set " .
                "payer_id = ?" .
                ", patient_id = ?" .
                ", user_id = ?" .
                ", closed = ?" .
                ", reference = ?" .
                ", check_date =  now() , deposit_date = now() " .
                ",  pay_total = ?" .
                ", payment_type = 'patient'" .
                ", description = ?" .
                ", adjustment_code = 'pre_payment'" .
                ", post_to_date = now() " .
                ", payment_method = ?",
                [0, $form_pid, $session->get('authUserID'), 0, $form_source, $_REQUEST['form_prepayment'], $NameNew, $form_method]
            );

         frontPayment($form_pid, 0, $form_method, $form_source, $_REQUEST['form_prepayment'], 0, $timestamp);// insertion to 'payments' table.
    }

    if ($alertmsg === '' && $_POST['form_upay'] && $_REQUEST['radio_type_of_payment'] != 'pre_payment') {
        foreach ($_POST['form_upay'] as $enc => $payment) {
            $payment = floatval($payment);
            if ($amount = $payment) {
                 $zero_enc = $enc;
                if (!$enc) {
                    $enc = calendar_arrived($form_pid);
                }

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
                if ($_REQUEST['radio_type_of_payment'] == 'copay') {// copay saving to ar_session and ar_activity tables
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
                        'accountCode' => 'PCP',
                    ]);

                    frontPayment($form_pid, $enc, $form_method, $form_source, $amount, 0, $timestamp);// insertion to 'payments' table.
                }

                if ($_REQUEST['radio_type_of_payment'] == 'invoice_balance' || $_REQUEST['radio_type_of_payment'] == 'cash') {                // Payment by patient after insurance paid, cash patients similar to do not bill insurance in feesheet.
                    if ($_REQUEST['radio_type_of_payment'] == 'cash') {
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
                                "SELECT sum(pay_amount) as PatientPay FROM ar_activity where pid =? and " .
                                "encounter = ? and payer_type = 0 and account_code = 'PCP' AND deleted IS NULL",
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
                            "SELECT sum(pay_amount) as MoneyGot FROM ar_activity where pid = ? AND deleted IS NULL " .
                            "and code_type=? and code=? and modifier=? and encounter =? and !(payer_type=0 and account_code='PCP')",
                            [$form_pid, $Codetype, $Code, $Modifier, $enc]
                        );
                        // new fees screen copay gives account_code='PCP'
                        $rowMoneyGot = sqlFetchArray($resMoneyGot);
                        $MoneyGot = $rowMoneyGot['MoneyGot'];

                        $resMoneyAdjusted = sqlStatement(
                            "SELECT sum(adj_amount) as MoneyAdjusted FROM ar_activity where " .
                            "pid = ? and code_type = ? and code = ? and modifier = ? and encounter = ? AND deleted IS NULL",
                            [$form_pid, $Codetype, $Code, $Modifier, $enc]
                        );
                        $rowMoneyAdjusted = sqlFetchArray($resMoneyAdjusted);
                        $MoneyAdjusted = $rowMoneyAdjusted['MoneyAdjusted'];

                        $Remainder = $Fee - $Copay - $MoneyGot - $MoneyAdjusted;
                        $Copay = 0;
                        // $amount is compared at cent precision, like the excess check below.
                        if (round($Remainder, 2) != 0 && round((float) $amount, 2) != 0) {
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
                                'payerType' => '0',
                                'postUser' => $session->get('authUserID'),
                                'sessionId' => $payment_id,
                                'payAmount' => $insert_value,
                                'adjustmentAmount' => '0.0',
                                'accountCode' => 'PP',
                            ]);
                        }// if
                    }// while
                    // Lines are paid with floating-point subtraction, so an exactly paid
                    // encounter can leave a remainder far below one cent, such as 1.4E-14.
                    // Compare at cent precision so that remainder posts no 0.00 row.
                    if (round((float) $amount, 2) != 0) {// if any excess is there.
                        $recorder->recordActivity([
                            'patientId' => $form_pid,
                            'encounterId' => $enc,
                            'codeType' => $Codetype,
                            'code' => $Code,
                            'modifier' => $Modifier,
                            'payerType' => '0',
                            'postUser' => $session->get('authUserID'),
                            'sessionId' => $payment_id,
                            'payAmount' => $amount,
                            'adjustmentAmount' => '0.0',
                            'accountCode' => 'PP',
                        ]);
                    }

                    //--------------------------------------------------------------------------------------------------------------------
                }// invoice_balance
            }// if ($amount = 0 + $payment)
        }// foreach
    }// if ($_POST['form_upay'])
}// if ($_POST['form_save'])

if ($alertmsg === '' && (!empty($_POST['form_save']) || !empty($_REQUEST['receipt']))) {
    if (!empty($_REQUEST['receipt'])) {
        $form_pid = $_GET['patient'];
        $timestamp = decorateString('....-..-.. ..:..:..', $_GET['time']);
        $patdata = getPatientData($form_pid, 'fname,mname,lname,pubpid');
    }

    $patName = trim(
        (is_string($patdata['fname'] ?? null) ? $patdata['fname'] : '') . ' ' .
        (is_string($patdata['mname'] ?? null) ? $patdata['mname'] : '') . ' ' .
        (is_string($patdata['lname'] ?? null) ? $patdata['lname'] : '')
    );
    $patPubPid = is_string($patdata['pubpid'] ?? null) ? $patdata['pubpid'] : '';

    // Get details for what we guess is the primary facility.
    $frow = $facilityService->getPrimaryBusinessEntity(["useLegacyImplementation" => true]);

    // Re-fetch payment info.
    $payrow = sqlQuery("SELECT " .
    "SUM(amount1) AS amount1, " .
    "SUM(amount2) AS amount2, " .
    "MAX(method) AS method, " .
    "MAX(source) AS source, " .
    "MAX(dtime) AS dtime, " .
    // "MAX(user) AS user " .
    "MAX(user) AS user, " .
    "MAX(encounter) as encounter " .
    "FROM payments WHERE " .
    "pid = ? AND dtime = ?", [$form_pid, $timestamp]);

    // Create key for deleting, just in case.
    $ref_id = ($_REQUEST['radio_type_of_payment'] == 'copay') ? $session_id : $payment_id;
    $payment_key = $form_pid . '.' . preg_replace('/[^0-9]/', '', $timestamp) . '.' . $ref_id;

    if ($_REQUEST['radio_type_of_payment'] != 'pre_payment') {
        // get facility from encounter
        $tmprow = sqlQuery("SELECT `facility_id` FROM `form_encounter` WHERE `encounter` = ?", [$payrow['encounter']]);
        $frow = $facilityService->getById($tmprow['facility_id']);
    } else {
        // if pre_payment, then no encounter yet, so get main office address
        $frow = $facilityService->getPrimaryBillingLocation();
    }

    // Now proceed with printing the receipt.
    ?>

<title><?php echo xlt('Receipt for Payment'); ?></title>
    <?php Header::setupHeader(); ?>
<script>

    <?php require($srcdir . "/restoreSession.php"); ?>

$(function () {
    var win = top.printLogSetup ? top : opener.top;
    win.printLogSetup(document.getElementById('printbutton'));
});

function closeHow(e) {
    if (opener) {
        dlgclose();
        return;
    }
    top.activateTabByName('pat', true);
    top.tabCloseByName(window.name);
}

// This is action to take before printing and is called from restoreSession.php.
function printlog_before_print() {
    let divstyle = document.getElementById('hideonprint').style;
    divstyle.display = 'none';
    // currently exit is not hidden by default in case receipt print is not needed
    // and left here for future option to force users to print via global etc..
    // can still print later via reports.
    divstyle = document.getElementById('showonprint').style;
    divstyle.display = '';
}

// AI-generated code start (GitHub Copilot) - Refactored to use URLSearchParams
// Process click on Delete button.
function deleteme() {
    const params = new URLSearchParams({
        payment: <?php echo js_escape($payment_key); ?>,
        csrf_token_form: <?php echo js_escape(CsrfUtils::collectCsrfToken(session: $session)); ?>
    });
    dlgopen('deleter.php?' + params.toString(), '_blank', 500, 450);
    return false;
}
// AI-generated code end

// Called by the deleteme.php window on a successful delete.
function imdeleted() {
    if (opener) {
        dlgclose(); // we're in reports/leftnav and callback reloads.
    } else {
        window.history.back(); // this is us full screen.
    }
}

// Called to switch to the specified encounter having the specified DOS.
// This also closes the popup window.
function toencounter(enc, datestr, topframe) {
    top.restoreSession();
    top.goToEncounter(enc);
    if (opener) dlgclose();
}

</script>
<style>
    @media print {
        #donebutton {
            display: none;
        }
    }
    .main-section {
        display: grid;
        grid-template-columns: 50% auto;
        grid-template-areas: "section-2 section-1";
    }
    .section-1 {
        grid-area: section-1;
        height: fit-content;
        align-self: center;
        padding-left: 208px;
        margin-top: -7em;
    }
    .section-2 {
        grid-area: section-2;
        text-align: left;
    }
    table,td,th {
        border: 1px solid black; text-align: left;
    }
    table {
        border-collapse: collapse; width: 100%;
    }
    th,td {
        padding: 7px;
    }
    .table td {
        padding: 7px;
    }
    .mini_table {
        width: 100%;
    }
    table.mini_table>tbody>tr>th {
        background-color: var(--light);
        color: var(--dark);
        text-align: center;
    }
    body>table.mini_table>tbody>tr>td {
        text-align: center;
    }
    body>table.mini_table>tbody>tr>td {
        border: 1px solid #fff;
    }
    body>table.mini_table>tbody>tr>th {
        border: 1px solid var(--light);
    }
    .bg-color {
        background-color: var(--light);
        color: var(--dark);
        padding: 2px;
        font-weight: 600;
        -webkit-print-color-adjust: exact;
    }
    .bg-color-w {
        background-color: var(--light);
        color: var(--dark);
        font-weight: 600;
        -webkit-print-color-adjust: exact!important; }
    @media print {
        body {
            -webkit-print-color-adjust: exact !important;
        }

        tr.bg-color-w{
            background-color: var(--light)!important;
            color: var(--dark)!important;
            -webkit-print-color-adjust: exact;
        }
        tr.bg-color{
            background-color: var(--light) !important;
            color: var(--dark)!important;
            -webkit-print-color-adjust: exact;
        }
    }
</style>
</head>
<body>
    <div class="container mt-3">
        <div class="row">
            <!-- Omega -->
            <div class="col-12 justify-content-center">
                <h2 class="text-center"><?php echo xlt('Receipt for Payment'); ?></h2>
                <div class="main-section mb-5 mt-10">
                    <div class="section-2">
                        <p style="font-weight:600;">
                            <bold class="bg-color"><?php echo text($frow['name']) ?></bold> <br /> <br />
                            <?php echo text($frow['street']) ?><br />
                            <?php echo text($frow['city'] . ', ' . $frow['state']) . ' ' . text($frow['postal_code']) ?><br />
                            <?php foreach ([$frow['phone'] ?? '', $frow['email'] ?? ''] as $facilityContact) { ?>
                                <?php if (is_string($facilityContact) && $facilityContact !== '') { ?>
                                    <?php echo text($facilityContact) ?><br />
                                <?php } ?>
                            <?php } ?>

                            <br />
                            <?php echo xlt('Patient'); ?>:
                            <?php echo text($patName); ?>

                            <br />
                            <?php echo xlt('Patient ID'); ?>:
                            <?php echo text($patPubPid); ?>

                            <br />
                            <?php echo xlt('How Paid'); ?>:
                            <?php echo generate_display_field(['data_type' => '1', 'list_id' => 'payment_method'], $payrow['method']); ?>

                            <br />
                            <?php echo xlt('Check or Reference Number'); ?>:
                            <?php echo text($payrow['source']); ?>

                            <br />
                            <?php
                            if ($_REQUEST['radio_type_of_payment'] == 'pre_payment') {
                                echo xlt('Pre-payment Amount');
                            } else {
                                echo xlt('Amount for Past Balance');
                            }
                            ?>:
                            <?php echo text(oeFormatMoney($payrow['amount2'])); ?>

                            <br />
                            <?php echo xlt('Amount for This Visit'); ?>:
                            <?php echo text(oeFormatMoney($payrow['amount1'])); ?>

                            <br />
                            <?php echo xlt('Received By'); ?>:
                            <?php echo text($payrow['user']); ?>
                        </p>

                    </div>
                    <div class="section-1">
                        <?php if (file_exists(OEGlobalsBag::getInstance()->get('OE_SITE_WEBROOT') . "/images/logo_1.png")) { ?>
                            <img src=<?php echo OEGlobalsBag::getInstance()->get('OE_SITE_WEBROOT') . "/images/logo_1.png" ?> alt="facility_logo" class="img-fluid">
                        <?php } ?>

                        <table class="mini_table text-center">
                            <tr>
                                <th><?php echo xlt('Invoice No.'); ?></th>
                                <th><?php echo xlt('Date'); ?></th>
                            </tr>
                            <tr class="text-center">
                                <td class="text-center"><?php echo text($invoice_refno); ?></td>
                                <td class="text-center"><?php echo text(oeFormatSDFT(strtotime((string) $payrow['dtime']))); ?></td>
                            </tr>
                        </table>
                    </div>
                </div>

                <div class="table-responsive">

                    <table>
                        <!-- Omega Itemized Invoice -->
                        <tr class="bg-color-w">
                            <th><?php echo xlt('Description'); ?></th>
                            <th><?php echo xlt('Price'); ?></th>
                            <th><?php echo xlt('Qty'); ?></th>
                            <th><?php echo xlt('Total'); ?></th>
                        </tr>
                        <!-- Omega Itemized Invoice -->
                        <?php
                            $row_data = sqlStatement(
                                "SELECT * FROM billing WHERE " .
                                "pid = ? AND encounter = ? AND " .
                                // "code_type != 'COPAY' AND activity = 1 AND fee != 0 " .
                                "code_type != 'COPAY' AND activity = 1 " .
                                "ORDER BY id",
                                [$pid,$encounter]
                            );
                        while ($each_row = sqlFetchArray($row_data)) {
                            ?>
                                <tr>
                                    <td><?php echo text($each_row['code_text']); ?></td>
                                    <td><?php echo text($each_row['fee']); ?></td>
                                    <td><?php echo text($each_row['units']); ?></td>
                                    <td><?php echo text($each_row['fee'] * $each_row['units']); ?></td>
                                </tr>
                        <?php } ?>

                        <?php
                            $query = "SELECT s.sale_id, s.sale_date, s.prescription_id, s.fee, " .
                            "s.quantity, s.encounter, s.drug_id, d.name, r.provider_id " .
                            "FROM drug_sales AS s " .
                            "LEFT JOIN drugs AS d ON d.drug_id = s.drug_id " .
                            "LEFT OUTER JOIN prescriptions AS r ON r.id = s.prescription_id " .
                            "WHERE s.pid = ? AND s.encounter = ? AND s.billed = 0 " .
                            "ORDER BY s.encounter DESC, s.sale_id ASC";
                            $dres = sqlStatement($query, [$pid, $encounter]);
                        while ($myproducts = sqlFetchArray($dres)) {
                            ?>
                            <tr>
                                <td><?php echo text($myproducts['name']); ?></td>
                                <td><?php echo text($myproducts['fee']); ?></td>
                                <td><?php echo text($myproducts['quantity']); ?></td>
                                <td><?php echo text($myproducts['fee'] * $myproducts['quantity']); ?></td>
                            </tr>
                        <?php } ?>

                        <tr>
                            <td style="border-right-color:white !important;"></td>
                            <td ></td>
                            <td class="text-right bg-color-w"><?php echo text("Total"); ?></td>
                            <td class="text-left bg-color-w"><?php echo text(oeFormatMoney($payrow['amount1'] + $payrow['amount2'])); ?></td>
                        </tr>

                    </table>

                </div>
                <div id='hideonprint' class="text-center pt-4">
                    <button type="button" class="btn btn-primary btn-print" value='<?php echo xla('Print'); ?>' id='printbutton'>
                        <?php echo xlt('Print'); ?>
                    </button>

                    <?php
                    $todaysenc = todaysEncounterIf($pid);
                    if ($todaysenc && $todaysenc != $encounter) {
                        echo "&nbsp;<input type='button' class='btn btn-primary' " .
                        "value='" . xla('Open Today`s Visit') . "' " .
                        "onclick='toencounter(" . attr_js($todaysenc) . ", " . attr_js($today) . ", (opener ? opener.top : top))' />\n";
                    }
                    ?>

                    <?php if (AclMain::aclCheckCore('admin', 'super') || AclMain::aclCheckCore('acct', 'bill')) {
                        // allowing biller to delete payments ?>
                    <button type="button" class="btn btn-danger btn-delete" value='<?php echo xla('Delete'); ?>' onclick="deleteme()">
                        <?php echo xlt('Delete'); ?>
                    </button>
                    <?php } ?>
                </div>
                <div class='mt-3 text-center' id='showonprint'>
                    <button type="button" class="btn btn-secondary btn-cancel" value='<?php echo xla('Exit'); ?>' id='donebutton' onclick="closeHow(event)">
                        <?php echo xlt('Exit'); ?>
                    </button>
                </div>
            </div>
        </div>
    </div>
</body>

    <?php
    //
    // End of receipt printing logic.
    //
} else {
    //
    // Here we display the form for data entry.
    //
    ?>
<title><?php echo xlt('Record Payment'); ?></title>

<style>
    #ajax_div_patient {
        position: absolute;
        z-index:10;
        background-color: #FBFDD0;
        border: 1px solid #ccc;
        padding: 10px;
    }
</style>
<!--Removed standard dependencies 12/29/17 as not needed any longer since moved to a tab/frame not popup.-->

<!-- supporting javascript code -->
<script>
    var mypcc = '1';
</script>
    <?php include_once($srcdir . "/ajax/payment_ajax_jav.inc.php"); ?>
<script>
    document.onclick=HideTheAjaxDivs;
</script>

    <?php echo Header::setupAssets(['topdialog']); ?>

<script src="<?php echo attr(OEGlobalsBag::getInstance()->getKernel()->getAssetsRelative() . '/jquery-creditcardvalidator/jquery.creditCardValidator.js?' . QueryString::build(['v' => OEGlobalsBag::getInstance()->getString('v_js_includes')])); ?>"></script>

<script>
    var chargeMsg = <?php echo xlj('Payment was successfully authorized and charged. Thank You.'); ?>;
    var [publicKey, stripeAppVersion] = <?php echo json_encode([$cryptoGen->decryptFromDatabase(OEGlobalsBag::getInstance()->getString('gateway_public_key')), \OpenEMR\Billing\StripeAppInfoClient::openemrVersion()]); ?>;
$(function() {
    $('#openPayModal').on('show.bs.modal', function () {
        // The amount charged is the amount the save records: the prepayment when Pre Pay is
        // selected, otherwise the invoice lines.
        const total = chargeAmount();
        if (Number(total) < 1) {
            alert(<?php echo xlj("Please enter a payment amount"); ?>);
            return false;
        }
        <?php if ($globalsBag->getString('payment_gateway') === 'InHouse') { ?>
        // In House: staff charge the card on their terminal before saving, so everything that
        // would stop the save is checked before the dialog asks them to.
        const methodSelect = document.getElementById('form_method');
        if (![...methodSelect.options].some((option) => option.value === 'credit_card')) {
            alert(<?php echo xlj('The Credit Card payment method is not active. Turn it on in the payment_method list.'); ?>);
            return false;
        }
        // Only the fields the selected payment type saves: switching type hides the others
        // without clearing them.
        const prepaying = document.getElementById('radio_type_of_payment4').checked;
        const amountFields = prepaying
            ? document.querySelectorAll('#form_prepayment')
            : document.querySelectorAll('input[name^="form_upay["], input[name^="form_bpay["]');
        // A line may be cents only (".50"), as posting accepts; a prepayment needs whole dollars.
        const amountFormat = prepaying ? /^\d+(\.\d{1,2})?$/ : /^(\d+(\.\d{1,2})?|\.\d{1,2})$/;
        if ([...amountFields].some((field) => field.value.trim() !== '' && !amountFormat.test(field.value.trim()))) {
            alert(<?php echo xlj('Enter each amount as a number such as 50.00'); ?>);
            return false;
        }
        const todayPayment = document.querySelector('input[name="form_upay[0]"]');
        if (!prepaying && todayPayment && Number(todayPayment.value) > 0) {
            alert(<?php echo xlj("Create today's encounter before taking a card payment for it."); ?>);
            return false;
        }
        inHousePreviousMethod = methodSelect.value;
        inHouseRecorded = false;
        $("#form_method").val('credit_card');
        // The full check, save confirmation included: everything is asked before the card is
        // charged, and the save after recording does not ask again.
        if (!validate()) {
            $("#form_method").val(inHousePreviousMethod);
            return false;
        }
        <?php } else { ?>
        $("#form_method").val('credit_card');
        <?php } ?>
        $("#payTotal").text(total);
        $("#paymentAmount").val(total);
    });
    <?php if ($globalsBag->getString('payment_gateway') === 'InHouse') { ?>
    // Cancelled without recording: put back the payment method staff had chosen, and clear the
    // approval so it cannot be recorded against another payment.
    $('#openPayModal').on('hidden.bs.modal', function () {
        if (!inHouseRecorded) {
            if (inHousePreviousMethod !== null) {
                $("#form_method").val(inHousePreviousMethod);
            }
            $("#inHouseAuthCode, #inHouseLast4").val('');
        }
    });
    <?php } ?>
});

let inHousePreviousMethod = null;
let inHouseRecorded = false;

// What a card payment charges: the prepayment when Pre Pay is selected, otherwise the invoice
// lines' total. The save records the same field, so the two cannot differ. Always two decimals
// ("100" is "100.00"): the POS terminal reads the amount in cents by dropping the point. Empty
// when the amount is not a plain number.
function chargeAmount() {
    const amount = document.getElementById('radio_type_of_payment4').checked
        ? $("#form_prepayment").val().trim()
        : $("[name='form_paytotal']").val();
    if (!/^\d+(\.\d{1,2})?$/.test(amount)) {
        return '';
    }
    const [dollars, cents = ''] = amount.split('.');
    return dollars + '.' + cents.padEnd(2, '0');
}

// In House: the card is run on the clinic's own terminal, so the dialog only records the
// approval and saves the payment as a credit card payment. No card data is sent or kept.
function recordInHouseCardPayment(e) {
    e.preventDefault();
    // Already saving this approval: a second click must not save the payment twice.
    if (inHouseRecorded) {
        return;
    }
    let auth = $("#inHouseAuthCode").val().trim();
    let last4 = $("#inHouseLast4").val().trim();
    if (auth === '') {
        alert(<?php echo xlj('Please enter the card approval code'); ?>);
        $("#inHouseAuthCode").trigger('focus');
        return;
    }
    if (last4 !== '' && !/^\d{4}$/.test(last4)) {
        alert(<?php echo xlj('The last four digits must be four numbers'); ?>);
        $("#inHouseLast4").trigger('focus');
        return;
    }
    $("#form_method").val('credit_card');
    $("#check_number").prop('disabled', false).val(last4 === '' ? auth : auth + ' : ' + last4);
    $("#inhouse_card").val('1');
    $("#inhouse_auth_code").val(auth);
    $("#inhouse_last4").val(last4);
    inHouseRecorded = true;
    $('#openPayModal').modal('hide');
    $("[name='form_save']").click();
}
    <?php require($srcdir . "/restoreSession.php"); ?>
function closeHow(e) {
    if (opener) {
        dlgclose();
        return;
    }
    top.activateTabByName('pat', true);
    top.tabCloseByName(window.name);
}
function calctotal() {
    var f = document.forms[0];
    var total = 0;
    for (var i = 0; i < f.elements.length; ++i) {
        var elem = f.elements[i];
        var ename = elem.name;
        if (ename.indexOf('form_upay[') == 0 || ename.indexOf('form_bpay[') == 0) {
            if (elem.value.length > 0) total += Number(elem.value);
        }
    }
    f.form_paytotal.value = Number(total).toFixed(2);
    return true;
}

function coloring() {
    for (var i = 1; ; ++i) {
        if (document.getElementById('paying_' + i)) {
            paying = document.getElementById('paying_' + i).value * 1;
            patient_balance = document.getElementById('duept_' + i).innerHTML * 1;

            //balance=document.getElementById('balance_'+i).innerHTML*1;
            if (patient_balance > 0 && paying > 0) {
                if (paying > patient_balance) {
                   document.getElementById('paying_' + i).style.background = '#FF0000';
                }
                else if (paying < patient_balance) {
                    document.getElementById('paying_' + i).style.background = '#99CC00';
                }
                else if (paying == patient_balance) {
                    document.getElementById('paying_' + i).style.background = 'var(--white)';
                }
            } else {
                document.getElementById('paying_' + i).style.background = 'var(--white)';
            }
        }
        else {
            break;
        }
    }
}

function CheckVisible(MakeBlank) { //Displays and hides the check number text box.
    if (document.getElementById('form_method').options[document.getElementById(
            'form_method').selectedIndex].value == 'check_payment' || document.getElementById(
            'form_method').options[document.getElementById('form_method').selectedIndex]
        .value == 'bank_draft') {
        document.getElementById('check_number').disabled = false;
    } else {
        document.getElementById('check_number').disabled = true;
    }
}

function validate(notSubmit = false) {
    var f = document.forms[0];
    let ok = -1;
    top.restoreSession();
    issue = 'no';
    // prevent an empty form submission
    let flgempty = true;
    for (let i = 0; i < f.elements.length; ++i) {
        let ename = f.elements[i].name;
        if (f.elements[i].value == 'pre_payment' && f.elements[i].checked === true) {
            if (Number(f.elements.namedItem("form_prepayment").value) !== 0) {
                flgempty = false;
            }
            break;
        }
        if (ename.indexOf('form_upay[') === 0 || ename.indexOf('form_bpay[') === 0) {
            if (Number(f.elements[i].value) !== 0) flgempty = false;
        }
    }
    if (flgempty) {
        alert(<?php echo xlj('A Payment is Required!. Please input a payment line item entry.'); ?>);
        return false;
    }
    // continue validation.
    if (((document.getElementById('form_method').options[document.getElementById('form_method').selectedIndex].value == 'check_payment' ||
            document.getElementById('form_method').options[document.getElementById('form_method').selectedIndex].value == 'bank_draft') &&
            document.getElementById('check_number').value == '')) {
        alert(<?php echo xlj('Please Fill the Check or Reference Number'); ?>);
        document.getElementById('check_number').focus();
        return false;
    }
    if (document.getElementById('radio_type_of_payment_self1').checked == false &&
        document.getElementById('radio_type_of_payment1').checked == false &&
        document.getElementById('radio_type_of_payment2').checked == false &&
        document.getElementById('radio_type_of_payment4').checked == false) {
        alert(<?php echo xlj('Please Select Type Of Payment.'); ?>);
        return false;
    }
    if (document.getElementById('radio_type_of_payment_self1').checked == true ||
        document.getElementById('radio_type_of_payment1').checked == true) {
        for (var i = 0; i < f.elements.length; ++i) {
            var elem = f.elements[i];
            var ename = elem.name;
            if (ename.indexOf('form_upay[0') == 0) //Today is this text box.
            {
                if (elem.value * 1 > 0) {//A warning message, if the amount is posted with out encounter.
                    if (confirm(<?php echo xlj('If patient has appointment click OK to create encounter otherwise, cancel this and then create an encounter for today visit.'); ?>)) {
                        ok = 2;
                    } else {
                        elem.focus();
                        return false;
                    }
                }
                break;
            }
        }
    }

    if (document.getElementById('radio_type_of_payment1').checked == true){//CO-PAY
        var total = 0;
        for (var i = 0; i < f.elements.length; ++i) {
            var elem = f.elements[i];
            var ename = elem.name;
            if (ename.indexOf('form_upay[0]') == 0) {//Today is this text box.
                if (f.form_paytotal.value * 1 != elem.value * 1) {//Total CO-PAY is not posted against today
                //A warning message, if the amount is posted against an old encounter.
                    if (confirm(<?php echo xlj('You are posting against an old encounter?'); ?>)) {
                        ok = 1;
                    } else {
                        elem.focus();
                        return false;
                    }
                }
                break;
            }
        }
    }//Co Pay
    else if (document.getElementById('radio_type_of_payment2').checked == true) {//Invoice Balance
        for (var i = 0; i < f.elements.length; ++i) {
            var elem = f.elements[i];
            var ename = elem.name;
            if (ename.indexOf('form_upay[0') == 0) {
                if (elem.value * 1 > 0) {
                    alert(<?php echo xlj('Invoice Balance cannot be posted. No Encounter is created.'); ?>);
                    return false;
                }
                break;
            }
        }
    }
    if (notSubmit) {
        return true;
    }
    if (ok === -1) {
        if (confirm(<?php echo xlj('Would you like to save?'); ?>)) {
            return true;
        }
        else {
            return false;
        }
    }
    return ok;
}

function cursor_pointer() { //Point the cursor to the latest encounter(Today)
    var f = document.forms[0];
    var total = 0;
    for (var i = 0; i < f.elements.length; ++i) {
        var elem = f.elements[i];
        var ename = elem.name;
        if (ename.indexOf('form_upay[') == 0) {
            elem.focus();
            break;
        }
    }
}
//=====================================================
function make_it_hide_enc_pay() {
    document.getElementById('td_head_insurance_payment').style.display = "none";
    document.getElementById('td_head_patient_co_pay').style.display = "none";
    document.getElementById('td_head_co_pay').style.display = "none";
    document.getElementById('td_head_insurance_balance').style.display = "none";
    for (var i = 1; ; ++i) {
        var td_inspaid_elem = document.getElementById('td_inspaid_' + i)
        var td_patient_copay_elem = document.getElementById('td_patient_copay_' + i)
        var td_copay_elem = document.getElementById('td_copay_' + i)
        var balance_elem = document.getElementById('balance_' + i)
        if (td_inspaid_elem) {
            td_inspaid_elem.style.display = "none";
            td_patient_copay_elem.style.display = "none";
            td_copay_elem.style.display = "none";
            balance_elem.style.display = "none";
        } else {
            break;
        }
    }
    document.getElementById('td_total_4').style.display = "none";
    document.getElementById('td_total_7').style.display = "none";
    document.getElementById('td_total_8').style.display = "none";
    document.getElementById('td_total_6').style.display = "none";
    document.getElementById('table_display').width = "420px";
}
//=====================================================
function make_visible() {
    document.getElementById('td_head_rep_doc').style.display = "";
    document.getElementById('td_head_description').style.display = "";
    document.getElementById('td_head_total_charge').style.display = "none";
    document.getElementById('td_head_insurance_payment').style.display = "none";
    document.getElementById('td_head_patient_payment').style.display = "none";
    document.getElementById('td_head_patient_co_pay').style.display = "none";
    document.getElementById('td_head_co_pay').style.display = "none";
    document.getElementById('td_head_insurance_balance').style.display = "none";
    document.getElementById('td_head_patient_balance').style.display = "none";
    for (var i = 1; ; ++i) {
        var td_charges_elem = document.getElementById('td_charges_' + i)
        var td_inspaid_elem = document.getElementById('td_inspaid_' + i)
        var td_ptpaid_elem = document.getElementById('td_ptpaid_' + i)
        var td_patient_copay_elem = document.getElementById('td_patient_copay_' + i)

        var td_copay_elem = document.getElementById('td_copay_' + i)
        var balance_elem = document.getElementById('balance_' + i)
        var duept_elem = document.getElementById('duept_' + i)
        if (td_charges_elem) {
            td_charges_elem.style.display = "none";
            td_inspaid_elem.style.display = "none";
            td_ptpaid_elem.style.display = "none";
            td_patient_copay_elem.style.display = "none";
            td_copay_elem.style.display = "none";
            balance_elem.style.display = "none";
            duept_elem.style.display = "none";
        } else {
            break;
        }
    }
    document.getElementById('td_total_7').style.display = "";
    document.getElementById('td_total_8').style.display = "";
    document.getElementById('td_total_1').style.display = "none";
    document.getElementById('td_total_2').style.display = "none";
    document.getElementById('td_total_3').style.display = "none";
    document.getElementById('td_total_4').style.display = "none";
    document.getElementById('td_total_5').style.display = "none";
    document.getElementById('td_total_6').style.display = "none";
    document.getElementById('table_display').width = "505px";
}

function make_it_hide() {
    document.getElementById('td_head_rep_doc').style.display = "none";
    document.getElementById('td_head_description').style.display = "none";
    document.getElementById('td_head_total_charge').style.display = "";
    document.getElementById('td_head_insurance_payment').style.display = "";
    document.getElementById('td_head_patient_payment').style.display = "";
    document.getElementById('td_head_patient_co_pay').style.display = "";
    document.getElementById('td_head_co_pay').style.display = "";
    document.getElementById('td_head_insurance_balance').style.display = "";
    document.getElementById('td_head_patient_balance').style.display = "";
    for (var i = 1; ; ++i) {
        var td_charges_elem = document.getElementById('td_charges_' + i)
        var td_inspaid_elem = document.getElementById('td_inspaid_' + i)
        var td_ptpaid_elem = document.getElementById('td_ptpaid_' + i)
        var td_patient_copay_elem = document.getElementById('td_patient_copay_' + i)

        var td_copay_elem = document.getElementById('td_copay_' + i)
        var balance_elem = document.getElementById('balance_' + i)
        var duept_elem = document.getElementById('duept_' + i)
        if (td_charges_elem) {
            td_charges_elem.style.display = "";
            td_inspaid_elem.style.display = "";
            td_ptpaid_elem.style.display = "";
            td_patient_copay_elem.style.display = "";
            td_copay_elem.style.display = "";
            balance_elem.style.display = "";
            duept_elem.style.display = "";
        } else {
            break;
        }
    }
    document.getElementById('td_total_1').style.display = "";
    document.getElementById('td_total_2').style.display = "";
    document.getElementById('td_total_3').style.display = "";
    document.getElementById('td_total_4').style.display = "";
    document.getElementById('td_total_5').style.display = "";
    document.getElementById('td_total_6').style.display = "";
    document.getElementById('td_total_7').style.display = "";
    document.getElementById('td_total_8').style.display = "";
    document.getElementById('table_display').width = "635px";
}

function make_visible_radio() {
    document.getElementById('tr_radio1').style.display = "";
    document.getElementById('tr_radio2').style.display = "none";
}

function make_hide_radio() {
    document.getElementById('tr_radio1').style.display = "none";
    document.getElementById('tr_radio2').style.display = "";
}

function make_visible_row() {
    document.getElementById('table_display').style.display = "";
    document.getElementById('table_display_prepayment').style.display = "none";
}

function make_hide_row() {
    document.getElementById('table_display').style.display = "none";
    document.getElementById('table_display_prepayment').style.display = "";
}

function make_self() {
    make_visible_row();
    make_it_hide();
    make_it_hide_enc_pay();
    document.getElementById('radio_type_of_payment_self1').checked = true;
    cursor_pointer();
}

function make_insurance() {
    make_visible_row();
    make_it_hide();
    cursor_pointer();
    document.getElementById('radio_type_of_payment1').checked = true;
}
</script>

<style>
@media (min-width: 992px) {
    .modal-lg {
        width: 1000px !Important;
    }
}
</style>
<title><?php echo xlt('Record Payment'); ?></title>
    <?php $NameNew = $patdata['fname'] . " " . $patdata['lname'] . " " . $patdata['mname']; ?>
    <?php
    $arrOeUiSettings = [
    // The patient of this form, who need not be the patient open now.
    'heading_title' => xl('Accept Payment') . ' - ' . getPatientFullNameAsString($pid),
    'include_patient_name' => false,
    'expandable' => false,
    'expandable_files' => [],// all file names need suffix _xpd
    'action' => "",// conceal, reveal, search, reset, link or back
    'action_title' => "",
    'action_href' => "",// only for actions - reset, link or back
    'show_help_icon' => false,
    'help_file_name' => ""
    ];
    $oemr_ui = new OemrUI($arrOeUiSettings);
    ?>
    <?php if ($alertmsg !== '') { ?>
    <script>
    document.addEventListener('DOMContentLoaded', function() {
        alert(<?php echo js_escape($alertmsg); ?>);
    });
    </script>
    <?php } ?>
</head>
<body>
    <div class="container mt-3"><!--begin container div for form-->
        <div class="row">
            <div class="col-sm-12">
                <?php echo  $oemr_ui->pageHeading() . "\r\n"; ?>
            </div>
        </div>
        <div class="row">
            <div class="col-sm-12">
                <form class="form form-vertical" method='post' action='front_payment.php<?php echo (!empty($payid)) ? "?" . QueryString::buildUntyped(['payid' => $payid]) : ""; ?>' onsubmit='return inHouseRecorded === true || validate();'>
                    <input type="hidden" name="csrf_token_form" value="<?php echo CsrfUtils::collectCsrfToken(session: $session); ?>" />
                    <input name='form_pid' type='hidden' value='<?php echo attr((string) $pid) ?>' />
                    <fieldset>
                        <legend><?php echo xlt('Payment'); ?></legend>
                        <?php
                            $prepayment_bal = get_unallocated_patient_balance($pid);
                        if ($prepayment_bal > 0) : ?>
                                <div class="col-12 oe-custom-line">
                                    <label class="control-label" for="unallocated"><?php
                                                echo xlt('Patient has an unallocated pre-payment amount of ') .
                                                    text($prepayment_bal); ?></label><br>
                                    <a href="<?php
                                        echo attr('../billing/edit_payment.php?' . QueryString::buildUntyped(['payment_id' => get_unallocated_payment_id($pid)])); ?>"
                                       target="_self"><?php echo xlt('Apply unallocated pre-payments here') ?></a>
                                </div><br>
                        <?php endif;  ?>
                        <div class="col-12 oe-custom-line">
                            <label class="control-label" for="form_method"><?php echo xlt('Payment Method'); ?>:</label>
                            <select class="form-control" id="form_method" name="form_method" onchange='CheckVisible("yes")'>
                                <?php
                                $query1112 = "SELECT * FROM `list_options` where activity=1 AND list_id=?  ORDER BY seq, title ";
                                $bres1112 = sqlStatement($query1112, ['payment_method']);
                                while ($brow1112 = sqlFetchArray($bres1112)) {
                                    if ($brow1112['option_id'] == 'electronic' || $brow1112['option_id'] == 'bank_draft') {
                                        continue;
                                    }
                                    echo "<option value='" . attr($brow1112['option_id']) . "'" .
                                        ($brow1112['is_default'] ? ' selected' : '') . ">" . text(xl_list_label($brow1112['title'])) . "</option>";
                                }
                                ?>
                            </select>
                        </div>
                        <div class="col-12 oe-custom-line">
                            <label class="control-label" for="check_number"><?php echo xlt('Check or Reference Number'); ?>:</label>
                            <div id="ajax_div_patient" style="display:none;"></div>
                            <input type='text' id="check_number" name='form_source' class='form-control' value='<?php echo attr($payrow['source'] ?? ''); ?>' />
                        </div>
                        <div class="col-12 oe-custom-line">
                            <label class="control-label" for="form_discount"><?php echo xla('Patient Coverage'); ?>:</label>
                            <div class="pl-3">
                                <label class="radio-inline">
                                    <input id="radio_type_of_coverage1" name="radio_type_of_coverage" onclick="make_visible_radio();make_self();" type="radio" value="self"><?php echo xlt('Self'); ?>
                                </label>
                                <label class="radio-inline">
                                    <input checked="checked" id="radio_type_of_coverag2" name="radio_type_of_coverage" onclick="make_hide_radio();make_insurance();" type="radio" value="insurance"><?php echo xlt('Insurance'); ?>
                                </label>
                            </div>
                        </div>
                        <div class="col-12 oe-custom-line">
                            <label class="control-label" for=""><?php echo xlt('Payment against'); ?>:</label>
                            <div id="tr_radio1" style="padding-left:15px; display:none"><!-- For radio Insurance -->
                                <label class="radio-inline">
                                  <input id="radio_type_of_payment_self1" name="radio_type_of_payment" onclick="make_visible_row();make_it_hide_enc_pay();cursor_pointer();" type="radio" value="cash"><?php echo xlt('Encounter Payment'); ?>
                                </label>
                            </div>
                            <div id="tr_radio2" style="padding-left:15px"><!-- For radio self -->
                                <label class="radio-inline">
                                  <input checked="checked" id="radio_type_of_payment1" name="radio_type_of_payment" onclick="make_visible_row();cursor_pointer();" type="radio" value="copay"><?php echo xlt('Co Pay'); ?>
                                </label>
                                <label class="radio-inline">
                                  <input id="radio_type_of_payment2" name="radio_type_of_payment" onclick="make_visible_row();" type="radio" value="invoice_balance"><?php echo xlt('Invoice Balance'); ?><br />
                                </label>
                                <label class="radio-inline">
                                  <input id="radio_type_of_payment4" name="radio_type_of_payment" onclick="make_hide_row();" type="radio" value="pre_payment"><?php echo xlt('Pre Pay'); ?>
                                </label>
                            </div>
                        </div>
                        <div class="col-12 oe-custom-line">
                            <div id="table_display_prepayment" style="display:none">
                                <label class="control-label" for="form_prepayment"><?php echo xlt('Pre Payment'); ?>:</label>
                                <input name='form_prepayment' id='form_prepayment'class='form-control' type='text' value ='' />
                            </div>
                        </div>
                    </fieldset>
                    <fieldset>
                        <legend><?php echo xlt('Collect For'); ?></legend>
                        <div class="table-responsive">
                            <table class="table" id="table_display">
                                <thead>
                                    <tr class="table-active" id="tr_head">
                                        <th class="font-weight-bold" width="70"><?php echo xlt('DOS'); ?></th>
                                        <th class="font-weight-bold" width="65"><?php echo xlt('Encounter'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_total_charge" width="80"><?php echo xlt('Total Charge'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_rep_doc" style='display:none' width="70"><?php echo xlt('Report/ Form'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_description" style='display:none' width="200"><?php echo xlt('Description'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_insurance_payment" width="80"><?php echo xlt('Insurance Payment'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_patient_payment" width="80"><?php echo xlt('Patient Payment'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_patient_co_pay" width="55"><?php echo xlt('Co Pay Paid'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_co_pay" width="55"><?php echo xlt('Required Co Pay'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_insurance_balance" width="80"><?php echo xlt('Insurance Balance'); ?></th>
                                        <th class="font-weight-bold text-center" id="td_head_patient_balance" width="80"><?php echo xlt('Patient Balance'); ?></th>
                                        <th class="font-weight-bold text-center" width="50"><?php echo xlt('Paying'); ?></th>
                                    </tr>
                                </thead>
                                <?php
                                $encs = [];

                                // Get the unbilled service charges and payments by encounter for this patient.
                                //
                                $query = "SELECT fe.encounter, b.code_type, b.code, b.modifier, b.fee, " .
                                "LEFT(fe.date, 10) AS encdate ,fe.last_level_closed " .
                                "FROM  form_encounter AS fe left join billing AS b  on " .
                                "b.pid = ? AND b.activity = 1  AND " . // AND b.billed = 0
                                "b.code_type != 'TAX' AND b.fee != 0 " .
                                "AND fe.pid = b.pid AND fe.encounter = b.encounter " .
                                "where fe.pid = ? " .
                                "ORDER BY b.encounter";
                                $bres = sqlStatement($query, [$pid, $pid]);
                                //
                                while ($brow = sqlFetchArray($bres)) {
                                    $key = 0 - $brow['encounter'];
                                    if (empty($encs[$key])) {
                                        $encs[$key] = [
                                        'encounter' => $brow['encounter'],
                                        'date' => $brow['encdate'],
                                        'last_level_closed' => $brow['last_level_closed'],
                                        'code' => $brow['code'],
                                        'code_type' => $brow['code_type'],
                                        'charges' => 0,
                                        'payments' => 0];
                                    }

                                    if ($brow['code_type'] === 'COPAY') {
                                        // $encs[$key]['payments'] -= $brow['fee'];
                                    } else {
                                        $encs[$key]['charges'] += $brow['fee'];
                                        // Add taxes.
                                        $sql_array = [];
                                        $query = "SELECT taxrates FROM `codes` WHERE " .
                                        "code_type = ? AND " .
                                        "code = ? AND ";
                                        array_push($sql_array, ($code_types[$brow['code_type']]['id'] ?? null), $brow['code']);
                                        if ($brow['modifier']) {
                                            $query .= "modifier = ?";
                                            $sql_array[] = $brow['modifier'];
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
                                $query = "SELECT fe.encounter, s.drug_id, s.fee, " .
                                "LEFT(fe.date, 10) AS encdate,fe.last_level_closed " .
                                "FROM form_encounter AS fe left join drug_sales AS s " .
                                "on s.pid = ? AND s.fee != 0 " . // AND s.billed = 0
                                "AND fe.pid = s.pid AND fe.encounter = s.encounter " .
                                "where fe.pid = ? " .
                                "ORDER BY s.encounter";

                                $dres = sqlStatement($query, [$pid, $pid]);
                                //
                                while ($drow = sqlFetchArray($dres)) {
                                    $key = 0 - $drow['encounter'];
                                    if (empty($encs[$key])) {
                                        $encs[$key] = [
                                        'encounter' => $drow['encounter'],
                                        'date' => $drow['encdate'],
                                        'last_level_closed' => $drow['last_level_closed'],
                                        'charges' => 0,
                                        'payments' => 0];
                                    }

                                    $encs[$key]['charges'] += $drow['fee'];
                                    // Add taxes.
                                    $trow = sqlQuery("SELECT taxrates FROM `drug_templates` WHERE drug_id = ? " .
                                    "ORDER BY selector LIMIT 1", [$drow['drug_id']]);
                                    $encs[$key]['charges'] += calcTaxes($trow, $drow['fee']);
                                }

                                ksort($encs, SORT_NUMERIC);
                                $gottoday = false;
                                // Bringing on top the Today always
                                foreach ($encs as $value) {
                                    $dispdate = $value['date'];
                                    if ($dispdate === $today && !$gottoday) {
                                        $gottoday = true;
                                        break;
                                    }
                                }

                                // If no billing was entered yet for today, then generate a line for
                                // entering today's co-pay.
                                //
                                if (!$gottoday) { ?>
<tr id="tr_1">
    <td><?=date("Y-m-d")?></td>
    <td class="text-center" id="<?=date("Y-m-d")?>"></td>
    <td class="text-center" id="td_charges_1"></td>
    <td class="text-center" id="td_inspaid_1"></td>
    <td class="text-center" id="td_ptpaid_1"></td>
    <td class="text-center" id="td_patient_copay_1"></td>
    <td class="text-center" id="td_copay_1"></td>
    <td class="text-center" id="balance_1"></td>
    <td class="text-center" id="duept_1"></td>
    <td class="text-right">
        <input
            class="form-control amount_field"
            data-encounter-id=""
            data-code=""
            data-code-type=""
            name="form_upay[0]"
            id="paying_1"
            value=""
            onchange="coloring();calctotal()"
            autocomplete="off"
            onkeyup="calctotal()"
        />
    </td>
</tr>
                                <?php }

                                $gottoday = false;
                                $idx = 1; // Starts at 1 to reduce testing scope w/ previous impl; should *not* matter in practice
                                foreach ($encs as $value) {
                                    $idx++;
                                    $enc = $value['encounter'];
                                    $dispdate = $value['date'];
                                    if ($dispdate === $today && !$gottoday) {
                                        $dispdate = date("Y-m-d");
                                        $gottoday = true;
                                    }
                                    //------------------------------------------------------------------------------------
                                    $inscopay = BillingUtilities::getCopay($pid, $dispdate);
                                    $patcopay = BillingUtilities::getPatientCopay($pid, $enc);
                                    // Insurance Payment
                                    //-----------------
                                    $drow = sqlQuery(
                                        "SELECT  SUM(pay_amount) AS payments, " .
                                        "SUM(adj_amount) AS adjustments  FROM ar_activity WHERE " .
                                        "deleted IS NULL AND pid = ? and encounter = ? and " .
                                        "payer_type != 0 and account_code!='PCP' ",
                                        [$pid, $enc]
                                    );
                                    $dpayment = $drow['payments'];
                                    $dadjustment = $drow['adjustments'];
                                    // Patient Payment
                                    //---------------
                                    $drow = sqlQuery(
                                        "SELECT  SUM(pay_amount) AS payments, " .
                                        "SUM(adj_amount) AS adjustments  FROM ar_activity WHERE " .
                                        "deleted IS NULL AND pid = ? and encounter = ? and " .
                                        "payer_type = 0 and account_code!='PCP' ",
                                        [$pid, $enc]
                                    );
                                    $dpayment_pat = $drow['payments'];

                                    //------------------------------------------------------------------------------------
                                    // NumberOfInsurance
                                    $ResultNumberOfInsurance = sqlStatement("SELECT COUNT( DISTINCT TYPE ) NumberOfInsurance FROM `insurance_data`
                                    where pid = ? and provider>0 ", [$pid]);
                                    $RowNumberOfInsurance = sqlFetchArray($ResultNumberOfInsurance);
                                    $NumberOfInsurance = $RowNumberOfInsurance['NumberOfInsurance'] * 1;
                                    //------------------------------------------------------------------------------------
                                    $duept = 0;
                                    if ((($NumberOfInsurance == 0 || $value['last_level_closed'] == 4 || $NumberOfInsurance == $value['last_level_closed']))) {// Patient balance
                                        $brow = sqlQuery("SELECT SUM(fee) AS amount FROM `billing` WHERE " .
                                            "pid = ? and encounter = ? AND activity = 1", [$pid, $enc]);
                                        $srow = sqlQuery("SELECT SUM(fee) AS amount FROM `drug_sales` WHERE " .
                                            "pid = ? and encounter = ? ", [$pid, $enc]);
                                        $drow = sqlQuery("SELECT SUM(pay_amount) AS payments, " .
                                            "SUM(adj_amount) AS adjustments FROM ar_activity WHERE " .
                                            "deleted IS NULL AND pid = ? and encounter = ? ", [$pid, $enc]);
                                        $duept = $brow['amount'] + $srow['amount'] - $drow['payments'] - $drow['adjustments'];
                                    }

                                    $balance = 0;
                                    if ($duept == 0) {
                                        $balance = $value['charges'] - (float)$dpayment_pat - $dpayment - $dadjustment;
                                    }

                                    ?>
<tr id="tr_<?=$idx?>">
    <td><?=text(oeFormatShortDate($dispdate))?></td>
    <td class="text-center" id="<?=attr($dispdate)?>"><?=text($enc)?></td>
    <td class="text-center" id="td_charges_<?=$idx?>"><?=text(FormatMoney::getBucks($value['charges']))?></td>
    <td class="text-center" id="td_inspaid_<?=$idx?>"><?=text(FormatMoney::getBucks(($dpayment + $dadjustment) * -1))?></td>
    <td class="text-center" id="td_ptpaid_<?=$idx?>"><?=text(FormatMoney::getBucks($dpayment_pat * -1))?></td>
    <td class="text-center" id="td_patient_copay_<?=$idx?>"><?=text(FormatMoney::getBucks($patcopay))?></td>
    <td class="text-center" id="td_copay_<?=$idx?>"><?=text(FormatMoney::getBucks($inscopay))?></td>
    <td class="text-center" id="balance_<?=$idx?>"><?=text(FormatMoney::getBucks($balance))?></td>
    <td class="text-center" id="duept_<?=$idx?>"><?=text(FormatMoney::getBucks($duept))?></td>
    <td class="text-right">
        <input
            class="form-control amount_field"
            data-encounter-id="<?=attr($enc)?>"
            data-code="<?=attr($value['code'])?>"
            data-code-type="<?=attr($value['code_type'])?>"
            name="form_upay[<?=attr($enc)?>]"
            id="paying_<?=$idx?>"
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

                                <tr class="table-active">
                                    <td class="font-weight-bold" id='td_total_1'></td>
                                    <td class="font-weight-bold" id='td_total_2'></td>
                                    <td class="font-weight-bold" id='td_total_3'></td>
                                    <td class="font-weight-bold" id='td_total_4'></td>
                                    <td class="font-weight-bold" id='td_total_5'></td>
                                    <td class="font-weight-bold" id='td_total_6'></td>
                                    <td class="font-weight-bold" id='td_total_7'></td>
                                    <td class="font-weight-bold" id='td_total_8'></td>
                                    <td class="font-weight-bold text-right"><?php echo xlt('Total');?></td>
                                    <td class="font-weight-bold text-right">
                                        <input type='text' class='form-control text-success' id="form_paytotal" name='form_paytotal' value='' readonly />
                                    </td>
                                </tr>
                            </table>
                        </div>
                    </fieldset>
                    <div class="form-group">
                        <div class="col-sm-12 text-left position-override">
                            <div class="form-group" role="group" id="button-group">
                                <button type='submit' class="btn btn-primary btn-save" name='form_save' value='<?php echo xla('Generate Invoice');?>'><?php echo xlt('Generate Invoice');?></button>
                                <?php if (OEGlobalsBag::getInstance()->getBoolean('cc_front_payments')) {
                                    if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'Sphere') {
                                        echo SpherePayment::renderSphereHtml('clinic');
                                    } else {
                                        echo '<button type="button" id="paynowbutton" class="btn btn-success btn-transmit mx-1" data-toggle="modal" data-target="#openPayModal">' . xlt("Credit Card Pay") . '</button>';
                                        if (OEGlobalsBag::getInstance()->getBoolean('cc_stripe_terminal') && $globalsBag->getString('payment_gateway') === 'Stripe') {
                                            echo '<button type="button" class="btn btn-success btn-transmit mx-1" onclick="posDialog()">' . xlt("POS Payment") . '</button>';
                                        }
                                    }
                                }  ?>
                                <button type='button' class="btn btn-secondary btn-cancel" value='<?php echo xla('Cancel'); ?>' onclick='closeHow(event)'><?php echo xlt('Cancel'); ?></button>
                                <input type="hidden" name="hidden_patient_code" id="hidden_patient_code" value="<?php echo attr((string) $pid);?>"/>
                                <input type="hidden" name="inhouse_card" id="inhouse_card" value="" />
                                <input type="hidden" name="inhouse_auth_code" id="inhouse_auth_code" value="" />
                                <input type="hidden" name="inhouse_last4" id="inhouse_last4" value="" />
                                <input type='hidden' name='ajax_mode' id='ajax_mode' value='' />
                                <input type='hidden' name='mode' id='mode' value='' />
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </div>
        <script>
        calctotal();
        </script>
        <!-- credit payment modal -->
        <div id="openPayModal" class="modal fade" role="dialog">
            <div class="modal-dialog">
                <div class="modal-content">
                    <div class="modal-header">
                        <h4><?php echo xlt('Submit Payment for Authorization'); ?></h4>
                    </div>
                    <div class="modal-body">
                        <?php if ($globalsBag->getString('payment_gateway') === 'InHouse') { ?>
                            <p><?php echo xlt('Charge the card on your card terminal, then record its approval here.'); ?></p>
                            <div class="form-group">
                                <label class="control-label" for="inHouseAuthCode"><?php echo xlt('Approval Code'); ?></label>
                                <input id="inHouseAuthCode" type="text" class="form-control" autocomplete="off" maxlength="40" />
                            </div>
                            <div class="form-group">
                                <label class="control-label" for="inHouseLast4"><?php echo xlt('Card Last Four Digits'); ?></label>
                                <input id="inHouseLast4" type="text" class="form-control" autocomplete="off" maxlength="4" inputmode="numeric" />
                            </div>
                            <h5><?php echo xlt('Payment Amount'); ?>:&nbsp;<strong><span id="payTotal"></span></strong></h5>
                        <?php } ?>
                        <?php if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'AuthorizeNet') { ?>
                            <form id='paymentForm' method='post' action='./front_payment_cc.php'>
                                <fieldset>
                                    <div class="form-group">
                                        <label
                                            class="control-label"><?php echo xlt('Name on Card'); ?></label>
                                        <div class="controls">
                                            <input name="cardHolderName" id="cardHolderName" type="text" class="form-control"
                                                pattern="\w+ \w+.*"
                                                title="<?php echo xla('Fill your first and last name'); ?>"
                                                <?php /** @phpstan-ignore-next-line */ ?>
                                                value="<?php echo attr($patdata['fname'] ?? '') . ' ' . attr($patdata['lname'] ?? '') ?>" />
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <div class="row">
                                            <div class="col-sm-6">
                                                <label class="control-label"><?php echo xlt('Card Number'); ?></label>
                                                <input name="cardNumber" id="cardNumber" type="text"
                                                    class="form-control"
                                                    autocomplete="off" maxlength="19" pattern="\d"
                                                    onchange="validateCC()"
                                                    title="<?php echo xla('Card Number'); ?>" value="" />&nbsp;&nbsp;
                                            </div>
                                            <span class="col-sm-6">
                                                    <label class="control-label"><?php echo xlt('Entry Status'); ?></label>
                                                    <h5 name="cardtype" id="cardtype" style="color:#cc0000;"><?php echo xlt('Validating') ?></h5>
                                                </span>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label
                                            class="control-label"><?php echo xlt('Card Expiry Date and Card Holders Zip'); ?></label>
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
                                                <input name="zip" id="cczip" type="text" class="form-control"
                                                    pattern="\d"
                                                    title="<?php echo xla('Enter Your Zip'); ?>"
                                                    placeholder="<?php echo xla('Card Holder Zip'); ?>"
                                                    <?php /** @phpstan-ignore-next-line */ ?>
                                                    value="<?php echo attr($patdata['postal_code']) ?>" />
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label class="control-label"><?php echo xlt('Card CVV'); ?></label>
                                        <div class="row">
                                            <div class="col-md-3">
                                                <input name="cardCode" id="cardCode" type="text" class="form-control"
                                                    autocomplete="off" maxlength="4" onfocus="validateCC()"
                                                    title="<?php echo xla('Three or four digits at back of your card'); ?>"
                                                    value="" />
                                            </div>
                                            <div class="col-md-3">
                                                <img src='./../../portal/images/img_cvc.png' style='height: 40px; width: auto'>
                                            </div>
                                            <div class="col-md-6">
                                                <h4 style="display: inline-block;"><?php echo xlt('Payment Amount'); ?>:&nbsp;
                                                    <strong><span id="payTotal"></span></strong></h4>
                                            </div>
                                        </div>
                                    </div>
                                    <?php /** @phpstan-ignore-next-line */ ?>
                                    <input type='hidden' name='pid' id='pid' value='<?php echo attr($pid) ?>' />
                                    <input type='hidden' name='mode' id='mode' value='' />
                                    <input type='hidden' name='cc_type' id='cc_type' value='' />
                                    <input type='hidden' name='payment' id='paymentAmount' value='' />
                                    <input type='hidden' name='invValues' id='invValues' value='' />
                                    <input type="hidden" name="dataValue" id="dataValue" />
                                    <input type="hidden" name="dataDescriptor" id="dataDescriptor" />
                                </fieldset>
                            </form>
                        <?php } elseif ($globalsBag->getString('payment_gateway') === 'Rainforest') { ?>
                            <div id="payment-form"><!-- will be filled in by rainforest.js --></div>
                        <?php }
                        if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'Stripe') { ?>
                            <form class="form" method="post" name="payment-form" id="payment-form">
                                <fieldset>
                                    <div class="form-group">
                                        <label for="cardHolderName" class="control-label"><?php echo xlt('Name on Card'); ?></label>
                                        <input name="cardHolderName" id="cardHolderName" type="text"
                                            class="form-control"
                                            pattern="\w+ \w+.*"
                                            title="<?php echo xla('Fill your first and last name'); ?>"
                                            <?php /** @phpstan-ignore-next-line */ ?>
                                            value="<?php echo attr($patdata['fname'] ?? '') . ' ' . attr($patdata['lname'] ?? '') ?>" />
                                    </div>
                                    <div class="form-group">
                                        <label for="card-element"><?php echo xlt('Credit or Debit Card') ?></label>
                                        <div class="form-group" id="card-element"></div>
                                        <div class="text-danger" id="card-errors" role="alert"></div>
                                    </div>
                                    <div class="form-row">
                                        <?php echo xlt('Payment Amount'); ?>:&nbsp;<span id="payTotal"></span>
                                    </div>
                                    <input type='hidden' name='mode' id='mode' value='' />
                                    <input type='hidden' name='cc_type' id='cc_type' value='' />
                                    <input type='hidden' name='payment' id='paymentAmount' value='' />
                                    <input type='hidden' name='invValues' id='invValues' value='' />
                                    <input type='hidden' name='encs' id='encs' value='' />
                                </fieldset>
                            </form>
                        <?php } ?>
                    </div>
                    <!-- Body  -->
                    <div class="modal-footer">
                        <div class="button-group">
                            <button type="button" class="btn btn-default" data-dismiss="modal"><?php echo xlt('Cancel'); ?></button>
                            <?php
                            if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'AuthorizeNet') { ?>
                                <button id="payAurhorizeNet" class="btn btn-primary"
                                    onclick="sendPaymentDataToAnet(event)"><?php echo xlt('Pay Now'); ?></button>
                            <?php }
                            if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'Stripe') { ?>
                                <button id="stripeSubmit" class="btn btn-primary"><?php echo xlt('Pay Now'); ?></button>
                            <?php }
                            if ($globalsBag->getString('payment_gateway') === 'InHouse') { ?>
                                <button type="button" id="inHouseRecord" class="btn btn-primary"
                                    onclick="recordInHouseCardPayment(event)"><?php echo xlt('Record Payment'); ?></button>
                            <?php } ?>
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <?php if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'AuthorizeNet') {
            // Include Authorize.Net dependency to tokenize card.
            // Will return a token to use for payment request keeping
            // credit info off the server.
            //
            // Important: gateway_api_key is NOT a sensitive value when used with Authorize.net (not true for other gateways!)
            ?>
            <script>
                var ccerr = <?php echo xlj('Invalid Credit Card Number'); ?>;
                var apiLoginID = <?php echo json_encode($cryptoGen->decryptFromDatabase($globalsBag->getString('gateway_api_key'))); ?>;

                    // In House CC number Validation
                    $('#cardNumber').validateCreditCard(function (result) {
                        var r = (result.card_type === null ? '' : result.card_type.name.toUpperCase())
                        var v = (result.valid === true ? ' Valid Number' : ' Validating')
                        if (result.valid === true) {
                            document.getElementById("cardtype").style.color = "#00aa00";
                        } else {
                            document.getElementById("cardtype").style.color = "#aa0000";
                        }
                        $('#cardtype').text(r + v);
                    });

                // Authorize.net
                function validateCC() {
                    var result = $('#cardNumber').validateCreditCard();
                    var r = (result.card_type == null ? '' : result.card_type.name.toUpperCase())
                    var v = (result.valid === true ? ' Valid Card Number' : ' Invalid Card Number')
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

                function sendPaymentDataToAnet(e) {
                    e.preventDefault();
                    const authData = {};
                    authData.clientKey = publicKey;
                    authData.apiLoginID = apiLoginID;

                    const cardData = {};
                    cardData.cardNumber = document.getElementById("cardNumber").value;
                    cardData.month = document.getElementById("expMonth").value;
                    cardData.year = document.getElementById("expYear").value;
                    cardData.cardCode = document.getElementById("cardCode").value;
                    cardData.fullName = document.getElementById("cardHolderName").value;
                    cardData.zip = document.getElementById("cczip").value;

                    const secureData = {};
                    secureData.authData = authData;
                    secureData.cardData = cardData;

                    Accept.dispatchData(secureData, acceptResponseHandler);

                    function acceptResponseHandler(response) {
                        if (response.messages.resultCode === "Error") {
                            let i = 0;
                            let errorMsg = '';
                            while (i < response.messages.message.length) {
                                errorMsg = errorMsg + response.messages.message[i].code + ": " +response.messages.message[i].text;
                                console.log(errorMsg);
                                i = i + 1;
                            }
                            alert(errorMsg);
                        } else {
                            paymentFormUpdate(response.opaqueData);
                        }
                    }
                }

                function paymentFormUpdate(opaqueData) {
                    // this is card tokenized
                    document.getElementById("dataDescriptor").value = opaqueData.dataDescriptor;
                    document.getElementById("dataValue").value = opaqueData.dataValue;
                    let oForm = document.forms['paymentForm'];
                    oForm.elements['mode'].value = "AuthorizeNet";
                    // empty out the fields before submitting to server.
                    document.getElementById("cardNumber").value = "";
                    document.getElementById("expMonth").value = "";
                    document.getElementById("expYear").value = "";
                    document.getElementById("cardCode").value = "";

                    // Submit payment to server
                    fetch('./front_payment_cc.php', {
                        method: 'POST',
                        body: new FormData(oForm)
                    }).then((response) => {
                        if (!response.ok) {
                            throw Error(response.statusText);
                        }
                        return response.json();
                    }).then(function(data) {
                        if(data.status !== 'ok') {
                            alert(data);
                            return;
                        }
                        document.getElementById("check_number").value = data.authCode;
                        alert(chargeMsg + "\n" + 'Auth: ' + data.authCode + ' TransId: ' + data.transId);
                        $("[name='form_save']").click();
                    }).catch(function(error) {
                        alert(error)
                    });
                }
            </script>
        <?php }  // end authorize.net ?>

        <?php if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'Stripe') { // Begin Include Stripe ?>
            <script>
                // await validation function.
                const waitValidate = async (state = false) => {
                    return await validate(state);
                }
                const stripe = Stripe(publicKey); stripe.registerAppInfo({name: 'OpenEMR', version: stripeAppVersion, url: 'https://www.open-emr.org'});
                const elements = stripe.elements();
                const style = {
                    base: {
                        color: '#32325d',
                        lineHeight: '1.2rem',
                        fontSmoothing: 'antialiased',
                        '::placeholder': {
                            color: '#ccc'
                        }
                    },
                    invalid: {
                        color: '#f42c03',
                        iconColor: '#ff0000'
                    }

                };
                // Create an instance of the card Element.
                const card = elements.create('card', {style: style});
                // Add an instance of the card Element into the `card-element` <div>.
                card.mount('#card-element');
                // Handle real-time validation errors from the card Element.
                card.addEventListener('change', function (event) {
                    let displayError = document.getElementById('card-errors');
                    if (event.error) {
                        displayError.textContent = event.error.message;
                    } else {
                        displayError.textContent = '';
                    }
                });
                // Handle form submission.
                let form = document.getElementById('stripeSubmit');
                form.addEventListener('click', function (event) {
                    event.preventDefault();
                    stripe.createToken(card).then(function (result) {
                        if (result.error) {
                            // Inform the user if there was an error.
                            let errorElement = document.getElementById('card-errors');
                            errorElement.textContent = result.error.message;
                        } else {
                            // Send the token to server.
                            stripeTokenHandler(result.token);
                        }
                    });
                });

                // Submit the form with the token ID.
                function stripeTokenHandler(token) {
                    // below for manual cc audit
                    const encDates = (() => {
                        let i = 0, c;
                        let invDates = '';
                        $('#table_display tbody tr').each(function () {
                            if (this.className == 'table-active') {
                                return false;
                            }
                            if(i > 4) {
                                return false; // breaks on max 5 encounters
                            }
                            invDates += 'item' + ++i + ': ';
                            c = 0;
                            $(this).find('td').each(function() {
                                if (++c < 3) {
                                    invDates += this.innerText + ' ';
                                }
                            })
                        });
                        return invDates;
                    })();
                    // Insert the token ID into the form so it gets submitted to the server
                    let oForm = document.forms['payment-form'];
                    oForm.elements['mode'].value = "Stripe";
                    oForm.elements['encs'].value = encDates;

                    let hiddenInput = document.createElement('input');
                    hiddenInput.setAttribute('type', 'hidden');
                    hiddenInput.setAttribute('name', 'stripeToken');
                    hiddenInput.setAttribute('value', token.id);
                    oForm.appendChild(hiddenInput);

                    // Submit payment to server
                    fetch('./front_payment_cc.php', {
                        method: 'POST',
                        body: new FormData(oForm)
                    }).then((response) => {
                        if (!response.ok) {
                            throw Error(response.statusText);
                        }
                        return response.json();
                    }).then(function (data) {
                        if (data.status !== 'ok') {
                            alert(data);
                            return;
                        }
                        document.getElementById("check_number").value = data.transId;
                        alert(chargeMsg + "\n" + 'Auth: ' + data.authCode + ' TransId: ' + data.transId);
                        $("[name='form_save']").click();
                    }).catch(function (error) {
                        alert(error.message);
                    });
                }
                // terminal
                <?php if (OEGlobalsBag::getInstance()->getBoolean('cc_stripe_terminal')) { ?>
                // Dialog function for Stripe terminal payment.
                // Will post on successful credit payment.
                function posDialog() {
                    // to pass validation check and saving a user having to click.
                    $("#form_method").val('credit_card');
                    // let's validate prior to collect payment from terminal
                    // we'll use an await and validate promise to proceed.
                    waitValidate(true).then((validateOk) => {
                        // validation failed for some reason that user is aware
                        // by alerts or a quite fail we'll handle.
                        if (validateOk === false || typeof validateOk === 'undefined') {
                            return false;
                        }
                        // if 2 then need an encounter so credit is no no!
                        // 1 would be posting against old encounter. will allow.
                        if (validateOk === 2) {
                            alert(xl("Must have an encounter to take credit card payment."));
                            return true;
                        }
                        const total = chargeAmount();
                        if (Number(total) < 1) {
                            alert(xl("Please enter a payment amount"));
                            return false;
                        }
                        $("#payTotal").text(total);
                        $("#paymentAmount").val(total);
                        let title = xl("POS Payment");
                        let url = "./front_payment_terminal.php?total=" + encodeURIComponent(total);
                        dlgopen(url, 'terminal', 'modal-md', '550', '', title, {
                            buttons: [
                                {text: xl('Cancel'), close: false, id: "closeBtn", style: 'secondary btn-cancel'}
                            ]
                        });
                    });
                }
                <?php } ?>
            </script>
        <?php } ?>

        <?php
        if (OEGlobalsBag::getInstance()->get('payment_gateway') == 'Sphere') {
            echo (new SpherePayment('clinic', $pid))->renderSphereJs();
        }
        if ($globalsBag->get('payment_gateway') === 'Rainforest') {
            if ($globalsBag->getBoolean('gateway_mode_production')) {
                echo '<script type="module" src="https://static.rainforestpay.com/payment.js"></script>';
            } else {
                echo '<script type="module" src="https://static.rainforestpay.com/sandbox.payment.js"></script>';
            }
            echo '<script type="text/javascript">';
            echo $twig->render('payments/rainforest.js', [
                'csrf' => CsrfUtils::collectCsrfToken($session, 'rainforest'),
                'endpoint' => 'front_payment.rainforest.php',
            ]);
            echo '</script>';
        }
        ?>

    </div><!--end of container div of accept payment i.e the form-->
    <?php
        $oemr_ui->oeBelowContainerDiv();
} // forms else close
?>
</body>
<?php OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(new PostFrontPayment(), PostFrontPayment::ACTION_POST_FRONT_PAYMENT); ?>
</html>
