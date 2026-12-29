<?php

/**
 * Claim Class
 *
 * @package OpenEMR
 * @author Rod Roark <rod@sunsetsystems.com>
 * @author Stephen Waite <stephen.waite@cmsvt.com>
 * @author Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2009-2020 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2017-2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @link https://github.com/openemr/openemr/tree/master
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use Composer\Pcre\Preg;
use InsuranceCompany;
use OpenEMR\Billing\InvoiceSummary;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Common\ValueObjects\PhoneNumber;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\EncounterService;
use OpenEMR\Services\FacilityService;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\UserService;
use OpenEMR\Services\UserTaxonomyService;

class Claim
{
    public const X12_VERSION = '005010X222A1';
    public const NOC_CODES = ['J3301']; // not otherwise classified HCPCS/CPT
    /** Mammography and breast tomosynthesis: the exams done under an FDA (MQSA) certificate. */
    public const MAMMOGRAPHY_CODES = ['77061', '77062', '77063', '77065', '77066', '77067', 'G0279'];
    /** The Service Category (list "superbill") a site puts its CLIA-covered laboratory codes in. */
    public const LABORATORY_CATEGORY = 'laboratory';

    public $procs;             // array of procedure rows from billing table
    public $diags;             // array of icd codes from billing table
    public $diagtype = "ICD10"; // diagnosis code_type; safe to assume ICD10 now
    public $x12_partner;       // row from x12_partners table
    public $encounter;         // row from form_encounter table
    public $facility;          // row from facility table
    public $billing_facility;  // row from facility table
    public $provider;          // row from users table (rendering provider)
    public $referrer;          // row from users table (referring provider)
    public $supervisor;        // row from users table (supervising provider)
    public $orderer;           // row from users table (ordering provider)
    public $insurance_numbers; // row from insurance_numbers table for current payer
    public $supervisor_numbers;// row from insurance_numbers table for current payer
    public $patient_data;      // row from patient_data table
    /** @var array<mixed> row from form_misc_billing_options table */
    public array $billing_options = [];
    public $invoice;           // result from get_invoice_summary()
    public $payers = [];       // array of arrays, for all payers
    public $copay;             // total of copays from the ar_activity table
    public $facilityService;   // via matthew.vita orm work :)
    private $encounterService;
    public $billing_prov_id;
    public $line_item_adjs;    // adjustment array with key of [group code][reason code] needed for secondary claims
    public $using_modifiers;


    /**
     * @param $pid patient id
     * @param $encounter_id encounter id
     * @param ?string $payerId insurance company to build the claim for, in place of
     *   the payer on the encounter's billing rows; lets Validate Only show the claim
     *   for the payer selected in the billing manager without saving that choice
     */
    public function __construct(public $pid, public $encounter_id, $x12_partner_id, private readonly ?string $payerId = null)
    {
        $this->encounterService = new EncounterService();
        $this->encounter = $this->encounterService->getOneByPidEid($this->pid, $this->encounter_id);
        $this->getProcsAndDiags($this->pid, $this->encounter_id);
        $this->copay = $this->getCopay($this->pid, $this->encounter_id);
        $this->facilityService = new FacilityService();
        $this->facility = $this->facilityService->getById($this->encounter['facility_id']);
        $this->x12_partner = $this->getX12Partner($x12_partner_id);
        $this->provider = (new UserService())->getUser($this->encounter['provider_id']);
        $this->billing_facility = empty($this->encounter['billing_facility']) ?
            $this->facilityService->getPrimaryBillingLocation() :
            $this->facilityService->getById($this->encounter['billing_facility']);
        $this->insurance_numbers = $this->getInsuranceNumbers(
            $this->procs[0]['payer_id'],
            $this->encounter['provider_id']
        );
        $this->patient_data = (new PatientService())->findByPid($this->pid);
        $this->billing_options = $this->getMiscBillingOptions($this->pid, $this->encounter_id);
        $this->referrer = (new UserService())->getUser($this->getReferrerId());
        $this->billing_prov_id = (new UserService())->getUser($this->billing_options['provider_id'] ?? null);
        $this->supervisor = (new UserService())->getUser($this->encounter['supervisor_id']);
        $this->supervisor_numbers = $this->getInsuranceNumbers(
            $this->procs[0]['payer_id'],
            $this->encounter['supervisor_id']
        );
        $this->orderer = (new UserService())->getUser($this->getOrdererId());
    }

    public function getProcsAndDiags($pid, $encounter_id)
    {
        $this->procs = [];
        $this->diags = [];
        // Sort by procedure timestamp in order to get some consistency.
        $sql = "SELECT b.id, b.date, b.code_type, b.code, b.pid, b.provider_id, " .
        "b.user, b.groupname, b.authorized, b.encounter, b.code_text, b.billed, " .
        "b.activity, b.payer_id, b.bill_process, b.bill_date, b.process_date, " .
        "b.process_file, b.modifier, b.units, b.fee, b.justify, b.target, b.x12_partner_id, " .
        "b.ndc_info, b.notecodes, b.revenue_code, b.referring_provider_id, b.ordering_provider_id, ct.ct_diag " .
        "FROM billing as b " .
        "INNER JOIN code_types as ct ON b.code_type = ct.ct_key " .
        "WHERE ct.ct_claim = '1' AND ct.ct_active = '1' AND b.pid = ? AND b.encounter = ? AND " .
        "b.activity = '1' ORDER BY b.date, b.id";
        $res = sqlStatement($sql, [$pid, $encounter_id]);
        while ($row = sqlFetchArray($res)) {
            // Save all diagnosis codes.
            if ($row['ct_diag'] == '1') {
                $this->diags[$row['code']] = $row['code'];
                continue;
            }

            if (!$row['units']) {
                $row['units'] = 1;
            }

            if ($this->payerId !== null) {
                $row['payer_id'] = $this->payerId;
            }

            // Load prior payer data at the first opportunity in order to get
            // the using_modifiers flag that is referenced below.
            if (empty($this->procs)) {
                $this->loadPayerInfo($row);
            }

            // The consolidate duplicate procedures, which was previously here, was removed
            // from codebase on 12/9/15. Reason: Some insurance companies decline consolidated
            // procedures, and this can be left up to the billing coder when they input the items.

            // If there is a row-specific provider then get its details.
            if (!empty($row['provider_id'])) {
                // Get service provider data for this row.
                $sql = "SELECT * FROM users WHERE id = ?";
                $row['provider'] = sqlQuery($sql, [$row['provider_id']]);
                // Get insurance numbers for this row's provider.
                $sql = "SELECT * FROM insurance_numbers " .
                "WHERE (insurance_company_id = ? OR insurance_company_id is NULL) AND provider_id = ? " .
                "ORDER BY insurance_company_id DESC LIMIT 1";
                $row['insurance_numbers'] = sqlQuery($sql, [$row['payer_id'], $row['provider_id']]);
            }

            $this->procs[] = $row;
        }
    }

    public function getCopay($pid, $encounter_id)
    {
        $copay = 0;
        $resMoneyGot = sqlStatement(
            "SELECT pay_amount as PatientPay, session_id as id, " .
            "date(post_time) as date FROM ar_activity WHERE pid = ? AND encounter = ? AND " .
            "deleted IS NULL AND payer_type = 0 AND account_code = 'PCP'",
            [$pid, $encounter_id]
        );
            // new fees screen copay gives account_code='PCP'
        while ($rowMoneyGot = sqlFetchArray($resMoneyGot)) {
                $PatientPay = $rowMoneyGot['PatientPay'] * -1;
                $copay -= $PatientPay;
        }
        return $copay;
    }

    public function getX12Partner($x12_partner_id)
    {
        $sql = "SELECT * FROM x12_partners WHERE id = ?";
        return sqlQuery($sql, [$x12_partner_id]);
    }

    public function getInsuranceNumbers($payer_id, $provider_id)
    {
        $sql = "SELECT * FROM insurance_numbers " .
            "WHERE (insurance_company_id = ? OR insurance_company_id is NULL) AND provider_id = ? " .
            "ORDER BY insurance_company_id DESC LIMIT 1";
        return sqlQuery($sql, [$payer_id, $provider_id]);
    }

    /**
     * @return array<mixed> empty when the encounter has no misc
     *                      billing options form
     */
    public function getMiscBillingOptions($pid, $encounter_id): array
    {
        $sql = "SELECT fpa.* FROM forms JOIN form_misc_billing_options AS fpa " .
            "ON fpa.id = forms.form_id " .
            "WHERE forms.pid = ? AND forms.encounter = ? AND " .
            "forms.deleted = 0 AND forms.formdir = 'misc_billing_options' " .
            "ORDER BY forms.date";
        $row = sqlQuery($sql, [$pid, $encounter_id]);

        return is_array($row) ? $row : [];
    }

    public function getReferrerId()
    {
        if (
            ($this->billing_options['provider_id'] ?? '')
            && in_array($this->box17Qualifier(), ['', 'DN'], true)
        ) {
            $referrer_id = $this->billing_options['provider_id'];
        } elseif ($this->encounterService->getReferringProviderID($this->pid, $this->encounter_id) ?? '') {
            $referrer_id = $this->encounterService->getReferringProviderID($this->pid, $this->encounter_id);
        } elseif (!OEGlobalsBag::getInstance()->getBoolean('MedicareReferrerIsRenderer') || ($this->insurance_numbers['provider_number_type'] ?? '') != '1C') {
            $referrer_id = $this->patient_data['ref_providerID'];
        } else {
            $referrer_id = $this->encounter['provider_id'];
        }
        return $referrer_id;
    }

    public function getOrdererId(): string|int
    {
        $mboProviderId = $this->billing_options['provider_id'] ?? '';
        if ($mboProviderId && $this->box17Qualifier() === 'DK') {
            return is_int($mboProviderId) || is_string($mboProviderId) ? $mboProviderId : '';
        }

        $ordererId = $this->encounterService->getOrderingProviderID($this->pid, $this->encounter_id);

        return is_int($ordererId) || is_string($ordererId) ? $ordererId : '';
    }

    /**
     * This enforces the X12 Basic Character Set. Page A2.
     *
     * @param string $str
     * @return string
     */
    public function x12Clean($str): string
    {
        return Preg::replace('/[^A-Z0-9!"\\&\'()+,\\-.\\/;?=@ ]/', '', strtoupper((string) $str));
    }

    /**
     * @param string $zip
     * @return string
     */
    public function x12Zip($zip): string
    {
        // this will take out anything non-numeric
        return Preg::replace('/[^0-9]/', '', (string) $zip);
    }

    /**
     * Digits for NM109. Edge whitespace is trimmed, then hyphens and spaces
     * are removed. Any other character blanks the value.
     */
    public function x12NpiDigits(string $npi): string
    {
        return self::npiDigits($npi);
    }

    /**
     * Digits for NM109. Edge whitespace is trimmed, then hyphens and spaces
     * are removed. Any other character blanks the value.
     */
    public static function npiDigits(string $npi): string
    {
        $npi = trim($npi);
        if (preg_match('/[^0-9 -]/', $npi) === 1) {
            return '';
        }

        return str_replace(['-', ' '], '', $npi);
    }

    /**
     * Make sure dates have no formatting and zero filled becomes blank
     * Handles date time stamp formats as well
     *
     * @param string|null $date_field
     * @return string
     */
    public function cleanDate($date_field)
    {
        $cleandate = str_replace('-', '', substr(($date_field ?? ''), 0, 10));

        if (substr_count($cleandate, '0') === 8) {
            $cleandate = '';
        }

        return ($cleandate);
    }

    public function loadPayerInfo(&$billrow)
    {
        global $sl_err;
        $encounter_date = substr((string) $this->encounter['date'], 0, 10);

        // Create the $payers array.  This contains data for all insurances
        // with the current one always at index 0, and the others in payment
        // order starting at index 1.
        //
        $this->payers = [];
        $this->payers[0] = [];
        $query = "SELECT * FROM insurance_data WHERE pid = ? AND
            (date <= ? OR date IS NULL) AND (date_end >= ? OR date_end IS NULL) ORDER BY type ASC, date DESC";
        $dres = sqlStatement($query, [$this->pid, $encounter_date, $encounter_date]);
        $prevtype = '';
        while ($drow = sqlFetchArray($dres)) {
            if (strcmp((string) $prevtype, (string) $drow['type']) == 0) {
                continue;
            }

            $prevtype = $drow['type'];
            // Very important to look at entries with a missing provider because
            // they indicate no insurance as of the given date.
            if (empty($drow['provider'])) {
                continue;
            }

            $ins = count($this->payers);
            if (
                (
                    $drow['provider'] == $billrow['payer_id']
                    || empty($billrow['payer_id'])
                )
                && empty($this->payers[0]['data'])
            ) {
                $ins = 0;
            }

            $crow = sqlQuery("SELECT * FROM insurance_companies WHERE id = ?", [$drow['provider']]);
            $orow = new InsuranceCompany($drow['provider']);
            $this->payers[$ins] = [];
            $this->payers[$ins]['data']    = $drow;
            $this->payers[$ins]['company'] = $crow;
            $this->payers[$ins]['object']  = $orow;
        }

        // if the claim was previously billed to another insurance
        // that has now been removed from the patient's insurance data
        // then we need to skip this for validation of the claim in the
        // billing manager so that it grabs a valid insurance
        if (empty($this->payers[0]['data'] ?? '')) {
            array_shift($this->payers);
        }

        // This kludge hands most cases of a rare ambiguous situation, where
        // the primary insurance company is the same as the secondary.  It seems
        // nobody planned for that!
        //
        for ($i = 1; $i < count($this->payers); ++$i) {
            if (
                $billrow['process_date'] &&
                $this->payers[0]['data']['provider'] == $this->payers[$i]['data']['provider']
            ) {
                $tmp = $this->payers[0];
                $this->payers[0] = $this->payers[$i];
                $this->payers[$i] = $tmp;
            }
        }

        $this->using_modifiers = true;

        // Get payment and adjustment details if there are any previous payers.
        //
        $this->invoice = [];
        if ($this->payerSequence() !== 'P') {
            $this->invoice = InvoiceSummary::arGetInvoiceSummary($this->pid, $this->encounter_id, true);
            // Secondary claims might not have modifiers in SQL-Ledger data.
            // In that case, note that we should not try to match on them.
            $this->using_modifiers = false;
            foreach ($this->invoice as $key => $trash) {
                if (strpos((string) $key, ':')) {
                    $this->using_modifiers = true;
                }
            }
        }
    }



    /**
     * Return an array of adjustments from the designated prior payer for the
     * designated procedure key (might be procedure:modifier), or for the claim
     * level.  For each adjustment give date, group code, reason code, amount.
     * Note this will include "patient responsibility" adjustments which are
     * not adjustments to OUR invoice, but they reduce the amount that the
     * insurance company pays.
     *
     * @return list<
     *   array{string, 'CO', non-empty-string, string}
     *   |array{non-falsy-string, 'PR', '1'|'2', string, mixed}
     * >
     */
    public function payerAdjustments($ins, $code = 'Claim'): array
    {
        $aadj = [];

        // If we have no modifiers stored in SQL-Ledger for this claim,
        // then we cannot use a modifier passed in with the key.
        $tmp = strpos((string) $code, ':');
        if ($tmp && !$this->using_modifiers) {
            $code = substr((string) $code, 0, $tmp);
        }

        // For payments, source always starts with "Ins" or "Pt".
        // Nonzero adjustment reason examples:
        //   Ins1 adjust code 42 (Charges exceed ... (obsolete))
        //   Ins1 adjust code 45 (Charges exceed your contracted/ legislated fee arrangement)
        //   Ins1 adjust code 97 (Payment is included in the allowance for another service/procedure)
        //   Ins1 adjust code A2 (Contractual adjustment)
        //   Ins adjust Ins1
        //   adjust code 45
        // Zero adjustment reason examples:
        //   Co-pay: 25.00
        //   Coinsurance: 11.46  (code 2)   Note: fix remits to identify insurance
        //   To deductible: 0.22 (code 1)   Note: fix remits to identify insurance
        //   To copay Ins1 (manual entry)
        //   To ded'ble Ins1 (manual entry)

        if (!empty($this->invoice[$code])) {
            $date = '';
            $deductible  = 0;
            $coinsurance = 0;
            $inslabel = ($this->payerSequence($ins) === 'S') ? 'Ins2' : 'Ins1';
            $insnumber = substr($inslabel, 3);

            // Compute this procedure's patient responsibility amount as of this
            // prior payer, which is the original charge minus all insurance
            // payments and "hard" adjustments up to this payer.
            $ptresp = $this->invoice[$code]['chg'] + $this->invoice[$code]['adj'] ?? '';
            foreach ($this->invoice[$code]['dtl'] as $key => $value) {
                // plv (from ar_activity.payer_type) exists to
                // indicate the payer level.
                if (isset($value['pmt']) && $value['pmt'] != 0) {
                    if ($value['plv'] > 0 && $value['plv'] <= $insnumber) {
                        $ptresp -= $value['pmt'];
                    }
                } elseif (isset($value['chg']) && trim(substr((string) $key, 0, 10))) {
                  // non-blank key indicates this is an adjustment and not a charge
                    if ($value['plv'] > 0 && $value['plv'] <= $insnumber) {
                        $ptresp += $value['chg']; // adjustments are negative charges
                    }
                }

                $msp = $value['msp'] ?? null; // record the reason for adjustment
            }

            if ($ptresp < 0) {
                $ptresp = 0; // we may be insane but try to hide it
            }

            // Main loop, to extract adjustments for this payer and procedure.
            foreach ($this->invoice[$code]['dtl'] as $key => $value) {
                $tmp = str_replace('-', '', trim(substr((string) $key, 0, 10)));
                if ($tmp) {
                    $date = $tmp;
                }

                if ($tmp && (($value['pmt'] ?? null) == 0)) { // not original charge and not a payment
                    $rsn = $value['rsn'];
                    $chg = 0 - $value['chg']; // adjustments are negative charges

                    $gcode = 'CO'; // default group code = contractual obligation
                    $rcode = '45'; // default reason code = max fee exceeded (code 42 is obsolete)

                    if (preg_match("/Ins adjust/i", (string) $rsn, $tmp)) {
                        // From manual post. Take the defaults.
                    } elseif (preg_match("/To copay/i", (string) $rsn, $tmp) && !$chg) {
                        $coinsurance = $ptresp; // from manual post
                        continue;
                    } elseif (preg_match("/To ded'ble/i", (string) $rsn, $tmp) && !$chg) {
                        $deductible = $ptresp; // from manual post
                        continue;
                    } elseif (preg_match("/copay: (\S+)/i", (string) $rsn, $tmp) && !$chg) {
                        $coinsurance = $tmp[1]; // from 835 as of 6/2007
                        continue;
                    } elseif (preg_match("/coins: (\S+)/i", (string) $rsn, $tmp) && !$chg) {
                        $coinsurance = $tmp[1]; // from 835 and manual post as of 6/2007
                        continue;
                    } elseif (preg_match("/dedbl: (\S+)/i", (string) $rsn, $tmp) && !$chg) {
                        $deductible = $tmp[1]; // from 835 and manual post as of 6/2007
                        continue;
                    } elseif (preg_match(EraAdjustmentMemo::PATIENT_RESPONSIBILITY_PATTERN, (string) $rsn, $tmp) && !$chg) {
                        continue; // from 835 as of 6/2007; with the reason code since 2026
                    } elseif (preg_match("/adjust code (\S+)/i", (string) $rsn, $tmp)) {
                        $rcode = $tmp[1]; // from 835
                    } elseif (preg_match("/$inslabel/i", (string) $rsn, $tmp)) {
                        // Take the defaults.
                    } elseif (preg_match('/Ins(\d)/i', (string) $rsn, $tmp) && $tmp[1] != $insnumber) {
                        continue; // it's for some other payer
                    } elseif ($insnumber == '1') {
                        if (preg_match("/Adjust code (\S+)/i", (string) $rsn, $tmp)) {
                            $rcode = $tmp[1]; // from 835
                        } elseif ($chg) {
                            // Other adjustments default to Ins1.
                        } elseif (
                            preg_match("/Co-pay: (\S+)/i", (string) $rsn, $tmp) ||
                            preg_match("/Coins: (\S+)/i", (string) $rsn, $tmp)
                        ) {
                            $coinsurance = 0 + $tmp[1]; // from 835 before 6/2007
                            continue;
                        } elseif (preg_match("/To deductible: (\S+)/i", (string) $rsn, $tmp)) {
                            $deductible = 0 + $tmp[1]; // from 835 before 6/2007
                            continue;
                        } else {
                            continue; // there is no adjustment amount
                        }
                    } else {
                        continue; // it's for primary and that's not us
                    }

                    if ($rcode == '42') {
                        $rcode = '45'; // reason 42 is obsolete
                    }

                    $aadj[] = [$date, $gcode, $rcode, sprintf('%.2f', $chg)];
                } // end if
            } // end foreach

            // If we really messed it up, at least avoid negative numbers.
            if ($coinsurance > $ptresp) {
                $coinsurance = $ptresp;
            }

            if ($deductible  > $ptresp) {
                $deductible  = $ptresp;
            }

            // Find out if this payer paid anything at all on this claim.  This will
            // help us allocate any unknown patient responsibility amounts.
            $thispaidanything = 0;
            foreach ($this->invoice as $codeval) {
                foreach ($codeval['dtl'] as $value) {
                    // plv exists to indicate the payer level.
                    if (isset($value['plv']) && $value['plv'] == $insnumber) {
                        $thispaidanything += $value['pmt'];
                    }
                }
            }

            // Allocate any unknown patient responsibility by guessing if the
            // deductible has been satisfied.
            if ($thispaidanything) {
                $coinsurance = $ptresp - $deductible;
            } else {
                $deductible = $ptresp - $coinsurance;
            }

            $deductible  = sprintf('%.2f', $deductible);
            $coinsurance = sprintf('%.2f', $coinsurance);

            if ($date && $deductible != 0) {
                $aadj[] = [$date, 'PR', '1', $deductible, $msp];
            }

            if ($date && $coinsurance != 0) {
                $aadj[] = [$date, 'PR', '2', $coinsurance, $msp];
            }
        } // end if

        return $aadj;
    }

  // Return date, total payments and total "hard" adjustments from the given
  // prior payer. If $code is specified then only that procedure key is
  // selected, otherwise it's for the whole claim.
  //
    public function payerTotals($ins, $code = ''): array
    {
        // If we have no modifiers stored in SQL-Ledger for this claim,
        // then we cannot use a modifier passed in with the key.
        $tmp = strpos((string) $code, ':');
        if ($tmp && !$this->using_modifiers) {
            $code = substr((string) $code, 0, $tmp);
        }

        $inslabel = ($this->payerSequence($ins) === 'S') ? 'Ins2' : 'Ins1';
        $insnumber = substr($inslabel, 3);
        $paytotal = 0;
        $adjtotal = 0;
        $date = '';
        foreach ($this->invoice as $codekey => $codeval) {
            if ($code && strcmp((string) $codekey, (string) $code) != 0) {
                continue;
            }

            foreach ($codeval['dtl'] as $key => $value) {
                // plv (from ar_activity.payer_type) exists to
                // indicate the payer level.
                if (isset($value['plv']) && $value['plv'] == $insnumber) {
                    if (!$date) {
                        $date = str_replace('-', '', trim(substr((string) $key, 0, 10)));
                    }

                    $paytotal += $value['pmt'];
                }
            }

            $aarr = $this->payerAdjustments($ins, $codekey);
            foreach ($aarr as $a) {
                if (strcmp((string) $a[1], 'PR') != 0) {
                    $adjtotal += $a[3];
                }

                if (!$date) {
                    $date = $a[0];
                }
            }
        }

        return [$date, sprintf('%.2f', $paytotal), sprintf('%.2f', $adjtotal)];
    }

  // Return the amount already paid by the patient.
  //
    public function patientPaidAmount()
    {
        // For primary claims $this->invoice is not loaded, so get the co-pay
        // from the ar_activity table instead.
        if (empty($this->invoice)) {
            return $this->copay;
        }

        //
        $amount = 0;
        foreach ($this->invoice as $codeval) {
            foreach ($codeval['dtl'] as $value) {
                $value['pmt'] ??= 0;

                if (empty($value['plv'])) { // 0 indicates patient
                    $amount += $value['pmt'];
                }
            }
        }

        return sprintf('%.2f', $amount);
    }

  // Return invoice total, including adjustments but not payments.
  //
    public function invoiceTotal(): string
    {
        $amount = 0;
        foreach ($this->invoice as $codeval) {
            $amount += $codeval['chg'];
        }

        return sprintf('%.2f', $amount);
    }

  // Number of procedures in this claim.
    public function procCount(): int
    {
        return is_array($this->procs) ? count($this->procs) : 0;
    }

  // Number of payers for this claim. Ranges from 1 to 3.
    public function payerCount(): int
    {
        return is_array($this->payers) ? count($this->payers) : 0;
    }

    public function x12gsversionstring(): string
    {
        return Claim::X12_VERSION;
    }

    /**
     * The partner's sender ID as entered. ISA06 is fixed width: pad it there.
     */
    public function x12_sender_id(): string
    {
        $id = $this->x12_partner['x12_sender_id'] ?? '';
        return is_string($id) ? trim($id) : '';
    }

    public function x12gs03()
    {
       /*
      * GS03: Application Receiver's Code
      * Code Identifying Party Receiving Transmission
      *
      * In most cases, the ISA08 and GS03 are the same. However
      *
      * In some clearing houses ISA08 and GS03 are different
      * Therefore if the x12_gs03 segment is explicitly specified we use that value,
      * otherwise we simply use the same receiver ID as specified for ISA03
        */
        if (!empty($this->x12_partner['x12_gs03'])) {
            return $this->x12_partner['x12_gs03'];
        }

        return ($this->x12_partner['x12_receiver_id'] ?? '');
    }

// ***MS Add - since we are a TPA we need to include this
    public function x12_submitter_name()
    {
        if (!OEGlobalsBag::getInstance()->getBoolean('gen_x12_based_on_ins_co')) {
            return false;
        }
        return $this->x12Clean(trim($this->x12_partner['x12_submitter_name']  ?? ''));
    }

    /**
     * The partner's receiver ID as entered. ISA08 is fixed width: pad it there.
     */
    public function x12gsreceiverid(): string
    {
        $id = $this->x12_partner['x12_receiver_id'] ?? '';
        return is_string($id) ? trim($id) : '';
    }

    public function x12gsisa05()
    {
        return ($this->x12_partner['x12_isa05'] ?? '');
    }

    public function x12gsisa01()
    {
        return ($this->x12_partner['x12_isa01'] ?? '');
    }

    public function x12gsisa02()
    {
        return ($this->x12_partner['x12_isa02'] ?? '');
    }

    public function x12gsisa03()
    {
        return ($this->x12_partner['x12_isa03'] ?? '');
    }
    public function x12gsisa04()
    {
        return ($this->x12_partner['x12_isa04'] ?? '');
    }

    public function x12gsisa07()
    {
        return ($this->x12_partner['x12_isa07'] ?? '');
    }

    public function x12gsisa14()
    {
        return ($this->x12_partner['x12_isa14'] ?? '');
    }

    public function x12gsisa15()
    {
        return ($this->x12_partner['x12_isa15'] ?? '');
    }

    public function x12gsgs02()
    {
        $tmp = ($this->x12_partner['x12_gs02'] ?? '');
        if ($tmp === '') {
            $tmp = ($this->x12_partner['x12_sender_id'] ?? '');
        }

        return $tmp;
    }

    public function x12gsper06()
    {
        return $this->x12_partner['x12_per06'];
    }

    /**
     * @return string
     */
    public function cliaCode(): string
    {
        return $this->x12Clean(trim((string) $this->facility['domain_identifier']));
    }

    /**
     * The service facility's FDA (MQSA) mammography certification number, for 837P loop 2300
     * REF*EW. Empty unless the facility has one and the claim bills a mammogram.
     */
    public function mammographyCertNumber(): string
    {
        $facility = $this->facility;
        $number = is_array($facility) ? ($facility['mammography_cert_number'] ?? '') : '';
        if (!is_string($number) || !$this->hasMammography()) {
            return '';
        }
        // Trimmed after cleaning: a value of only characters X12 does not allow leaves nothing to send.
        return trim($this->x12Clean($number));
    }

    /**
     * Whether the claim bills a laboratory service: a line whose code is in the Laboratory service
     * category (Admin > Codes). The 837P wants the billing facility's CLIA number (loop 2300 REF*X4)
     * on a claim that bills a CLIA-covered laboratory service, and the site says which codes those are.
     */
    public function hasLabService(): bool
    {
        $procs = is_array($this->procs) ? $this->procs : [];
        foreach (array_keys($procs) as $prockey) {
            if ($this->cptIsInCategory((int) $prockey, self::LABORATORY_CATEGORY)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether a service line is a screening or diagnostic mammogram or breast tomosynthesis,
     * the exams a facility needs an FDA certificate to do.
     */
    public function hasMammography(): bool
    {
        $procs = $this->procs;
        if (!is_array($procs)) {
            return false;
        }
        foreach ($procs as $proc) {
            $code = is_array($proc) ? ($proc['code'] ?? '') : '';
            if (is_string($code) && in_array(strtoupper(trim($code)), self::MAMMOGRAPHY_CODES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return string
     */
    public function billingFacilityName(): string
    {
        return $this->x12Clean(trim((string) $this->billing_facility['name']));
    }

    /**
     * @return string
     */
    public function billingFacilityStreet(): string
    {
        return $this->x12Clean(trim((string) $this->billing_facility['street']));
    }

    /**
     * @return string
     */
    public function billingFacilityCity(): string
    {
        return $this->x12Clean(trim((string) $this->billing_facility['city']));
    }

    /**
     * @return string
     */
    public function billingFacilityState(): string
    {
        return $this->x12Clean(trim((string) $this->billing_facility['state']));
    }

    /**
     * @return string
     */
    public function billingFacilityZip(): string
    {
        return $this->x12Zip($this->billing_facility['postal_code']);
    }

    /**
     * Whether the 837P sends a pay-to address (loop 2010AB): the billing facility has a
     * mailing address and it differs from the physical address sent for the billing
     * provider (loop 2010AA). 2010AB is only for a payment address that differs from
     * the billing provider's.
     */
    public function hasPayToAddress(): bool
    {
        return self::mailingAddressDiffers(is_array($this->billing_facility) ? $this->billing_facility : []);
    }

    /**
     * The billing facility's mailing address, sent as the 837P pay-to address.
     */
    public function payToFacilityStreet(): string
    {
        return $this->x12Clean($this->billingFacilityMailField('mail_street'));
    }

    public function payToFacilityStreet2(): string
    {
        return $this->x12Clean($this->billingFacilityMailField('mail_street2'));
    }

    public function payToFacilityCity(): string
    {
        return $this->x12Clean($this->billingFacilityMailField('mail_city'));
    }

    public function payToFacilityState(): string
    {
        return $this->x12Clean($this->billingFacilityMailField('mail_state'));
    }

    public function payToFacilityZip(): string
    {
        return $this->x12Zip($this->billingFacilityMailField('mail_zip'));
    }

    /**
     * One text column from a facility row. Empty when the row or the column is missing.
     */
    private function facilityText(mixed $facility, string $column): string
    {
        if (!is_array($facility)) {
            return '';
        }
        $value = $facility[$column] ?? null;
        if (!is_string($value)) {
            return '';
        }

        return trim($value);
    }

    private function billingFacilityMailField(string $field): string
    {
        return $this->facilityText($this->billing_facility, $field);
    }

    /**
     * Whether a facility row has a mailing address that differs from its physical address.
     *
     * Streets compare without case, punctuation or extra spaces (mailing street and
     * street2 together against the physical street). ZIP codes compare as digits, and a
     * 5-digit ZIP matches a ZIP+4 that starts with it.
     *
     * @param array<mixed> $facility row from the facility table
     */
    private static function mailingAddressDiffers(array $facility): bool
    {
        $field = static fn (string $key): string => is_string($facility[$key] ?? null) ? trim($facility[$key]) : '';
        $words = static fn (string $value): string => trim((string) preg_replace(
            '/\s+/',
            ' ',
            (string) preg_replace('/[^A-Z0-9 ]/', ' ', strtoupper($value))
        ));
        $digits = static fn (string $value): string => (string) preg_replace('/\D/', '', $value);

        if ($field('mail_street') === '') {
            return false;
        }
        $mailZip = $digits($field('mail_zip'));
        $physicalZip = $digits($field('postal_code'));
        $sameZip = $mailZip === $physicalZip
            || (strlen($mailZip) === 5 && str_starts_with($physicalZip, $mailZip))
            || (strlen($physicalZip) === 5 && str_starts_with($mailZip, $physicalZip));

        return !(
            $words($field('mail_street') . ' ' . $field('mail_street2')) === $words($field('street'))
            && $words($field('mail_city')) === $words($field('city'))
            && $words($field('mail_state')) === $words($field('state'))
            && $sameZip
        );
    }

    /**
     * Postal code stored for the billing facility, before digit reduction.
     */
    public function billingFacilityPostalCode(): string
    {
        return $this->facilityText($this->billing_facility, 'postal_code');
    }

    /**
     * Country stored for the billing facility. Empty when the row has none.
     */
    public function billingFacilityCountry(): string
    {
        return $this->facilityText($this->billing_facility, 'country_code');
    }

    /**
     * @return string
     */
    public function billingFacilityETIN(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', $this->billing_facility['federal_ein'])));
    }

    /**
     * @return string
     */
    public function billingFacilityNPI(): string
    {
        return $this->x12Clean($this->x12NpiDigits((string) $this->billing_facility['facility_npi']));
    }

    /**
     * @return string
     */
    public function billingFacilityTaxonomy(): string
    {
        return $this->x12Clean(trim($this->billing_facility['facility_taxonomy'] ?? ''));
    }

    public function federalIdType()
    {
        if ($this->billing_facility['tax_id_type']) {
            return $this->billing_facility['tax_id_type'];
        }

        return null;
    }

  # The billing facility and the patient must both accept for this to return true.
    public function billingFacilityAssignment($ins = 0)
    {
        $tmp = strtoupper($this->payers[$ins]['data']['accept_assignment'] ?? '');
        if (strcmp($tmp, 'FALSE') == 0) {
            return '0';
        }

        return !empty($this->billing_facility['accepts_assignment']);
    }

    public function billingContactName(): string
    {
        if (!$this->x12_submitter_name()) {
            return $this->x12Clean(trim((string) $this->billing_facility['attn']));
        }

        $query = "SELECT fname, lname FROM users WHERE id = ?";
        $ores = sqlQuery($query, [$this->x12_partner['x12_submitter_id'] ?? '']);
        return $this->x12Clean(trim($ores['fname'] ?? '')) . " " . $this->x12Clean(trim($ores['lname'] ?? ''));
    }

    public function billingContactPhone(): string
    {
        if (!$this->x12_submitter_name()) {
            $tmp_phone = $this->x12Clean(trim((string) $this->billing_facility['phone']));
        } else {
            $query = "SELECT phonew1 FROM users WHERE id = ?";
            $ores = sqlQuery($query, [$this->x12_partner['x12_submitter_id'] ?? '']);
            $tmp_phone = $this->x12Clean(trim($ores['phonew1'] ?? ''));
        }

        if (
            preg_match(
                "/([2-9]\d\d)\D*(\d\d\d)\D*(\d\d\d\d)/",
                $tmp_phone,
                $tmp
            )
        ) {
            return $tmp[1] . $tmp[2] . $tmp[3];
        }

        return '';
    }

    public function billingContactEmail(): string
    {
        if (!$this->x12_submitter_name()) {
            return $this->x12Clean(trim($this->billing_facility['email'] ?? ''));
        }

        $query = "SELECT email FROM users WHERE id = ?";
        $ores = sqlQuery($query, [$this->x12_partner['x12_submitter_id'] ?? '']);
        return $this->x12Clean(trim($ores['email'] ?? ''));
    }

    /**
     * @return string
     */
    public function billingIdCode(): string
    {
        if (!$this->x12_submitter_name()) {
            return $this->x12Clean($this->x12_sender_id());
        }

        $query = "SELECT federaltaxid FROM users WHERE id = ?";
        $ores = sqlQuery($query, [$this->x12_partner['x12_submitter_id'] ?? '']);
        return $this->x12Clean(trim($ores['federaltaxid'] ?? ''));
    }

    /**
     * @return string
     */
    public function facilityName(): string
    {
        return $this->x12Clean(trim((string) $this->facility['name']));
    }

    /**
     * @return string
     */
    public function facilityStreet(): string
    {
        return $this->x12Clean(trim((string) $this->facility['street']));
    }

    /**
     * @return string
     */
    public function facilityCity(): string
    {
        return $this->x12Clean(trim((string) $this->facility['city']));
    }

    /**
     * @return string
     */
    public function facilityState(): string
    {
        return $this->x12Clean(trim((string) $this->facility['state']));
    }

    /**
     * @return string
     */
    public function facilityZip(): string
    {
        return $this->x12Zip($this->facility['postal_code']);
    }

    /**
     * Postal code stored for the service facility, before digit reduction.
     */
    public function facilityPostalCode(): string
    {
        return $this->facilityText($this->facility, 'postal_code');
    }

    /**
     * Country stored for the service facility. Empty when the row has none.
     */
    public function facilityCountry(): string
    {
        return $this->facilityText($this->facility, 'country_code');
    }

    /**
     * @return string
     */
    public function facilityETIN(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', $this->facility['federal_ein'])));
    }

    /**
     * @return string
     */
    public function facilityNPI(): string
    {
        return $this->x12Clean($this->x12NpiDigits((string) $this->facility['facility_npi']));
    }

    public function facilityPOS(): string
    {
        if ($this->encounter['pos_code']) {
            return sprintf('%02d', trim((string) $this->encounter['pos_code']));
        }

        return sprintf('%02d', trim((string) $this->facility['pos_code']));
    }

    /**
     * @return list<string>
     */
    public function getPlaceOfServiceValidationMessages(): array
    {
        $encounterId = $this->encounter_id;
        if (!is_int($encounterId) && !is_string($encounterId)) {
            throw new \UnexpectedValueException('Claim encounter ID must be an integer or string.');
        }

        return self::buildPlaceOfServiceValidationMessages(
            is_array($this->encounter) ? ($this->encounter['pos_code'] ?? null) : null,
            is_array($this->facility) ? ($this->facility['pos_code'] ?? null) : null,
            $encounterId
        );
    }

    /**
     * @return list<string>
     */
    public static function buildPlaceOfServiceValidationMessages(
        mixed $encounterPOS,
        mixed $facilityPOS,
        int|string $encounterId
    ): array {
        $rawEncounterPOS = $encounterPOS;
        $encounterPOS = self::normalizePlaceOfService($encounterPOS);
        $facilityPOS = self::normalizePlaceOfService($facilityPOS);

        if ($encounterPOS === null && $facilityPOS === null) {
            return [
                "*** Error: Encounter $encounterId POS is not set and service facility POS is not set; "
                . "set POS on the encounter or for the service facility under Admin > Facilities."
            ];
        }

        if (
            $encounterPOS === null
            && (is_string($rawEncounterPOS) || is_int($rawEncounterPOS))
            && (bool) $rawEncounterPOS
        ) {
            return [
                "*** Error: Encounter $encounterId POS is not set; clear its placeholder "
                . "to use the service facility POS, or set a valid encounter POS."
            ];
        }

        $claimPOS = $encounterPOS ?? $facilityPOS;
        if ($claimPOS === '01' && $facilityPOS !== '01') {
            return [
                "*** Warning: Encounter $encounterId uses POS 01 (Pharmacy), but the service facility POS is "
                . ($facilityPOS ?? 'not set')
                . "; check the encounter POS or Admin > Facilities."
            ];
        }

        if ($encounterPOS !== null && $encounterPOS !== $facilityPOS) {
            return [
                "*** Warning: Encounter $encounterId POS $encounterPOS differs from service facility POS "
                . ($facilityPOS ?? 'not set')
                . "; check the encounter POS or Admin > Facilities."
            ];
        }

        return [];
    }

    private static function normalizePlaceOfService(mixed $posCode): ?string
    {
        if (!is_string($posCode) && !is_int($posCode)) {
            return null;
        }

        $posCode = trim((string) $posCode);
        if ($posCode === '' || (ctype_digit($posCode) && ltrim($posCode, '0') === '')) {
            return null;
        }

        return ctype_digit($posCode) ? str_pad($posCode, 2, '0', STR_PAD_LEFT) : $posCode;
    }

    /**
     * @return string
     */
    public function facilityTaxonomy(): string
    {
        return $this->x12Clean(trim($this->facility['facility_taxonomy'] ?? ''));
    }

    /**
     * @return string
     */
    public function clearingHouseName(): string
    {
        return $this->x12Clean(trim($this->x12_partner['name'] ?? ''));
    }

    /**
     * @return string
     */
    public function clearingHouseETIN(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', ($this->x12_partner['id_number'] ?? ''))));
    }

    /**
     * @return string
     */
    public function providerNumberType($prockey = -1)
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->insurance_numbers : $this->procs[$prockey]['insurance_numbers'];
        return ($tmp['provider_number_type'] ?? '');
    }

    /**
     * @return string
     */
    public function providerNumber($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->insurance_numbers : $this->procs[$prockey]['insurance_numbers'];
        return $this->x12Clean(trim(str_replace('-', '', ($tmp['provider_number'] ?? ''))));
    }

    /**
     * @return string
     */
    public function providerGroupNumber($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->insurance_numbers : $this->procs[$prockey]['insurance_numbers'];
        return $this->x12Clean(trim(str_replace('-', '', ($tmp['group_number'] ?? ''))));
    }

  // Returns 'P', 'S' or 'T'.
  //
    public function payerSequence($ins = 0): string
    {
        return strtoupper(substr(($this->payers[$ins]['data']['type'] ?? ''), 0, 1));
    }

  // Returns the HIPAA code of the patient-to-subscriber relationship.
  //
    public function insuredRelationship($ins = 0): string
    {
        $tmp = strtolower(($this->payers[$ins]['data']['subscriber_relationship'] ?? ''));
        if (strcmp($tmp, 'self') == 0) {
            return '18';
        }

        if (strcmp($tmp, 'spouse') == 0) {
            return '01';
        }

        if (strcmp($tmp, 'child') == 0) {
            return '19';
        }

        if (strcmp($tmp, 'other') == 0) {
            return 'G8';
        }

        return $tmp; // should not happen
    }

    public function insuredTypeCode($ins = 0)
    {
        if (strcmp((string) $this->claimType($ins), 'MB') == 0 && $this->payerSequence($ins) !== 'P') {
            return $this->payers[$ins]['data']['policy_type'];
        }

        return '';
    }

    /**
     * Whether SBR05 will go out empty where the 837 requires it: Medicare Part B as a payer
     * other than primary, with no Secondary Medicare Type on the policy.
     */
    public function secondaryMedicareTypeMissing(int $ins = 0): bool
    {
        return $this->claimType($ins) === 'MB'
            && $this->payerSequence($ins) !== 'P'
            && in_array($this->insuredTypeCode($ins), ['', null], true);
    }

  // Is the patient also the subscriber?
  //
    public function isSelfOfInsured($ins = 0): bool
    {
        $tmp = strtolower($this->payers[$ins]['data']['subscriber_relationship'] ?? '');
        return (strcmp($tmp, 'self') == 0);
    }

    /**
     * @return string
     */
    public function planName($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['plan_name'] ?? ''));
    }

    /**
     * @return string
     */
    public function policyNumber($ins = 0): string
    {
 // "ID"
        return $this->x12Clean(trim($this->payers[$ins]['data']['policy_number'] ?? ''));
    }

    /**
     * @return string
     */
    public function groupNumber($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['group_number'] ?? ''));
    }

    /**
     * @return string
     */
    public function groupName($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['subscriber_employer'] ?? ''));
    }

  // Claim types are:
  // 16 Other HCFA
  // MB Medicare Part B
  // MC Medicaid
  // CH ChampUSVA
  // CH ChampUS
  // BL Blue Cross Blue Shield
  // 16 FECA
  // 09 Self Pay
  // 10 Central Certification
  // 11 Other Non-Federal Programs
  // 12 Preferred Provider Organization (PPO)
  // 13 Point of Service (POS)
  // 14 Exclusive Provider Organization (EPO)
  // 15 Indemnity Insurance
  // 16 Health Maintenance Organization (HMO) Medicare Risk
  // AM Automobile Medical
  // CI Commercial Insurance Co.
  // DS Disability
  // HM Health Maintenance Organization
  // LI Liability
  // LM Liability Medical
  // OF Other Federal Program
  // TV Title V
  // VA Veterans Administration Plan
  // WC Workers Compensation Health Plan
  // ZZ Mutually Defined
  //
    public function claimType($ins = 0)
    {
        if (empty($this->payers[$ins]['object'])) {
            return '';
        }

        return $this->payers[$ins]['object']->get_ins_claim_type();
    }

    public function claimTypeRaw($ins = 0)
    {
        if (empty($this->payers[$ins]['object'])) {
            return 0;
        }

        return $this->payers[$ins]['object']->get_ins_type_code();
    }

    /**
     * @return string
     */
    public function insuredLastName($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['subscriber_lname'] ?? ''));
    }

    /**
     * @return string
     */
    public function insuredFirstName($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['subscriber_fname'] ?? ''));
    }

    /**
     * @return string
     */
    public function insuredMiddleName($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['subscriber_mname'] ?? ''));
    }

    /**
     * @return string
     */
    public function insuredStreet($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['subscriber_street'] ?? ''));
    }

    /**
     * @return string
     */
    public function insuredCity($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['subscriber_city'] ?? ''));
    }

    /**
     * @return string
     */
    public function insuredState($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['data']['subscriber_state'] ?? ''));
    }

    /**
     * @return string
     */
    public function insuredZip($ins = 0): string
    {
        return $this->x12Zip($this->payers[$ins]['data']['subscriber_postal_code'] ?? '');
    }

    public function insuredPhone($ins = 0): string
    {
        if (
            preg_match(
                "/([2-9]\d\d)\D*(\d\d\d)\D*(\d\d\d\d)/",
                ($this->payers[$ins]['data']['subscriber_phone'] ?? ''),
                $tmp
            )
        ) {
            return $tmp[1] . $tmp[2] . $tmp[3];
        }

        return '';
    }

    public function insuredDOB($ins = 0)
    {
        return str_replace('-', '', ($this->payers[$ins]['data']['subscriber_DOB'] ?? ''));
    }

    public function insuredSex($ins = 0): string
    {
        return strtoupper(substr(($this->payers[$ins]['data']['subscriber_sex'] ?? ''), 0, 1));
    }

    /**
     * @return string
     */
    public function payerName($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['company']['name'] ?? ''));
    }

    /**
     * @return string
     */
    public function payerAttn($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['company']['attn'] ?? ''));
    }

    /**
     * @return string
     */
    public function payerStreet($ins = 0): string
    {
        if (empty($this->payers[$ins]['object'])) {
            return '';
        }

        $tmp = $this->payers[$ins]['object'];
        $tmp = $tmp->get_address();
        return $this->x12Clean(trim((string) $tmp->get_line1()));
    }

    /**
     * @return string
     */
    public function payerCity($ins = 0): string
    {
        if (empty($this->payers[$ins]['object'])) {
            return '';
        }

        $tmp = $this->payers[$ins]['object'];
        $tmp = $tmp->get_address();
        return $this->x12Clean(trim((string) $tmp->get_city()));
    }

    /**
     * @return string
     */
    public function payerState($ins = 0): string
    {
        if (empty($this->payers[$ins]['object'])) {
            return '';
        }

        $tmp = $this->payers[$ins]['object'];
        $tmp = $tmp->get_address();
        return $this->x12Clean(trim((string) $tmp->get_state()));
    }

    /**
     * @return string
     */
    public function payerZip($ins = 0): string
    {
        if (empty($this->payers[$ins]['object'])) {
            return '';
        }

        $tmp = $this->payers[$ins]['object'];
        $tmp = $tmp->get_address();
        return $this->x12Zip($tmp->get_zip());
    }

    /**
     * Whether the payer (the insurance company of the given level) has an address complete enough for the
     * 837P payer N3/N4 segments (loops 2010BB and 2330B): a street, a city, a state and a 5 or 9 digit ZIP.
     * A segment without data elements is invalid X12, so the generator leaves the pair out when this is false.
     */
    public function hasPayerAddress(int $ins = 0): bool
    {
        return $this->payerStreet($ins) !== ''
            && $this->payerCity($ins) !== ''
            && $this->payerState($ins) !== ''
            && in_array(strlen($this->payerZip($ins)), [5, 9], true);
    }

    /**
     * @return string
     */
    public function payerID($ins = 0): string
    {
        return $this->x12Clean(trim($this->payers[$ins]['company']['cms_id'] ?? ''));
    }

    /**
     * @return string
     */
    public function payerAltID($ins = 0): string
    {
        return $this->x12Clean(trim((string) $this->payers[$ins]['company']['alt_cms_id']));
    }

    /**
     * @return string
     */
    public function patientLastName(): string
    {
        return $this->x12Clean(trim((string) $this->patient_data['lname']));
    }

    /**
     * @return string
     */
    public function patientFirstName(): string
    {
        return $this->x12Clean(trim((string) $this->patient_data['fname']));
    }

    /**
     * @return string
     */
    public function patientMiddleName(): string
    {
        return $this->x12Clean(trim((string) $this->patient_data['mname']));
    }

    /**
     * @return string
     */
    public function patientStreet(): string
    {
        return $this->x12Clean(trim((string) $this->patient_data['street']));
    }

    /**
     * @return string
     */
    public function patientCity(): string
    {
        return $this->x12Clean(trim((string) $this->patient_data['city']));
    }

    /**
     * @return string
     */
    public function patientState(): string
    {
        return $this->x12Clean(trim((string) $this->patient_data['state']));
    }

    /**
     * @return string
     */
    public function patientZip(): string
    {
        return $this->x12Zip($this->patient_data['postal_code']);
    }

    public function patientPhone(): string
    {
        $ptphone = $this->patient_data['phone_home'];
        if (!$ptphone) {
            $ptphone = $this->patient_data['phone_biz'];
        }

        if (!$ptphone) {
            $ptphone = $this->patient_data['phone_cell'];
        }

        $parsed = PhoneNumber::tryParse((string) $ptphone);
        return $parsed?->isPossible() ? ($parsed->getNationalDigits() ?? '') : '';
    }

    public function patientDOB()
    {
        return str_replace('-', '', $this->patient_data['DOB']);
    }

    public function patientSex(): string
    {
        return strtoupper(substr((string) $this->patient_data['sex'], 0, 1));
    }

  // Patient Marital Status: M = Married, S = Single, or something else.
    public function patientStatus(): string
    {
        return strtoupper(substr((string) $this->patient_data['status'], 0, 1));
    }

    /**
     * This should be UNEMPLOYED, STUDENT, PT STUDENT, or anything else to
     * indicate employed.
     */
    public function patientOccupation(): string
    {
        return strtoupper($this->x12Clean(trim((string) $this->patient_data['occupation'])));
    }

    /**
     * @return string
     */
    public function cptCode($prockey): string
    {
        return $this->x12Clean(trim((string) $this->procs[$prockey]['code']));
    }

    public function cptModifier($prockey): string
    {
        // Split on the colon or space and clean each modifier
        $mods = [];
        $cln_mods = [];
        $mods = preg_split("/[: ]/", trim((string) $this->procs[$prockey]['modifier']));
        foreach ($mods as $mod) {
            $cln_mods[] = $this->x12Clean($mod);
        }

        return (implode(':', $cln_mods));
    }

    /**
     * @return string
     */
    public function cptNotecodes($prockey): string
    {
        return $this->x12Clean(trim((string) $this->procs[$prockey]['notecodes']));
    }

    /**
     * The service line's billing.id, sent as the line item control number (REF*6R, loop 2400)
     * so that an 835 can name the line it pays.
     *
     * @return string empty when the line has no usable id
     */
    public function lineItemControlNumber(int $prockey): string
    {
        $procs = $this->procs;
        $row = is_array($procs) ? ($procs[$prockey] ?? null) : null;
        $id = is_array($row) ? ($row['id'] ?? null) : null;
        if (is_int($id) || (is_string($id) && ctype_digit($id))) {
            return (string) $id;
        }

        return '';
    }

    /**
     * Returns the procedure code, followed by ":modifier" if there is one.
     *
     * @return string
     */
    public function cptKey($prockey): string
    {
        $tmp = $this->cptModifier($prockey);
        return $this->cptCode($prockey) . ($tmp ? ":$tmp" : "");
    }

    /**
     * @return string
     */
    public function cptCharges($prockey): string
    {
        return $this->x12Clean(trim((string) $this->procs[$prockey]['fee']));
    }

    /**
     * Whether the claim log should warn that the procedure line has no charge: its fee is
     * 0.00 or empty, and its code is not in the Quality Measures service category, where a
     * code billed for reporting only belongs.
     */
    public function cptLacksCharge(int $prockey): bool
    {
        return NoChargeLine::hasNoCharge($this->cptCharges($prockey)) && !$this->cptIsQualityMeasure($prockey);
    }

    /**
     * Whether the procedure line's code is in the Quality Measures service category. A code
     * can have a row per modifier: any of them in the category counts.
     */
    private function cptIsQualityMeasure(int $prockey): bool
    {
        return $this->cptIsInCategory($prockey, NoChargeLine::QUALITY_MEASURES_CATEGORY);
    }

    /**
     * Whether the procedure line's code is in the given Service Category (the codes.superbill column).
     * A code can have a row per modifier: any of them in the category counts.
     */
    private function cptIsInCategory(int $prockey, string $category): bool
    {
        $procs = is_array($this->procs) ? $this->procs : [];
        $proc = $procs[$prockey] ?? null;
        if (!is_array($proc)) {
            return false;
        }
        $codeType = $proc['code_type'] ?? null;
        $code = $proc['code'] ?? null;
        if (!is_string($codeType) || !is_string($code)) {
            return false;
        }

        return ServiceCategory::hasCode($category, $codeType, $code);
    }

    /**
     * @return string
     */
    public function cptUnits($prockey): string
    {
        if (empty($this->procs[$prockey]['units'])) {
            return '1';
        }

        return $this->x12Clean(trim((string) $this->procs[$prockey]['units']));
    }

    /**
     * NDC drug ID.
     *
     * @return string
     */
    public function cptNDCID($prockey): string
    {
        $ndcinfo = $this->procs[$prockey]['ndc_info'];
        if (preg_match('/^N4(\S+)\s+(\S\S)(.*)/', $ndcinfo ?? '', $tmp)) {
            $ndc = $tmp[1];
            if (preg_match('/^(\d+)-(\d+)-(\d+)$/', $ndc, $tmp)) {
                return sprintf('%05d%04d%02d', $tmp[1], $tmp[2], $tmp[3]);
            }

            return $this->x12Clean($ndc); // format is bad but return it anyway
        }

        return '';
    }

    /**
     * NDC drug unit of measure code.
     *
     * @return string
     */
    public function cptNDCUOM($prockey): string
    {
        $ndcinfo = $this->procs[$prockey]['ndc_info'];
        if (preg_match('/^N4(\S+)\s+(\S\S)(.*)/', (string) $ndcinfo, $tmp)) {
            return $this->x12Clean($tmp[2]);
        }

        return '';
    }

    /**
     * NDC drug number of units.
     *
     * @return string
     */
    public function cptNDCQuantity($prockey): string
    {
        $ndcinfo = $this->procs[$prockey]['ndc_info'];
        if (preg_match('/^N4(\S+)\s+(\S\S)(.*)/', (string) $ndcinfo, $tmp)) {
            return $this->x12Clean(ltrim($tmp[3], '0'));
        }

        return '';
    }

    // Not Otherwise Classified codes require a description on the SV1 line after the modifiers
    public function cptNOC($prockey): bool
    {
        return in_array($this->cptCode($prockey), Claim::NOC_CODES, true);
    }

    /**
     * @return string
     */
    public function cptDescription($prockey): string
    {
        return $this->x12Clean($this->procs[$prockey]['code_text']);
    }

    /**
     * @return string
     */
    public function onsetDate()
    {
        return $this->cleanDate($this->encounter['onset_date']);
    }

    public function onsetDateValid(): bool
    {
        return $this->onsetDate() !== '';
    }

    public function serviceDate(): string
    {
        return str_replace('-', '', substr((string) $this->encounter['date'], 0, 10));
    }

    /**
     * @return string
     */
    public function priorAuth(): string
    {
        return $this->x12Clean(trim($this->billing_options['prior_auth_number'] ?? ''));
    }

    public function isRelatedEmployment(): bool
    {
        return !empty($this->billing_options['employment_related']);
    }

    public function isRelatedAuto(): bool
    {
        return !empty($this->billing_options['auto_accident']);
    }

    public function isRelatedOther(): bool
    {
        return !empty($this->billing_options['other_accident']);
    }

    /**
     * @return string
     */
    public function autoAccidentState(): string
    {
        return $this->x12Clean(trim((string) $this->billing_options['accident_state']));
    }

    /**
     * CLM10 (patient signature source code) and CLM11 (related causes) for the
     * end of the 837P CLM segment, each with its separator. CLM10 is "P"
     * (signature generated by the provider) for workers' comp claims only; on
     * other claims it would state that the patient wasn't present. CLM11-1 and
     * CLM11-2 carry up to two causes (EM, AA, OA in that order), and CLM11-4
     * carries the auto accident state, which the TR3 requires when either
     * cause is AA. Empty trailing elements are left out, so a claim with no
     * related cause ends at CLM09.
     */
    public function x12SignatureAndRelatedCauses(): string
    {
        $employment = $this->isRelatedEmployment();
        $auto = $this->isRelatedAuto();
        $causes = array_keys(array_filter(['EM' => $employment, 'AA' => $auto, 'OA' => $this->isRelatedOther()]));
        if ($causes === []) {
            return '';
        }
        // AA always lands in CLM11-1 or CLM11-2: only EM can come before it.
        $components = [$causes[0], $causes[1] ?? ''];
        $state = $auto ? $this->autoAccidentState() : '';
        if ($state !== '') {
            // CLM11-3 isn't used in the 837P.
            $components[] = '';
            $components[] = $state;
        }
        return '*' . ($employment ? 'P' : '') . '*' . rtrim(implode(':', $components), ':');
    }

    public function isUnableToWork(): bool
    {
        return !empty($this->billing_options['is_unable_to_work']);
    }

    /**
     * @return string
     */
    public function offWorkFrom()
    {
        return $this->cleanDate($this->billing_options['off_work_from']);
    }

    /**
     * @return string
     */
    public function offWorkTo()
    {
        return $this->cleanDate($this->billing_options['off_work_to']);
    }

    public function isHospitalized(): bool
    {
        return !empty($this->billing_options['is_hospitalized']);
    }

    /**
     * @return string
     */
    public function hospitalizedFrom()
    {
        return $this->cleanDate($this->billing_options['hospitalization_date_from']);
    }

    public function hospitalizedFromDateValid(): bool
    {
        return $this->hospitalizedFrom() !== '';
    }

    /**
     * @return string
     */
    public function hospitalizedTo()
    {
        return $this->cleanDate($this->billing_options['hospitalization_date_to']);
    }
    public function hospitalizedToDateValid(): bool
    {
        return $this->hospitalizedTo() !== '';
    }

    public function isOutsideLab(): bool
    {
        return !empty($this->billing_options['outside_lab']);
    }

    public function outsideLabAmount(): string
    {
        return sprintf('%.2f', 0 + $this->billing_options['lab_amount']);
    }

    /**
     * @return string
     */
    public function medicaidReferralCode(): string
    {
        return $this->x12Clean(trim((string) $this->billing_options['medicaid_referral_code']));
    }

    /**
     * @return string
     */
    public function epsdtFlag(): string
    {
        return $this->x12Clean(trim($this->billing_options['epsdt_flag'] ?? ''));
    }

    /**
     * HCFA box 22, the resubmission code of a claim this one replaces.  The
     * 08/05 revision of the form labelled this box "Medicaid Resubmission";
     * the 02/12 revision dropped the Medicaid prefix.
     *
     * @return string
     */
    public function resubmissionCode(): string
    {
        return $this->x12Clean(trim($this->billing_options['resubmission_code'] ?? ''));
    }

    /**
     * HCFA box 22a, the original reference number of a claim this one replaces.
     * Not Medicaid-specific despite the old name.
     *
     * @return string
     */
    public function originalReferenceNumber(): string
    {
        return $this->x12Clean(trim($this->billing_options['original_reference_number'] ?? ''));
    }

    /**
     * Map an index into $this->payers onto the payer level used by
     * ar_activity.payer_type, where 1 = primary, 2 = secondary, 3 = tertiary.
     *
     * @param int $ins
     * @return int 0 if the payer's sequence is unknown
     */
    public function payerLevel($ins = 0): int
    {
        return match ($this->payerSequence($ins)) {
            'P' => 1,
            'S' => 2,
            'T' => 3,
            default => 0,
        };
    }

    /**
     * The claim control number (ICN/DCN) that a prior payer assigned to this
     * claim, captured from CLP07 of their 835 and stored in ar_activity.
     * Used for Loop 2330B REF*F8 on secondary and tertiary claims.
     *
     * Note this is the PRIOR payer's number, and is distinct from HCFA box 22a
     * (originalReferenceNumber) and from icnResubmissionNumber(), both of which
     * carry the DESTINATION payer's number on a replacement claim.
     *
     * @param int $ins index into $this->payers, where 0 is the destination payer
     * @return string
     */
    public function otherPayerClaimControlNumber($ins = 1): string
    {
        $level = $this->payerLevel($ins);
        if ($level < 1) {
            return '';
        }

        $row = QueryUtils::querySingleRow(
            "SELECT payer_claim_number FROM ar_activity WHERE " .
            "pid = ? AND encounter = ? AND payer_type = ? AND " .
            "payer_claim_number IS NOT NULL AND payer_claim_number != '' AND " .
            "deleted IS NULL " .
            "ORDER BY post_time DESC, sequence_no DESC LIMIT 1",
            [$this->pid, $this->encounter_id, $level]
        );

        $icn = (is_array($row) && is_string($row['payer_claim_number'] ?? null))
            ? $row['payer_claim_number']
            : '';

        return $this->x12Clean(trim($icn));
    }

    /**
     * The claim control number the destination payer gave this claim on its
     * most recent 835, for a replacement or void sent back to that payer.
     * Payments posted under a session for a different payer are skipped, so
     * a number from an insurance the patient has since dropped is not sent.
     *
     * @return string empty if no remit from this payer carried one
     */
    public function destinationPayerClaimControlNumber(): string
    {
        $level = $this->payerLevel(0);
        $payerId = $this->payerCompanyId(0);
        if ($level < 1 || $payerId < 1) {
            return '';
        }

        if (!is_numeric($this->pid) || !is_numeric($this->encounter_id)) {
            return '';
        }

        return $this->x12Clean(
            PayerClaimNumber::latestFrom((int) $this->pid, (int) $this->encounter_id, $level, $payerId)
        );
    }

    /**
     * The destination payer's earlier payment on this encounter, when the
     * claim is going to it as an original (frequency 1) all the same: the
     * payer will process it as a new claim and leave the paid one standing.
     *
     * @return ?PaidOriginalClaim null for a replacement or void, or when the payer has paid nothing
     */
    public function paidOriginal(): ?PaidOriginalClaim
    {
        if (
            $this->frequencyTypeCode() !== '1'
            || !is_numeric($this->pid)
            || !is_numeric($this->encounter_id)
        ) {
            return null;
        }

        return PaidOriginalClaim::find(
            (int) $this->pid,
            (int) $this->encounter_id,
            $this->payerLevel(0),
            $this->payerCompanyId(0)
        );
    }

    /**
     * The insurance_companies.id of the payer at this index into $this->payers.
     *
     * @return int 0 if there is no such payer
     */
    private function payerCompanyId(int $ins): int
    {
        $payer = is_array($this->payers) ? ($this->payers[$ins] ?? null) : null;
        $company = is_array($payer) ? ($payer['company'] ?? null) : null;
        $id = is_array($company) ? ($company['id'] ?? null) : null;
        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * Whether loop 2430 reports this prior payer's adjudication of at least one
     * service line, which is when the 837P generator sends an SVD for it: the
     * payer paid something on the line or has adjustments on it.
     */
    public function hasLineAdjudication(int $ins): bool
    {
        for ($prockey = 0; $prockey < $this->procCount(); ++$prockey) {
            $code = $this->cptKey($prockey);
            $payerpaid = $this->payerTotals($ins, $code);
            if ($payerpaid[1] != 0 || $this->payerAdjustments($ins, $code) !== []) {
                return true;
            }
        }

        return false;
    }

    /**
     * The date a prior payer adjudicated this claim, taken from the check date
     * of the ERA session the payment was posted under.  Loop 2330B DTP*573.
     *
     * @param int $ins index into $this->payers, where 0 is the destination payer
     * @return string CCYYMMDD, or an empty string if unknown
     */
    public function otherPayerAdjudicationDate($ins = 1)
    {
        $level = $this->payerLevel($ins);
        if ($level < 1) {
            return '';
        }

        $row = QueryUtils::querySingleRow(
            "SELECT IFNULL(s.check_date, a.post_date) AS adjudication_date " .
            "FROM ar_activity AS a " .
            "LEFT JOIN ar_session AS s ON s.session_id = a.session_id WHERE " .
            "a.pid = ? AND a.encounter = ? AND a.payer_type = ? AND " .
            "a.pay_amount != 0 AND a.deleted IS NULL " .
            "ORDER BY a.post_time DESC, a.sequence_no DESC LIMIT 1",
            [$this->pid, $this->encounter_id, $level]
        );

        $adjudicationDate = (is_array($row) && is_string($row['adjudication_date'] ?? null))
            ? $row['adjudication_date']
            : '';

        return $this->cleanDate($adjudicationDate);
    }

    public function frequencyTypeCode(): string
    {
        $tmp = '';
        if (!empty($this->billing_options['replacement_claim'])) {
            if ($this->billing_options['replacement_claim'] == 1) {
                $tmp = '7';
            } elseif ($this->billing_options['replacement_claim'] == 2) {
                $tmp = '8';
            }
        } else {
            $tmp = '1';
        }

        return $tmp;
    }

    /**
     * The payer's claim control number for a replacement (7) or void (8)
     * claim, for loop 2300 REF*F8.  A number entered on the Misc Billing
     * Options form wins; without one, the number from the payer's last 835
     * is used.  An original claim (1) gets one only if it was entered.
     */
    public function icnResubmissionNumber(): string
    {
        $entered = $this->billing_options['icn_resubmission_number'] ?? '';
        $entered = is_string($entered) ? trim($entered) : '';
        if ($entered !== '') {
            return $this->x12Clean($entered);
        }

        if (!in_array($this->frequencyTypeCode(), ['7', '8'], true)) {
            return '';
        }

        return $this->destinationPayerClaimControlNumber();
    }

    /**
     * @return string
     */
    public function additionalNotes(): string
    {
        return $this->x12Clean(trim($this->billing_options['comments'] ?? ''));
    }

    /**
     * @return string
     */
    public function miscOnsetDate()
    {
        return $this->cleanDate($this->billing_options['onset_date'] ?? '');
    }

    public function miscOnsetDateValid(): bool
    {
        return $this->miscOnsetDate() !== '';
    }

    /**
     * @return string
     */
    public function dateInitialTreatment()
    {
        return $this->cleanDate($this->billing_options['date_initial_treatment'] ?? '');
    }

    public function dateInitialTreatmentValid(): bool
    {
        return $this->dateInitialTreatment() !== '';
    }

    public function box14Qualifier()
    {
        // If no box qualifier specified use "431" indicating Onset
        return empty($this->billing_options['box_14_date_qual']) ? '431' :
            $this->billing_options['box_14_date_qual'];
    }

    public function box15Qualifier()
    {
        // If no box qualifier specified use "454" indicating Initial Treatment
        return empty($this->billing_options['box_15_date_qual']) ? '454' :
            $this->billing_options['box_15_date_qual'];
    }

    /**
     * CMS-1500 Box 17 qualifier: DN referring, DK ordering, DQ supervising.
     *
     * Box 17 holds a single provider whose role is declared by this qualifier.
     * The 837 expresses role by loop placement instead, so the qualifier decides
     * which loop the misc billing options provider feeds: DN (or empty) routes it
     * to Loop 2310A as the referring provider, DK to Loop 2420E as the ordering
     * provider. Empty is treated as DN to match the provider_qualifier_code list
     * default and the pre-existing paper fallback in Hcfa1500.
     *
     * DQ is accepted for the paper claim but has no 837 equivalent here. The
     * supervising provider is emitted at Loop 2310D from
     * form_encounter.supervisor_id, independent of this qualifier; the line-level
     * Loop 2420D is not generated. A DQ selection therefore feeds neither the
     * referring nor the ordering loop.
     *
     * @return string One of DN, DK, DQ, or '' — values originate as
     *                provider_qualifier_code option_ids, so callers can compare
     *                with === against those literals.
     */
    public function box17Qualifier(): string
    {
        $qual = $this->billing_options['provider_qualifier_code'] ?? '';
        return is_string($qual) ? $qual : '';
    }

    /**
     * Returns an array of unique diagnoses.  Periods are stripped by default
     * Option to keep periods is to support HCFA 1500 02/12 version
     *
     * @return string[]
     */
    public function diagArray($strip_periods = true): array
    {
        $da = [];
        foreach ($this->procs as $row) {
            $atmp = explode(':', (string) $row['justify']);
            foreach ($atmp as $tmp) {
                if (!empty($tmp)) {
                    $code_data = explode('|', $tmp);

                    // If there was a | in the code data, the the first part of the array is the type
                    // and the second is the identifier
                    if (!empty($code_data[1])) {
                        // This is the simplest way to determine if the claim is using ICD9 or ICD10 codes
                        // a mix of code types is generally not allowed as there is only one specifier
                        // for all diagnoses on HCFA-1500 form and there would be ambiguity with E and V codes
                        $this->diagtype = $code_data[0];

                        // code is in the second part of the $code_data array.
                        $diag = $strip_periods == true ? str_replace('.', '', $code_data[1]) : $code_data[1];
                    } else {
                        // No prepended code type label
                        $diag = $strip_periods ? str_replace('.', '', $code_data[0]) : $code_data[0];
                    }

                    $diag = trim($diag);
                    $da[$diag] = $diag;
                }
            }
        }

        return $da;
    }

  // Compute one 1-relative index in diagArray for the given procedure.
  // This function is obsolete, use diagIndexArray() instead.
    public function diagIndex($prockey)
    {
        $da = $this->diagArray();
        $tmp = explode(':', (string) $this->procs[$prockey]['justify']);
        if (empty($tmp)) {
            return '';
        }

        $diag = str_replace('.', '', $tmp[0]);
        $i = 0;
        foreach ($da as $value) {
            ++$i;
            if (strcmp((string) $value, $diag) == 0) {
                return $i;
            }
        }

        return '';
    }

    /**
     * Compute array of 1-relative diagArray indices for the given procedure.
     *
     * @return int[]
     */
    public function diagIndexArray($prockey): array
    {
        $dia = [];
        $da = $this->diagArray();
        $atmp = explode(':', (string) $this->procs[$prockey]['justify']);
        foreach ($atmp as $tmp) {
            $tmp = trim($tmp);
            if (!empty($tmp)) {
                $code_data = explode('|', $tmp);
                if (!empty($code_data[1])) {
                    // Strip the prepended code type label
                    $diag = str_replace('.', '', $code_data[1]);
                } else {
                    // No prepended code type label
                    $diag = str_replace('.', '', $code_data[0]);
                }

                $i = 0;
                foreach ($da as $value) {
                    ++$i;
                    if (strcmp((string) $value, $diag) == 0) {
                        $dia[] = $i;
                    }
                }
            }
        }

        return $dia;
    }

    /**
     * @return string
     */
    public function providerLastName($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->provider : $this->procs[$prockey]['provider'];
        return $this->x12Clean(trim((string) $tmp['lname']));
    }

    /**
     * @return string
     */
    public function providerFirstName($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->provider : $this->procs[$prockey]['provider'];
        return $this->x12Clean(trim((string) $tmp['fname']));
    }

    /**
     * @return string
     */
    public function providerMiddleName($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->provider : $this->procs[$prockey]['provider'];
        return $this->x12Clean(trim($tmp['mname'] ?? ''));
    }

    /**
     * @return string
     */
    public function providerSuffixName($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
            $this->provider : $this->procs[$prockey]['provider'];
        return $this->x12Clean(trim((string) $tmp['suffix']));
    }

    /**
     * @return string
     */
    public function providerNPI($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->provider : $this->procs[$prockey]['provider'];
        return $this->x12Clean($this->x12NpiDigits(trim($tmp['npi'] ?? '')));
    }

    public function NPIValid($npi)
    {
        return ValidationUtils::isValidNPI((string) $npi);
    }
    public function providerNPIValid($prockey = -1)
    {
        return $this->NPIValid($this->providerNPI($prockey));
    }

    /**
     * @return string
     */
    public function providerUPIN($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->provider : $this->procs[$prockey]['provider'];
        return $this->x12Clean(trim((string) $tmp['upin']));
    }

    /**
     * @return string
     */
    public function providerSSN($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->provider : $this->procs[$prockey]['provider'];
        return $this->x12Clean(trim(str_replace('-', '', $tmp['federaltaxid'])));
    }

    /**
     * @return string
     */
    public function providerTaxonomy($prockey = -1): string
    {
        $tmp = ($prockey < 0 || empty($this->procs[$prockey]['provider_id'])) ?
        $this->provider : $this->procs[$prockey]['provider'];
        // The taxonomy the encounter was done under, when the provider has more than one.
        $chosen = $this->encounterTaxonomy($tmp);
        if ($chosen !== null) {
            return $this->x12Clean($chosen);
        }

        if (empty($tmp['taxonomy'])) {
            return '207Q00000X';
        }

        return $this->x12Clean(trim((string) $tmp['taxonomy']));
    }

    /**
     * The taxonomy code the encounter was done under (form_encounter.provider_taxonomy), or null when none was
     * chosen, the chosen code is not one of the provider's codes, or the user is not the encounter's provider.
     *
     * @param mixed $user users row of the rendering provider
     */
    private function encounterTaxonomy($user): ?string
    {
        $userId = is_array($user) ? filter_var($user['id'] ?? null, FILTER_VALIDATE_INT) : false;
        $encounterProvider = is_array($this->encounter) ? filter_var($this->encounter['provider_id'] ?? null, FILTER_VALIDATE_INT) : false;
        if ($userId === false || $userId !== $encounterProvider) {
            return null;
        }
        $chosen = QueryUtils::fetchSingleValue(
            'SELECT `provider_taxonomy` FROM `form_encounter` WHERE `pid` = ? AND `encounter` = ?',
            'provider_taxonomy',
            [$this->pid, $this->encounter_id]
        );
        if (!is_string($chosen) || trim($chosen) === '') {
            return null;
        }
        return (new UserTaxonomyService())->resolveChoice($userId, $chosen);
    }

    /**
     * @return string
     */
    public function referrerLastName(): string
    {
        return $this->x12Clean(trim($this->referrer['lname'] ?? ''));
    }

    /**
     * @return string
     */
    public function referrerFirstName(): string
    {
        return $this->x12Clean(trim((string) $this->referrer['fname']));
    }

    /**
     * @return string
     */
    public function referrerMiddleName(): string
    {
        return $this->x12Clean(trim($this->referrer['mname'] ?? ''));
    }

    /**
     * @return string
     */
    public function referrerNPI(): string
    {
        return $this->x12Clean($this->x12NpiDigits((string) $this->referrer['npi']));
    }

    /**
     * @return string
     */
    public function referrerUPIN(): string
    {
        return $this->x12Clean(trim((string) $this->referrer['upin']));
    }

    /**
     * @return string
     */
    public function referrerSSN(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', $this->referrer['federaltaxid'])));
    }

    /**
     * @return string
     */
    public function referrerTaxonomy(): string
    {
        if (empty($this->referrer['taxonomy'])) {
            return '207Q00000X';
        }

        return $this->x12Clean(trim((string) $this->referrer['taxonomy']));
    }

    /**
     * @return string
     */
    public function supervisorLastName(): string
    {
        return $this->x12Clean(trim($this->supervisor['lname'] ?? ''));
    }

    /**
     * @return string
     */
    public function supervisorFirstName(): string
    {
        return $this->x12Clean(trim((string) $this->supervisor['fname']));
    }

    /**
     * @return string
     */
    public function supervisorMiddleName(): string
    {
        return $this->x12Clean(trim((string) $this->supervisor['mname']));
    }

    /**
     * @return string
     */
    public function supervisorNPI(): string
    {
        return $this->x12Clean($this->x12NpiDigits((string) $this->supervisor['npi']));
    }

    /**
     * @return string
     */
    public function supervisorUPIN(): string
    {
        return $this->x12Clean(trim((string) $this->supervisor['upin']));
    }

    /**
     * @return string
     */
    public function supervisorSSN(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', $this->supervisor['federaltaxid'])));
    }

    /**
     * @return string
     */
    public function supervisorTaxonomy(): string
    {
        if (empty($this->supervisor['taxonomy'])) {
            return '207Q00000X';
        }

        return $this->x12Clean(trim((string) $this->supervisor['taxonomy']));
    }

    public function supervisorNumberType()
    {
        return $this->supervisor_numbers['provider_number_type'];
    }

    /**
     * @return string
     */
    public function supervisorNumber(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', ($this->supervisor_numbers['provider_number'] ?? ''))));
    }

    /**
     * @return string
     */
    public function billingProviderLastName(): string
    {
        return $this->x12Clean(trim($this->billing_prov_id['lname'] ?? ''));
    }

    /**
     * @return string
     */
    public function billingProviderFirstName(): string
    {
        return $this->x12Clean(trim((string) $this->billing_prov_id['fname']));
    }

    /**
     * @return string
     */
    public function billingProviderMiddleName(): string
    {
        return $this->x12Clean(trim((string) $this->billing_prov_id['mname']));
    }

    /**
     * @return string
     */
    public function billingProviderNPI(): string
    {
        return $this->x12Clean($this->x12NpiDigits((string) $this->billing_prov_id['npi']));
    }

    /**
     * @return string
     */
    public function billingProviderUPIN(): string
    {
        return $this->x12Clean(trim((string) $this->billing_prov_id['upin']));
    }

    /**
     * @return string
     */
    public function billingProviderSSN(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', $this->billing_prov_id['federaltaxid'])));
    }

    /**
     * @return string
     */
    public function billingProviderTaxonomy(): string
    {
        if (empty($this->billing_prov_id['taxonomy'])) {
            return '207Q00000X';
        }
        return $this->x12Clean(trim((string) $this->billing_prov_id['taxonomy']));
    }

    /**
     * @return string
     */
    public function billingProviderStreet(): string
    {
        return $this->x12Clean(trim((string) $this->billing_prov_id['street']));
    }

    /**
     * @return string
     */
    public function billingProviderStreetB(): string
    {
        return $this->x12Clean(trim((string) $this->billing_prov_id['streetb']));
    }

    /**
     * @return string
     */
    public function billingProviderCity(): string
    {
        return $this->x12Clean(trim((string) $this->billing_prov_id['city']));
    }

    /**
     * @return string
     */
    public function billingProviderState(): string
    {
        return $this->x12Clean(trim((string) $this->billing_prov_id['state']));
    }

    /**
     * @return string
     */
    public function billingProviderZip(): string
    {
        return $this->x12Zip($this->billing_prov_id['zip']);
    }

    /**
     * Group an array of adjustment group codes into a new array with the keys based on
     * the group code $a[1] and the adjustment reason code $a[2].
     * If there are multiple for the same group and reason combine and add
     * the amount $a[3] and return the date of the payment $a[0].
     *
     * @param  array $aarr Payer adjustment array from the X12837 script with payer adjustments
     * @return array       Returns a grouped array to the 837 for output in the CAS segment
     */
    public function getLineItemAdjustments($aarr)
    {
        $this->line_item_adjs = [];
        foreach ($aarr as $a) {
            if (!array_key_exists($a[1], $this->line_item_adjs)) {
                $this->line_item_adjs[$a[1]] = [];
            }

            if (!array_key_exists($a[2] ?? null, $this->line_item_adjs[$a[1]])) {
                $this->line_item_adjs[$a[1]][$a[2]] = $a[3];
            } else {
                $this->line_item_adjs[$a[1]][$a[2]] += $a[3];
                $this->line_item_adjs[$a[1]][$a[2]] = number_format($this->line_item_adjs[$a[1]][$a[2]], 2, '.', '');
            }
            $this->line_item_adjs['payer_paid_date'] = $a[0];
        }

        return $this->line_item_adjs;
    }

    /**
     * @return string
     */
    public function ordererLastName(): string
    {
        return $this->x12Clean(trim($this->orderer['lname'] ?? ''));
    }

    /**
     * @return string
     */
    public function ordererFirstName(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['fname']));
    }

    /**
     * @return string
     */
    public function ordererMiddleName(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['mname']));
    }

    /**
     * @return string
     */
    public function ordererNPI(): string
    {
        return $this->x12Clean($this->x12NpiDigits((string) $this->orderer['npi']));
    }

    /**
     * @return string
     */
    public function ordererUPIN(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['upin']));
    }

    /**
     * @return string
     */
    public function ordererSSN(): string
    {
        return $this->x12Clean(trim(str_replace('-', '', $this->orderer['federaltaxid'])));
    }

    /**
     * @return string
     */
    public function ordererTaxonomy(): string
    {
        if (empty($this->orderer['taxonomy'])) {
            return '207Q00000X';
        }

        return $this->x12Clean(trim((string) $this->orderer['taxonomy']));
    }

    /**
     * @return string
     */
    public function ordererStreet(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['street']));
    }

    /**
     * @return string
     */
    public function ordererStreetB(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['streetb']));
    }

    /**
     * @return string
     */
    public function ordererCity(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['city']));
    }

    /**
     * @return string
     */
    public function ordererState(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['state']));
    }

    /**
     * @return string
     */
    public function ordererZip(): string
    {
        return $this->x12Clean(trim((string) $this->orderer['zip']));
    }

    /**
     * Whether the ordering provider has an address complete enough for the 837P's N3/N4 segments in
     * loop 2420E: a street, a city, a state and a 5 or 9 digit ZIP. The pair is optional there, and a
     * segment without data elements is invalid X12, so the generator leaves it out when this is false.
     */
    public function hasOrdererAddress(): bool
    {
        return $this->ordererStreet() !== ''
            && $this->ordererCity() !== ''
            && $this->ordererState() !== ''
            && in_array(strlen($this->x12Zip($this->ordererZip())), [5, 9], true);
    }

    /**
     * The ordering provider a service line names in place of the encounter's
     * (billing.ordering_provider_id), for loop 2420E. Null when the charge has none of its
     * own, or names the encounter's.
     */
    public function lineOrderingProvider(int $prockey): ?ClaimLineProvider
    {
        return $this->lineProvider($prockey, 'ordering_provider_id', $this->orderer);
    }

    /**
     * The referring provider a service line names (billing.referring_provider_id), for loop
     * 2420F: one who is not the claim's referring provider (loop 2310A). Null when the charge
     * has none of its own, or names the claim's.
     */
    public function lineReferringProvider(int $prockey): ?ClaimLineProvider
    {
        return $this->lineProvider($prockey, 'referring_provider_id', $this->referrer);
    }

    /**
     * Whether the service line names an ordering provider of its own that no longer exists
     * (an address book entry deleted after the charge was entered). lineOrderingProvider()
     * is null for it, so the claim names the encounter's instead.
     */
    public function lineOrderingProviderIsMissing(int $prockey): bool
    {
        return $this->lineProviderIsMissing($prockey, 'ordering_provider_id', $this->orderer);
    }

    /**
     * Whether the service line names a referring provider of its own that no longer exists.
     * lineReferringProvider() is null for it, so the claim leaves loop 2420F out.
     */
    public function lineReferringProviderIsMissing(int $prockey): bool
    {
        return $this->lineProviderIsMissing($prockey, 'referring_provider_id', $this->referrer);
    }

    /**
     * The users.id a service line names in a role, when it is not the one the claim already
     * names in that role. Null when the charge has none of its own.
     *
     * @param mixed $claimProvider the users row the claim already names in that role, if any
     */
    private function lineProviderId(int $prockey, string $column, mixed $claimProvider): ?int
    {
        $procs = is_array($this->procs) ? $this->procs : [];
        $proc = $procs[$prockey] ?? null;
        $id = is_array($proc) ? ($proc[$column] ?? null) : null;
        if (!is_numeric($id) || (int) $id <= 0) {
            return null;
        }
        $claimProviderId = is_array($claimProvider) ? ($claimProvider['id'] ?? null) : null;
        if (is_numeric($claimProviderId) && (int) $claimProviderId === (int) $id) {
            return null;
        }

        return (int) $id;
    }

    /**
     * @param mixed $claimProvider the users row the claim already names in that role, if any
     */
    private function lineProviderIsMissing(int $prockey, string $column, mixed $claimProvider): bool
    {
        $id = $this->lineProviderId($prockey, $column, $claimProvider);

        return $id !== null && (new UserService())->getUser($id) === false;
    }

    /**
     * @param mixed $claimProvider the users row the claim already names in that role, if any
     */
    private function lineProvider(int $prockey, string $column, mixed $claimProvider): ?ClaimLineProvider
    {
        $id = $this->lineProviderId($prockey, $column, $claimProvider);
        if ($id === null) {
            return null;
        }
        $user = (new UserService())->getUser($id);
        if ($user === false) {
            return null;
        }

        return new ClaimLineProvider(
            $this->x12Clean(trim($user['lname'] ?? '')),
            $this->x12Clean(trim($user['fname'] ?? '')),
            $this->x12Clean(trim($user['mname'] ?? '')),
            self::npiDigits($user['npi'] ?? ''),
            $this->x12Clean(trim($user['street'] ?? '')),
            $this->x12Clean(trim($user['city'] ?? '')),
            $this->x12Clean(trim($user['state'] ?? '')),
            $this->x12Zip($user['zip'] ?? ''),
        );
    }
}
