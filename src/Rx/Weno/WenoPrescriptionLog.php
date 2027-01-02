<?php

/**
 * Saves prescriptions from the WENO prescription log and maps its columns.
 *
 * Writes use the throwing QueryUtils API, so a failed row is reported to the
 * import instead of ending the request in HelpfulDie(). The database error goes
 * only to the server log: it holds SQL and can repeat values from the row.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    James DuRant <jdurant@ad.unc.edu>
 * @copyright Copyright (c) 2026 James DuRant <jdurant@ad.unc.edu>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rx\Weno;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use Psr\Log\LoggerInterface;

final readonly class WenoPrescriptionLog
{
    /** The columns that insert() and update() both write. */
    private const COLUMNS = [
        'date_added', 'patient_id', 'user_id', 'drug', 'quantity', 'refills',
        'substitute', 'note', 'rxnorm_drugcode', 'provider_id',
    ];

    /** @var \Closure(string, list<mixed>): mixed */
    private \Closure $insertQuery;

    /** @var \Closure(string, list<mixed>): mixed */
    private \Closure $statementQuery;

    private LoggerInterface $logger;

    /**
     * @param ?\Closure(string, list<mixed>): mixed $insertQuery defaults to QueryUtils::sqlInsert()
     * @param ?\Closure(string, list<mixed>): mixed $statementQuery defaults to QueryUtils::sqlStatementThrowException()
     */
    public function __construct(
        ?\Closure $insertQuery = null,
        ?\Closure $statementQuery = null,
        ?LoggerInterface $logger = null,
    ) {
        $this->insertQuery = $insertQuery ?? QueryUtils::sqlInsert(...);
        $this->statementQuery = $statementQuery ?? QueryUtils::sqlStatementThrowException(...);
        $this->logger = $logger ?? ServiceContainer::getLogger();
    }

    /**
     * The prescriptions.substitute code for the log's substitution column:
     * 1 substitution allowed, 2 not allowed, 0 not stated, null wording not recognized.
     *
     * WENO's full list of values is unconfirmed, so unknown wording is never read as an instruction.
     */
    public static function substituteValue(mixed $value): ?int
    {
        if ($value === null) {
            return 0;
        }
        if (!is_string($value)) {
            return null;
        }
        return match (strtolower(trim($value))) {
            '' => 0,
            'allowed' => 1,
            'not allowed' => 2,
            default => null,
        };
    }

    /**
     * @param array<string, mixed> $row
     * @return bool true when the row was written, false when the database rejected it
     */
    public function insert(array $row): bool
    {
        try {
            ($this->insertQuery)(
                'INSERT INTO prescriptions SET active = ?, date_added = ?, datetime = NOW(), patient_id = ?,'
                . ' provider_id = ?, drug = ?, quantity = ?, refills = ?, substitute = ?, note = ?,'
                . ' rxnorm_drugcode = ?, external_id = ?, indication = ?',
                [$row['active'] ?? null, ...self::values($row), $row['prescriptionguid'] ?? null]
            );
        } catch (SqlQueryException $e) {
            $this->logFailure($row, $e);
            return false;
        }
        return true;
    }

    /**
     * Updates the prescription saved for this WENO message (matched by indication).
     *
     * Leaves `active` alone, so a prescription that someone deactivated in the chart stays inactive.
     *
     * @param array<string, mixed> $row
     * @return bool true when the statement ran, false when the database rejected it
     */
    public function update(array $row): bool
    {
        try {
            ($this->statementQuery)(
                'UPDATE prescriptions SET date_added = ?, datetime = NOW(), patient_id = ?,'
                . ' provider_id = ?, drug = ?, quantity = ?, refills = ?, substitute = ?, note = ?,'
                . ' rxnorm_drugcode = ?, external_id = ? WHERE indication = ?',
                [...self::values($row), $row['prescriptionguid'] ?? null]
            );
        } catch (SqlQueryException $e) {
            $this->logFailure($row, $e);
            return false;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function logFailure(array $row, SqlQueryException $e): void
    {
        $this->logger->error('Could not save a prescription from the WENO log', [
            'messageId' => $row['prescriptionguid'] ?? null,
            'exception' => $e,
        ]);
    }

    /**
     * @param array<string, mixed> $row
     * @return list<mixed>
     */
    private static function values(array $row): array
    {
        return array_map(static fn(string $column): mixed => $row[$column] ?? null, self::COLUMNS);
    }
}
