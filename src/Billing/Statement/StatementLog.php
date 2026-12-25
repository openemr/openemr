<?php

/**
 * The statement log (patient_statements): one row for each visit on each
 * statement sent, so a visit's statement history can be read back.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\Statement;

use OpenEMR\Common\Database\QueryUtils;

final class StatementLog
{
    /**
     * Log a statement that went out: a row for each of its visits, all
     * pointing at the same saved document (none for the portal).
     *
     * @param list<StatementVisit> $visits
     * @param string $statementDate Y-m-d
     */
    public static function record(
        int $pid,
        StatementDelivery $delivery,
        array $visits,
        ?int $documentId,
        string $statementDate,
        int $userId,
    ): void {
        foreach ($visits as $visit) {
            QueryUtils::sqlInsert(
                <<<'SQL'
                    INSERT INTO patient_statements
                    (pid, encounter, statement_date, method, amount, document_id, created_by)
                    VALUES (?, ?, ?, ?, ?, ?, ?)
                    SQL,
                [$pid, $visit->encounter, $statementDate, $delivery->logMethod(), $visit->amount, $documentId, $userId]
            );
        }
    }

    /**
     * The statements a visit has been on, oldest first. A statement whose
     * saved document has since been deleted, or moved to another patient,
     * has no document.
     *
     * @return list<StatementLogEntry>
     */
    public static function forVisit(int $pid, int $encounter): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT
                    ps.statement_date,
                    ps.method,
                    ps.amount,
                    d.id AS document_id
                FROM patient_statements AS ps
                LEFT JOIN
                    documents AS d
                    ON d.id = ps.document_id AND d.foreign_id = ps.pid AND d.deleted = 0
                WHERE ps.pid = ? AND ps.encounter = ?
                ORDER BY ps.statement_date, ps.id
                SQL,
            [$pid, $encounter]
        );
        $entries = [];
        foreach ($rows as $row) {
            $documentId = $row['document_id'] ?? null;
            $entries[] = new StatementLogEntry(
                statementDate: self::string($row, 'statement_date'),
                method: self::string($row, 'method'),
                amount: self::string($row, 'amount'),
                documentId: is_numeric($documentId) ? (int) $documentId : null,
            );
        }
        return $entries;
    }

    /**
     * @param array<mixed> $row
     */
    private static function string(array $row, string $key): string
    {
        $value = $row[$key] ?? '';
        return is_scalar($value) ? (string) $value : '';
    }
}
