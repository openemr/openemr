<?php

/**
 * Checks the encounter a bidirectional lab order links to against PV1-19.
 *
 * A procedure_order.encounter_id of 0 means the order is not linked to an
 * encounter. Any other stored value must be a positive whole encounter
 * number; a missing or non-numeric value is reported as a bad order row,
 * not as encounter 0.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

final readonly class LabOrderEncounterValidator
{
    /**
     * Returns the error to log, or null when the encounter is acceptable.
     *
     * @param mixed   $storedOrderEncounterId the stored procedure_order.encounter_id
     * @param ?string $reportedVisitNumber    PV1-19 for the current patient group
     */
    public function validate(
        LabOrderId $orderId,
        mixed $storedOrderEncounterId,
        ?string $reportedVisitNumber,
    ): ?string {
        if (is_int($storedOrderEncounterId)) {
            if ($storedOrderEncounterId < 0) {
                return self::invalidOrderEncounterMessage($orderId);
            }
            $orderEncounterId = $storedOrderEncounterId === 0
                ? null
                : new EncounterId($storedOrderEncounterId);
        } elseif (is_string($storedOrderEncounterId) && ctype_digit($storedOrderEncounterId)) {
            $encounter = (int) $storedOrderEncounterId;
            $orderEncounterId = $encounter === 0 ? null : new EncounterId($encounter);
        } else {
            return self::invalidOrderEncounterMessage($orderId);
        }

        if (
            $reportedVisitNumber !== null
            && $reportedVisitNumber !== ''
            && !ctype_digit($reportedVisitNumber)
        ) {
            return self::invalidReportedEncounterMessage($orderId, $reportedVisitNumber);
        }

        return LabOrderEncounterMismatch::between(
            $orderId,
            $orderEncounterId,
            self::parseReportedEncounterId($reportedVisitNumber),
        )?->message();
    }

    private static function parseReportedEncounterId(?string $visitNumber): ?EncounterId
    {
        if ($visitNumber === null || $visitNumber === '' || !ctype_digit($visitNumber)) {
            return null;
        }
        $encounter = (int) $visitNumber;

        return $encounter > 0 ? new EncounterId($encounter) : null;
    }

    private static function invalidOrderEncounterMessage(LabOrderId $orderId): string
    {
        return xl('Procedure order') . " '{$orderId->value}' " .
            xl('has an invalid encounter ID');
    }

    private static function invalidReportedEncounterMessage(LabOrderId $orderId, string $visitNumber): string
    {
        return xl('Invalid PV1 encounter number') . " '{$visitNumber}' " .
            xl('for OBR placer order number') . " '{$orderId->value}'";
    }
}
