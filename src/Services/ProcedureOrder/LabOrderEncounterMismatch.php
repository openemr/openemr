<?php

/**
 * The encounter mismatch between a bidirectional lab order and PV1-19.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

final readonly class LabOrderEncounterMismatch
{
    private function __construct(
        public LabOrderId $orderId,
        public ?EncounterId $orderEncounterId,
        public EncounterId $reportedEncounterId,
    ) {
    }

    /**
     * Returns a mismatch when the order belongs to a different encounter than
     * the one PV1-19 reports. A missing PV1-19 (null) cannot be checked, and a
     * null order encounter is an order not linked to an encounter (stored 0).
     */
    public static function between(
        LabOrderId $orderId,
        ?EncounterId $orderEncounterId,
        ?EncounterId $reportedEncounterId,
    ): ?self {
        if ($reportedEncounterId === null) {
            return null;
        }
        if ($orderEncounterId !== null && $orderEncounterId->value === $reportedEncounterId->value) {
            return null;
        }

        return new self($orderId, $orderEncounterId, $reportedEncounterId);
    }

    /**
     * The message the receiver logs for the mismatch.
     */
    public function message(): string
    {
        $orderEncounterId = $this->orderEncounterId->value ?? 0;

        return xl('Encounter ID') .
            " '$orderEncounterId' " .
            xl('for OBR placer order number') .
            " '{$this->orderId->value}' " .
            xl('does not match the PV1 encounter number') .
            " '{$this->reportedEncounterId->value}'";
    }
}
