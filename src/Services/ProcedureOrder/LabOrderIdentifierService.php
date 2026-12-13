<?php

/**
 * Finds a procedure order by the identifiers a lab sent, and records the
 * identifiers a lab returns for an order we placed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

use OpenEMR\Common\Database\QueryUtils;

final class LabOrderIdentifierService
{
    /**
     * The order this report belongs to, when a previous report from the same
     * lab recorded OBR-2 or OBR-3 on it. Newest order first, as before.
     *
     * @return array<mixed>|null the procedure_order row, or null when none matches
     */
    public function findOrderByIdentifiers(
        int $labId,
        int $patientId,
        LabOrderIdentifiers $identifiers,
    ): ?array {
        if ($identifiers->hasPlacerOrderNumber()) {
            $row = QueryUtils::querySingleRow(
                <<<'SQL'
                SELECT * FROM procedure_order
                WHERE lab_id = ? AND patient_id = ? AND placer_order_number = ?
                ORDER BY procedure_order_id DESC LIMIT 1
                SQL,
                [$labId, $patientId, $identifiers->placerOrderNumber]
            );
            if ($row !== false) {
                return $row;
            }
        }

        if ($identifiers->fillerOrderNumber !== null) {
            $row = QueryUtils::querySingleRow(
                <<<'SQL'
                SELECT * FROM procedure_order
                WHERE lab_id = ? AND patient_id = ? AND filler_order_number = ?
                ORDER BY procedure_order_id DESC LIMIT 1
                SQL,
                [$labId, $patientId, $identifiers->fillerOrderNumber]
            );
            if ($row !== false) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Record the lab's identifiers on an order we placed. Each column is written
     * once: a later report must not replace what the first one reported.
     */
    public function recordBidirectionalIdentifiers(
        int $procedureOrderId,
        string $controlId,
        LabOrderIdentifiers $identifiers,
        ?string $patientAccountNumber,
    ): void {
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE procedure_order SET
                control_id = COALESCE(NULLIF(control_id, ''), NULLIF(?, '')),
                placer_order_number = COALESCE(placer_order_number, ?),
                filler_order_number = COALESCE(filler_order_number, ?),
                patient_account_number = COALESCE(patient_account_number, ?)
            WHERE procedure_order_id = ?
            SQL,
            [
                $controlId,
                $identifiers->placerOrderNumber,
                $identifiers->fillerOrderNumber,
                $patientAccountNumber,
                $procedureOrderId,
            ]
        );
    }
}
