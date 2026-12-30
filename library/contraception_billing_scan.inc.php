<?php

/**
 * Deprecated global-variable API for the contraceptive method scan; see
 * OpenEMR\Billing\ContraceptionBillingScan.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2012-2021 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\BC\Deprecation;
use OpenEMR\Billing\ContraceptionBillingScan;

// The deprecated functions below report their result in these variables.
$contraception_billing_code = '';
$contraception_billing_cyp  = -1;
$contraception_billing_prov = 0;

/**
 * Folds one service into the highest-CYP method held in the globals above.
 *
 * @deprecated Use ContraceptionBillingScan::fromDatabase()->scan(), which returns the result.
 */
function _contraception_billing_check($code_type, $code, $provider): void
{
    Deprecation::emit('_contraception_billing_check() is deprecated; use ' . \OpenEMR\Billing\ContraceptionBillingScan::class . '::scan().');
    global $contraception_billing_code, $contraception_billing_cyp, $contraception_billing_prov;

    // Accept a numeric code as before; scan() reads string codes only.
    if (is_int($code) || is_float($code)) {
        $code = (string) $code;
    }
    $line = ContraceptionBillingScan::fromDatabase()->scan([
        ['code_type' => $code_type, 'code' => $code, 'provider_id' => $provider],
    ]);
    if ($line->cyp > $contraception_billing_cyp) {
        $contraception_billing_cyp  = $line->cyp;
        $contraception_billing_code = $line->methodCode;
        $contraception_billing_prov = $provider;
    }
}

/**
 * Sets $contraception_billing_code, $contraception_billing_cyp and
 * $contraception_billing_prov for the visit; returns whether a method was found.
 *
 * @deprecated Use ContraceptionBillingScan::fromDatabase()->forEncounter(), which returns the result.
 */
function contraception_billing_scan($patient_id, $encounter_id, $provider_id = 0): bool
{
    global $contraception_billing_code, $contraception_billing_cyp, $contraception_billing_prov;

    // Clear the last visit's result first, as before, so nothing stale is left
    // if the scan throws.
    $contraception_billing_code = '';
    $contraception_billing_cyp  = -1;
    $contraception_billing_prov = 0;

    $result = ContraceptionBillingScan::fromDatabase()->forEncounter(
        is_numeric($patient_id) ? (int) $patient_id : 0,
        is_numeric($encounter_id) ? (int) $encounter_id : 0,
        is_numeric($provider_id) ? (int) $provider_id : 0,
    );
    $contraception_billing_code = $result->methodCode;
    // Keep the old int -1 when no method matched.
    $contraception_billing_cyp  = $result->cyp === -1.0 ? -1 : $result->cyp;
    $contraception_billing_prov = $result->providerId;

    // Emit last, so a caller that catches the notice still reads this visit's result.
    Deprecation::emit('contraception_billing_scan() is deprecated; use ' . \OpenEMR\Billing\ContraceptionBillingScan::class . '::fromDatabase()->forEncounter().');

    // Match the old !empty() result, which was false for method code '0'.
    return $result->found() && $result->methodCode !== '0';
}
