<?php

/**
 * Finds the contraceptive method an initial-consult service in a visit selects.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Rod Roark <rod@sunsetsystems.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2012-2021 Rod Roark <rod@sunsetsystems.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;

/**
 * An MA service flagged as an initial consult (non-zero cyp_factor) names its
 * contraceptive methods as IPPFCM entries in codes.related_code. When several
 * services name methods, the method with the highest CYP wins.
 */
final readonly class ContraceptionBillingScan
{
    /** The code_types.ct_id of IPPFCM, the contraceptive method code type. */
    private const int IPPFCM_CODE_TYPE_ID = 32;

    /**
     * @param \Closure(string): string $initialConsultRelatedCodes the related_code of an initial-consult MA code, '' when there is none
     * @param \Closure(string): float $methodCyp the cyp_factor of an IPPFCM method code, 0 when it is not found
     */
    public function __construct(
        private \Closure $initialConsultRelatedCodes,
        private \Closure $methodCyp,
    ) {
    }

    public static function fromDatabase(): self
    {
        $maCodeTypeId = self::maCodeTypeId();
        return new self(
            static function (string $code) use ($maCodeTypeId): string {
                if ($maCodeTypeId === null) {
                    return '';
                }
                $related = QueryUtils::fetchSingleValue(
                    'SELECT related_code FROM codes WHERE code_type = ? AND code = ? AND cyp_factor != 0 LIMIT 1',
                    'related_code',
                    [$maCodeTypeId, $code],
                );
                return is_string($related) ? $related : '';
            },
            static function (string $methodCode): float {
                $cyp = QueryUtils::fetchSingleValue(
                    'SELECT cyp_factor FROM codes WHERE code_type = ? AND code = ? LIMIT 1',
                    'cyp_factor',
                    [self::IPPFCM_CODE_TYPE_ID, $methodCode],
                );
                return is_numeric($cyp) ? (float) $cyp : 0.0;
            },
        );
    }

    public function forEncounter(int $patientId, int $encounterId, int $defaultProviderId = 0): ContraceptionBillingScanResult
    {
        return $this->scan(BillingUtilities::getBillingByEncounter($patientId, $encounterId, '*'), $defaultProviderId);
    }

    /**
     * @param array<mixed> $billingLines rows of the billing table
     * @param int $defaultProviderId the encounter's provider, used when the selecting line has none
     */
    public function scan(array $billingLines, int $defaultProviderId = 0): ContraceptionBillingScanResult
    {
        $methodCode = '';
        $bestCyp = -1.0;
        $providerId = 0;

        foreach ($billingLines as $line) {
            if (!is_array($line) || ($line['code_type'] ?? null) !== 'MA') {
                continue;
            }
            $code = $line['code'] ?? '';
            if (!is_string($code)) {
                continue;
            }
            $lineProvider = $line['provider_id'] ?? null;
            $lineProviderId = is_numeric($lineProvider) ? (int) $lineProvider : 0;

            $relatedCodes = ($this->initialConsultRelatedCodes)(trim($code));
            foreach (explode(';', $relatedCodes) as $related) {
                $parts = explode(':', $related);
                if ($parts[0] !== 'IPPFCM' || !isset($parts[1])) {
                    continue;
                }
                $cyp = ($this->methodCyp)($parts[1]);
                if ($cyp > $bestCyp) {
                    $bestCyp = $cyp;
                    $methodCode = $parts[1];
                    $providerId = $lineProviderId;
                }
            }
        }

        if ($providerId === 0) {
            $providerId = $defaultProviderId;
        }

        return new ContraceptionBillingScanResult($methodCode, $bestCyp, $providerId);
    }

    /**
     * The MA code type's id from the active code types; null when MA is not active.
     */
    private static function maCodeTypeId(): ?int
    {
        $codeTypes = OEGlobalsBag::getInstance()->get('code_types', []);
        if (!is_array($codeTypes) || !is_array($codeTypes['MA'] ?? null)) {
            return null;
        }
        $id = $codeTypes['MA']['id'] ?? null;
        return is_numeric($id) ? (int) $id : null;
    }
}
