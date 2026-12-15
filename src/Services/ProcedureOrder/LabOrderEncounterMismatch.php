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
        public int $orderId,
        public int $orderEncounterId,
        public int $reportedEncounterId,
    ) {
    }

    /**
     * Returns a mismatch when the order belongs to a different encounter than
     * the one PV1-19 reports. A missing PV1-19 (zero) cannot be checked.
     */
    public static function between(
        int $orderId,
        int $orderEncounterId,
        int $reportedEncounterId,
    ): ?self {
        if ($reportedEncounterId === 0 || $orderEncounterId === $reportedEncounterId) {
            return null;
        }

        return new self($orderId, $orderEncounterId, $reportedEncounterId);
    }
}
