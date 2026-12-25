<?php

/**
 * Finds a procedure order by the identifiers a lab sent, and records the
 * identifiers a lab returns for an order we placed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Claudio <claazzi@gmail.com>
 * @copyright Copyright (c) 2026 Claudio
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\ProcedureOrder;

use OpenEMR\Common\Database\QueryUtils;

final readonly class LabOrderIdentifierService
{
    public function __construct(
        private LabOrderEncounterValidator $encounterValidator = new LabOrderEncounterValidator(),
    ) {
    }

    /**
     * Resolve the procedure_order row an OBR refers to. Reuse a cached row only
     * when it is this order; otherwise reload it, allowing a dry-run results-only
     * feed with no order yet. Validate a bidirectional order's encounter against
     * PV1-19 after resolution.
     *
     * @param mixed $cachedRow the receiver's cached procedure_order row or false
     */
    public function resolveOrderForObr(
        int $orderId,
        mixed $cachedRow,
        LabOrderIdentifiers $identifiers,
        bool $resultsOnly,
        bool $dryRun,
        ?string $reportedVisitNumber,
    ): LabOrderResolution {
        if (is_array($cachedRow) && self::isOrderRow($cachedRow, $orderId)) {
            $row = $cachedRow;
            $reloaded = false;
        } else {
            $reloaded = true;
            $row = $orderId > 0
                ? QueryUtils::querySingleRow(
                    'SELECT * FROM procedure_order WHERE procedure_order_id = ?',
                    [$orderId]
                )
                : false;
            if ($row === false && (!$dryRun || !$resultsOnly)) {
                return LabOrderResolution::failed(xl('Procedure order not found') . ": $orderId");
            }
            if ($row !== false) {
                $this->recordResultsOnlyControlId(
                    $row,
                    $orderId,
                    $identifiers,
                    $resultsOnly,
                    $dryRun,
                );
            }
        }

        if (!$resultsOnly) {
            $encounterError = $this->encounterValidator->validate(
                new LabOrderId($orderId),
                $row['encounter_id'] ?? null,
                $reportedVisitNumber,
            );
            if ($encounterError !== null) {
                return LabOrderResolution::failed($encounterError);
            }
        }

        return LabOrderResolution::resolved($row === false ? null : $row, $reloaded);
    }

    /**
     * @param array<mixed> $orderRow
     */
    private static function isOrderRow(array $orderRow, int $orderId): bool
    {
        if ($orderId <= 0) {
            return false;
        }
        $rowOrderId = $orderRow['procedure_order_id'] ?? null;

        return (is_int($rowOrderId) || (is_string($rowOrderId) && ctype_digit($rowOrderId)))
            && (int) $rowOrderId === $orderId;
    }

    /**
     * Save the lab's control ID on an existing results-only order when it has
     * none. Do not backfill older rows on a bidirectional feed.
     *
     * @param array<mixed> $orderRow
     */
    private function recordResultsOnlyControlId(
        array $orderRow,
        int $orderId,
        LabOrderIdentifiers $identifiers,
        bool $resultsOnly,
        bool $dryRun,
    ): void {
        $controlId = $identifiers->fillerOrderNumber ?? '';
        $existingControlId = $orderRow['control_id'] ?? null;
        if (
            $resultsOnly && $orderId > 0 && !$dryRun && $controlId !== ''
            && ($existingControlId === null || $existingControlId === '')
        ) {
            QueryUtils::sqlStatementThrowException(
                'UPDATE procedure_order SET control_id = ? WHERE procedure_order_id = ?',
                [$controlId, $orderId]
            );
        }
    }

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
