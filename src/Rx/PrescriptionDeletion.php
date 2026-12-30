<?php

/**
 * Deletes a prescription together with the medication list entry of the same name.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rx;

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\EventAuditLogger;
use Psr\Log\LoggerInterface;

final readonly class PrescriptionDeletion
{
    public function __construct(
        private EventAuditLogger $auditLogger,
        private LoggerInterface $logger,
        private string $authUser,
        private string $authProvider,
    ) {
    }

    /**
     * Does nothing when the prescription does not exist.
     *
     * @throws SqlQueryException when a query fails, in which case neither row is deleted
     */
    public function delete(int $prescriptionId): void
    {
        $prescription = QueryUtils::querySingleRow(
            'SELECT patient_id, drug FROM prescriptions WHERE id = ?',
            [$prescriptionId]
        );
        if ($prescription === false) {
            return;
        }
        $patientId = is_numeric($prescription['patient_id']) ? (int) $prescription['patient_id'] : null;
        $drug = is_string($prescription['drug']) ? $prescription['drug'] : '';

        QueryUtils::inTransaction(static function () use ($prescriptionId, $patientId, $drug): void {
            if ($drug !== '') {
                QueryUtils::sqlStatementThrowException(
                    <<<'SQL'
                    DELETE FROM lists
                    WHERE pid = ? AND type = 'medication' AND title = ?
                    SQL,
                    [$patientId, $drug]
                );
            }
            QueryUtils::sqlStatementThrowException('DELETE FROM prescriptions WHERE id = ?', [$prescriptionId]);
        });

        if ($drug !== '') {
            $this->audit($drug . ' prescription/medication removed', $patientId);
        }
    }

    /**
     * The rows are already gone, so a failure here must not look like a failed deletion.
     *
     * If the request stops before this runs, the deletion is still on record: EventAuditLogger
     * logged both DELETE statements, on its own connection, as they ran.
     */
    private function audit(string $comments, ?int $patientId): void
    {
        try {
            $this->auditLogger->newEvent('delete', $this->authUser, $this->authProvider, 1, $comments, $patientId);
        } catch (\Doctrine\DBAL\Exception | \RuntimeException $e) {
            $this->logger->error('Could not write the audit event for a deleted prescription', [
                'event' => 'delete',
                'user' => $this->authUser,
                'group' => $this->authProvider,
                'success' => 1,
                'comments' => $comments,
                'patientId' => $patientId,
                'exception' => $e,
            ]);
        }
    }
}
