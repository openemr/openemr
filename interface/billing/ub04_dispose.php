<?php

/**
 * UB04 Functions
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2017-2024 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../globals.php");

use OpenEMR\Billing\BillingUtilities;
use OpenEMR\Billing\Claim;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\RequestTerminator;
use OpenEMR\Common\Session\PatientSessionUtil;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Pdf\PdfCreator;
use Symfony\Component\HttpFoundation\Response;

/**
 * Dispatch a UB04 handler action based on the `handler` request parameter.
 *
 * Called from `ub04_form.php` (page render) and `ub04_submit.php` (AJAX
 * endpoint). Returns early when no `handler` is present; otherwise gates on
 * the `acct/bill` write role, validates the form token, requires the
 * submitted pid to match the session patient (for pid-scoped handlers), and
 * dispatches to one of:
 *   - `edit_save`   -> saveTemplate() for the pid/encounter
 *   - `payer_save`  -> savePayerTemplate() for a payer id (no pid context)
 *   - `batch_save`  -> saveTemplate() in batch mode
 *   - `reset_claim` -> BillingUtilities::updateClaim() clearing the claim
 * Every dispatched branch terminates the request; the function returns void
 * only when `handler` is absent.
 */
function ub04_dispose(): void
{
    // State-changing handlers must arrive via POST -- GET dispatch would be
    // reachable by cross-site navigation.
    $request = CurrentRequest::get()->request;
    $dispose = $request->getString('handler');
    if ($dispose !== '') {
        CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
        // All UB04 dispose actions mutate billing state or emit claim data;
        // scope every branch to the acct/bill write role.
        if (!AclMain::aclCheckCore('acct', 'bill', '', 'write')) {
            AccessDeniedHelper::denyWithTemplate("ACL check failed for acct/bill: UB04 Dispose", xl("UB04 Claim"));
        }
        $terminator = new RequestTerminator();
        if ($dispose == "edit_save") {
            $ub04id = $request->getString('ub04id');
            $pid = $request->getInt('pid');
            $encounter = $request->getInt('encounter');
            $action = $request->getString('action');
            if ($pid <= 0 || $encounter <= 0) {
                $terminator->error(Response::HTTP_BAD_REQUEST, 'Missing pid or encounter.');
            }
            // Submitted pid must match the opened patient in session; reject
            // any submission targeting a different patient than the one whose
            // chart is currently active.
            $sessionPid = PatientSessionUtil::getPid();
            if ($sessionPid <= 0 || $pid !== $sessionPid) {
                AccessDeniedHelper::deny("UB04 edit_save pid does not match session pid");
            }
            $decoded = $ub04id !== '' ? json_decode($ub04id, true) : null;
            if (!is_array($decoded)) {
                $terminator->error(Response::HTTP_BAD_REQUEST, 'Invalid UB04 payload.');
            }
            saveTemplate($encounter, $pid, $decoded, $action);
            exit();
        } elseif ($dispose == "payer_save") {
            $ub04id = $request->getString('ub04id');
            $payerid = $request->getInt('payerid');
            if ($ub04id === '' || $payerid <= 0) {
                $terminator->error(Response::HTTP_BAD_REQUEST, 'Missing payer payload.');
            }
            savePayerTemplate($payerid, $ub04id);
            exit("done");
        } elseif ($dispose == "batch_save") {
            $pid = $request->getInt('pid');
            $encounter = $request->getInt('encounter');
            $ub04id = $request->getString('ub04id');
            if ($pid <= 0 || $encounter <= 0) {
                $terminator->error(Response::HTTP_BAD_REQUEST, 'Missing pid or encounter.');
            }
            if ($ub04id === '') {
                $terminator->error(Response::HTTP_BAD_REQUEST, 'Missing UB04 payload.');
            }
            // Mirror the edit_save branch: batch_save stores $ub04id directly
            // as submitted_claim, and get_ub04_array() later expects an array.
            // Reject a non-array JSON value here rather than persist it.
            $decoded = json_decode($ub04id, true);
            if (!is_array($decoded)) {
                $terminator->error(Response::HTTP_BAD_REQUEST, 'Invalid UB04 payload.');
            }
            $sessionPid = PatientSessionUtil::getPid();
            if ($sessionPid <= 0 || $pid !== $sessionPid) {
                AccessDeniedHelper::deny("UB04 batch_save pid does not match session pid");
            }
            saveTemplate($encounter, $pid, $ub04id, $dispose);
            exit("done");
        } elseif ($dispose == "reset_claim") {
            $pid = $request->getInt('pid');
            $encounter = $request->getInt('encounter');
            if ($pid <= 0 || $encounter <= 0) {
                $terminator->error(Response::HTTP_BAD_REQUEST, 'Missing pid or encounter.');
            }
            $sessionPid = PatientSessionUtil::getPid();
            if ($sessionPid <= 0 || $pid !== $sessionPid) {
                AccessDeniedHelper::deny("UB04 reset_claim pid does not match session pid");
            }
            // clear claim first otherwise get ub04 returns current version.
            //
            $flg = exist_ub04_claim($pid, $encounter, true);
            if ($flg === true) {
                BillingUtilities::updateClaim(false, $pid, $encounter, -1, -1, -1, -1, '', 'ub04', -1, 0, "");
            }
            $ub04id = get_ub04_array($pid, $encounter);
            $ub04id = json_encode($ub04id);

            echo $ub04id;
            exit();
        }
        die(xlt('Do not know what to do!'));
    }
}

function get_payer_defaults($payerid)
{
    $p = sqlQuery("SELECT insurance_companies.* FROM insurance_companies WHERE insurance_companies.id = ?", [$payerid]);
    if ($p['claim_template']) {
        return $p['claim_template'];
    } else {
        return json_encode([]);
    }
}

function savePayerTemplate($payerid, $ub04id): void
{
    $ub04id = json_encode($ub04id);
    sqlStatement("update insurance_companies set claim_template = ? where id = ?", [
        $ub04id,
        $payerid
    ]);
}

function saveTemplate($encounter, $pid, $ub04id, $action = 'form'): void
{
    global $isAuthorized;
    if ($action != 'batch_save') {
        $ub04id = json_encode($ub04id);
        $isAuthorized = true;
        ob_start();
        require(__DIR__ . "/ub04_form.php");
        $htmlin = ob_get_clean();
        $isAuthorized = false;
        ub04Dispose('download', $htmlin, "ub04_download.pdf", $action);
    }
    $flg = exist_ub04_claim($pid, $encounter, true);
    if ($flg === true) {
        BillingUtilities::updateClaim(false, $pid, $encounter, - 1, - 1, - 1, - 1, '', 'ub04', - 1, 0, $ub04id);
    } else {
        BillingUtilities::updateClaim(true, $pid, $encounter, - 1, - 1, 1, 1, '', 'ub04', - 1, 0, $ub04id);
    }
}

function buildTemplate(?string $pid = null, ?string $encounter = null, $htmlin = "", ?string $action = null, &$log = null)
{
    global $srcdir, $isAuthorized;

    if (!$action) {
        $action = 'form';
    }
    $ub04id = get_ub04_array($pid, $encounter, $log);

    $ub04id = json_encode($ub04id);

    $isAuthorized = true;
    ob_start();
    require $srcdir . "/../interface/billing/ub04_form.php";
    $htmlin = ob_get_clean();
    $isAuthorized = false;

    return $htmlin;
}

function ub04Dispose($dispose = 'download', $htmlin = "", $filename = "ub04.pdf", $form_action = ""): bool
{
    $top = $_POST["left_ubmargin"] ?? OEGlobalsBag::getInstance()->getInt('left_ubmargin_default');
    $side = $_POST["top_ubmargin"] ?? OEGlobalsBag::getInstance()->getInt('top_ubmargin_default');
    $form_filename = OEGlobalsBag::getInstance()->get('OE_SITE_DIR') . "/documents/edi/$filename";
    // convert points to inches-some tricky calculus here! 72 pts/inch
    $top = round($top / 72.00, 2) . "in";
    $side = round($side / 72.00, 2) . "in";

    try {
        if ($dispose == 'download') {
            $isnotform = false;
            if ($form_action == "noform") {
                $isnotform = true;
            }
            $options = [
                'margin-top' => $top,
                'margin-bottom' => '0in',
                'margin-left' => $side,
                'margin-right' => $side,
                'zoom' => '1.045',
                'print-media-type' => true,
                'lowquality' => true,
                'no-outline' => true,
                'keep-relative-links' => true,
                'no-images' => $isnotform,
                'grayscale' => true,
                'page-size' => 'Letter',
                'orientation' => 'Portrait',
                'load-media-error-handling' => 'ignore',
                'load-error-handling' => 'ignore'
            ];

            $PdfCreator = new PdfCreator();
            $pdfwkout = $PdfCreator->getPdf($htmlin, $options);

            /*
             * $fh = @fopen($form_filename, 'w'); // Future Use!
             * if ($fh) {
             * fwrite($fh, $pdfwkout);
             * fclose($fh);
             * }
             */

            header("Pragma: public");
            header("Expires: 0");
            header("Cache-Control: must-revalidate, post-check=0, pre-check=0");
            header('Content-Type: application/pdf');
            header("Content-Disposition: download; filename=$filename");
            header("Content-Description: File Transfer");
            echo $pdfwkout;
        }
    } catch (\Throwable $e) {
        echo xlt($e->getMessage());
    }
    return true;
}

function exist_ub04_claim($pid, $encounter, $flag = false)
{
    $sql = "SELECT * FROM claims WHERE patient_id = ? AND encounter_id = ? AND status > 0 AND status < 4 ";
    $sql .= "ORDER BY version DESC LIMIT 1";
    $row = sqlQuery($sql, [
        $pid,
        $encounter
    ]);
    if ($row) {
        if (!empty($row['submitted_claim'])) {
            if ($flag === false) {
                return $row['submitted_claim'];
            } else {
                return true;
            }
        } else {
            return false;
        }
    }
    return false;
}

function get_ub04_array($pid, $encounter, &$log = "", bool &$usedSavedClaim = false)
{
    if (!is_string($log)) {
        throw new \UnexpectedValueException('UB04 log must be a string');
    }

    $exist_ub04 = exist_ub04_claim($pid, $encounter);
    $usedSavedClaim = (bool) $exist_ub04;
    if ($exist_ub04) {
        $log .= "*** Info: Using saved edited claim.\n";
        return json_decode((string) $exist_ub04, true);
    }
    $log .= "*** Generating UB04 Claim.\n";
    $today = time();
    $claim = new Claim($pid, $encounter, false);
    foreach ($claim->getPlaceOfServiceValidationMessages() as $message) {
        $log .= $message . "\n";
    }

    $ub04id = [];
    $ub04id[0] = [];
    // $ub04id[0] Is reserved for params
    $ub04id[2] = $claim->billingFacilityName();
    $ub04id[4] = $claim->billingFacilityStreet();
    $ub04id[8] = $claim->billingFacilityCity() . ', ' . $claim->billingFacilityState() . ', ' . $claim->billingFacilityZip(); /* 1. BILLING PROVIDER CITY, STATE, ZIP */
    $tmp = $claim->billingContactPhone();
    $ub04id[10] = substr($tmp, 0, 3) . '-' . substr($tmp, 3, 3) . '-' . substr($tmp, 6);
    $ub04id[3] = $pid . ' ' . $encounter; /* 3a. PATIENT CONTROL NUMBER */
    $ub04id[6] = $pid; /* 3b. MEDICAL/HEALTH RECORD NUMBER */
    $ub04id[7] = '831'; /* 4. TYPE OF BILL */
    $ub04id[12] = $claim->facilityETIN(); /* 5. FEDERAL TAX NUMBER */

    $tmp = $claim->serviceDate();
    $ub04id[13] = substr($tmp, 4, 2) . substr($tmp, 6, 2) . substr($tmp, 2, 2); /* 6. STATEMENT COVERS PERIOD FROM DATE */
    $ub04id[14] = ''; /* 6. STATEMENT COVERS PERIOD TO DATE */
    // $ub04id[16] = ''; /* 8a. PATIENT IDENTIFIER */
    $tmp = $claim->patientLastName() . ', ' . $claim->patientFirstName();
    if ($claim->patientMiddleName()) {
        $tmp .= ', ' . substr((string) $claim->patientMiddleName(), 0, 1);
    }
    $ub04id[18] = $tmp; /* 8b. PATIENT NAME */
    $ub04id[17] = $claim->patientStreet(); /* 9a. PATIENT STREET ADDRESS */
    $ub04id[19] = $claim->patientCity(); /* 9b. PATIENT CITY */
    $ub04id[20] = $claim->patientState(); /* 9c. PATIENT STATE */
    $ub04id[21] = $claim->patientZip(); /* 9d. PATIENT ZIP CODE */
    $ub04id[22] = ''; /* 9e. PATIENT COUNTRY CODE */
    $tmp = $claim->patientDOB();
    $ub04id[23] = substr((string) $tmp, 4, 2) . substr((string) $tmp, 6, 2) . substr((string) $tmp, 0, 4); /* 10. PATIENT BIRTH DATE (MMDDYYYY) */
    $ub04id[24] = $claim->patientSex(); /* 11. PATIENT SEX */
    $tmp = $claim->onsetDate();
    $ub04id[25] = substr((string) $tmp, 4, 2) . substr((string) $tmp, 6, 2) . substr((string) $tmp, 2, 2); /* 12. PATIENT ADMISSION/START OF CARE DATE (MMDDYY) */

    $ub04_proc_index = 0; // Test for second page of charges.
    $proccount = $claim->procCount();
    $clm_total_charges = 0;
    $clm_amount_adjusted = 0;
    $clm_amount_paid = $ub04_proc_index ? 0 : $claim->patientPaidAmount();
    $revcode = [];
    $revcode2 = [];
    $revcod = [];
    for ($tlh = 0; $tlh < $proccount; ++$tlh) {
        $tmp = $claim->procs[$tlh]['code_text'];
        $tmpcode = $claim->procs[$tlh]['code_type'] == 'HCPCS' ? '3' : '1';
        $getrevcd = $claim->cptCode($tlh);
        $sql = "SELECT * FROM codes WHERE code_type = ? and code = ? ORDER BY revenue_code DESC";
        $revcode[$tlh] = sqlQuery($sql, [
            $tmpcode,
            $getrevcd
        ]);
        if (!empty($revcode[$tlh])) {
            $claim->procs[$tlh]['revenue_code'] = $claim->procs[$tlh]['revenue_code'] ?: $revcode[$tlh]['revenue_code'];
            $revcode2[$tlh] = array_merge($revcode[$tlh], $claim->procs[$tlh]);
        }
    }
    foreach ($revcode as $key => $row) {
        if (!empty($row)) {
            $revcod[$key] = $row['revenue_code'];
        }
    }
    array_multisort($revcod, SORT_ASC, $revcode2);
    // Procedure loop starts here.
    $os = 99; // Line 1 - 23 offset
    $dos = 382;
    $pcnt = 0;
    for ($svccount = 0; $svccount < 22 && $ub04_proc_index < $proccount; ++$ub04_proc_index) {
        $dia = $claim->diagIndexArray($ub04_proc_index);
        if ($claim->cptLacksCharge($ub04_proc_index)) {
            $log .= "*** Procedure '" . $claim->cptKey($ub04_proc_index) . "' has no charges!\n";
        }
        if (empty($dia)) {
            $log .= "*** Procedure '" . $claim->cptKey($ub04_proc_index) . "' is not justified!\n";
        }
        $clm_total_charges += $claim->cptCharges($ub04_proc_index);
        // Compute prior payments and "hard" adjustments.
        for ($ins = 1; $ins < $claim->payerCount(); ++$ins) {
            if ($claim->payerSequence($ins) > $claim->payerSequence()) {
                continue; // skip future payers
            }
            $payerpaid = $claim->payerTotals($ins, $claim->cptKey($ub04_proc_index));
            $clm_amount_paid += $payerpaid[1];
            $clm_amount_adjusted += $payerpaid[2];
        }
        ++$svccount;
        $mcnt = $ub04_proc_index;

        // @todo need if inpatient or out patient for box 74 - 74e
        $tmp = $claim->cleanDate($revcode2[$mcnt]['date']);
        $sdate = substr((string) $tmp, 4, 2) . substr((string) $tmp, 6, 2) . substr((string) $tmp, 2, 2);
        if ($pcnt < 6) {
            $ub04id[$dos++] = $revcode2[$mcnt]['code']; /* 74. PRINCIPAL PROCEDURE CODE */
            $ub04id[$dos++] = $sdate; /* 74. PRINCIPAL PROCEDURE DATE */
            if ($dos == 388) {
                $dos = 393;
            }
            $pcnt++;
        }
        // @todo Deal with code modifiers $revcode2[$mcnt][modifier]
        $tmp = $claim->serviceDate();
        $sdate = substr($tmp, 4, 2) . substr($tmp, 6, 2) . substr($tmp, 2, 2);
        $ub04id[$os] = $claim->procs[$mcnt]['revenue_code']; // 42. REVENUE CODE, Line 1-23 */
        $ub04id[++$os] = strtoupper((string) $revcode2[$mcnt]['code_text']); /* 43. REVENUE DESCRIPTION, Line 1-23 */
        $ub04id[++$os] = trim($revcode2[$mcnt]['code'] . ' ' . $revcode2[$mcnt]['modifier']); /* 44. HCPCS/ACCOMMODATION RATES/HIPPS RATE CODES, Line 1-23 */
        $ub04id[++$os] = $sdate; /* 45. SERVICE DATE, Line 1-23 */
        $ub04id[++$os] = $revcode2[$mcnt]['units']; /* 46. SERVICE UNITS, Line 1-23 */
        $ub04id[++$os] = str_replace('.', '  ', sprintf('%8.2f', $revcode2[$mcnt]['fee'])); /* 47. TOTAL CHARGES, Line 1-23 */
        $ub04id[++$os] = ''; /* 48. NON-COVERED CHARGES, Line 1-23 */
        $os += 2;
    }
    $ub04id[275] = '0001'; /* 42. REVENUE CODE, Line 23 */
    $ub04id[276] = '1'; /* 43. CLAIM PAGE NUMBER */
    $ub04id[277] = '1'; /* 43. TOTAL NUMBER OF CLAIM PAGES */
    $ub04id[278] = date('mdy', $today); /* 45. CREATION DATE, Line 23 */
    $ub04id[279] = str_replace('.', '  ', sprintf('%8.2f', $clm_total_charges)); /* 47. TOTAL OF TOTAL CHARGES, Line 23 */
    if (! $clm_total_charges) {
        $log .= "* Claim total is zero charges!\n";
    }
    // Diagnosis Should be ICD10
    $ub04id[347] = '0'; /* 66. DIAGNOSIS AND PROCEDURE CODE QUALIFIER (ICD VERSION INDICATOR) */
    $os = 328; /* 67. PRINCIPAL DIAGNOSIS CODE AND POA INDICATOR */
    $diagnosis = [];
    foreach ($claim->diagArray() as $diag) {
        $diagnosis[] = $diag;
        if (! empty($diag)) {
            if ($os == 362) {
                $ub04id[$os++] = substr((string) $diag, 0, 7);
                $ub04id[366] = "";
                continue;
            }
            $ub04id[$os++] = substr((string) $diag, 0, 7);
            $ub04id[$os++] = "";
        }
        if ($os == 346) {
            $os = 348;
        }
        if ($os == 365) {
            break;
        }
    }
    // @todo Not sure
    $ub04id[367] = $diagnosis[0] ?? '' ? substr($diagnosis[0], 0, 7) : ''; /* 69. ADMITTING DIAGNOSIS CODE */
    $ub04id[368] = $diagnosis[1] ?? '' ? substr($diagnosis[1], 0, 7) : ''; /* 70a. PATIENT'S REASON FOR VISIT */
    $ub04id[369] = $diagnosis[2] ?? '' ? substr($diagnosis[2], 0, 7) : ''; /* 70b. PATIENT'S REASON FOR VISIT */
    $ub04id[370] = $diagnosis[3] ?? '' ? substr($diagnosis[3], 0, 7) : ''; /* 70c. PATIENT'S REASON FOR VISIT */

    $payer_os = 0;
    if (empty($claim->payerName(0))) {
        $payer_os = 1;
    }
    $ub04id[282] = $claim->facilityNPI(); /* 56. NATIONAL PROVIDER IDENTIFIER - BILLING PROVIDER */
    $ub04id[283] = $claim->payerName($payer_os); /* 50a. PRIMARY PAYER NAME */
    $ub04id[284] = $claim->planName($payer_os); /* 51a. PRIMARY PAYER HEALTH PLAN ID */
    $ub04id[285] = 'Y'; /* 52a. RELEASE OF INFORMATION CERTIFICATION INDICATOR, PRIMARY PAYER */
    $tmp = $claim->billingFacilityAssignment() ? 'Y' : 'N';
    $ub04id[286] = $tmp; /* 53a. ASSIGNMENT OF BENEFITS CERTIFICATION INDICATOR, PRIMARY PAYER */
    //$ub04id[287] = ''; /* 54a. PRIMARY PAYER PRIOR PAYMENTS */
    //$ub04id[288] = ''; /* 55a. PRIMARY PAYER ESTIMATED AMOUNT DUE */
    if (!empty($claim->payerName($payer_os + 1))) {
        $ub04id[290] = $claim->payerName($payer_os + 1); /* 50b. SECONDARY PAYER NAME */
        $ub04id[291] = $claim->planName($payer_os + 1); /* 51b. SECONDARY PAYER HEALTH PLAN ID */
        $ub04id[292] = 'Y'; /* 52b. RELEASE OF INFORMATION CERTIFICATION INDICATOR, SECONDARY PAYER */
        $tmp = (null !== $claim->payerName($payer_os + 1)) && $claim->billingFacilityAssignment() ? 'Y' : 'N';
        $ub04id[293] = $tmp; /* 53b. ASSIGNMENT OF BENEFITS CERTIFICATION INDICATOR, SECONDARY PAYER */
    }

    if ($claim->insuredMiddleName()) {
        $tmp = $claim->insuredLastName() . ', ' . $claim->insuredFirstName() . ' ' . substr((string) $claim->insuredMiddleName(), 0, 1);
    } else {
        $tmp = $claim->insuredLastName() . ', ' . $claim->insuredFirstName();
    }
    $ub04id[304] = $tmp; /* 58a. INSURED'S NAME - PRIMARY PLAN */
    $ub04id[305] = $claim->insuredRelationship(); /* 59a. PATIENT'S RELATIONSHIP TO INSURED - PRIMARY PLAN */
    $ub04id[306] = $claim->policyNumber(); /* 60a. INSURED'S UNIQUE IDENTIFIER - PRIMARY PLAN */
    $ub04id[307] = $claim->groupName(); /* 61a. INSURED'S GROUP NAME - PRIMARY PLAN */
    $ub04id[308] = $claim->groupNumber(); /* 62a. INSURANCE GROUP NUMBER - PRIMARY PLAN */

    return $ub04id;
}
