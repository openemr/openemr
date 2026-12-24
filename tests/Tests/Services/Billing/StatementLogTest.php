<?php

/**
 * Database tests for recording a statement that went out: the invoices'
 * statement counts and the statement log rows, one per visit.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use OpenEMR\Billing\Statement\PageStatementRunSteps;
use OpenEMR\Billing\Statement\StatementDelivery;
use OpenEMR\Billing\Statement\StatementEmail;
use OpenEMR\Billing\Statement\StatementLog;
use OpenEMR\Billing\Statement\StatementLogEntry;
use OpenEMR\Billing\Statement\StatementPortal;
use OpenEMR\Billing\Statement\StatementVisit;
use OpenEMR\Common\Database\QueryUtils;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class StatementLogTest extends TestCase
{
    private const PID = 999931;
    private const OTHER_PID = 999932;
    private const TODAY = '2026-12-02';
    private const USER_ID = 7;
    private const DOCUMENT_ID = 99993815;
    private const OTHER_DOCUMENT_ID = 99993816;

    /** @var array<int, int> encounter => form_encounter.id */
    private array $ids = [];

    protected function setUp(): void
    {
        $this->cleanUp();
        $this->ids[99993101] = $this->addEncounter(self::PID, 99993101, 2);
        $this->ids[99993102] = $this->addEncounter(self::PID, 99993102, 0);
        $this->ids[99993201] = $this->addEncounter(self::OTHER_PID, 99993201, 0);
    }

    protected function tearDown(): void
    {
        $this->cleanUp();
    }

    public function testRecordingAStatementCountsEachInvoiceAndLogsEachVisit(): void
    {
        $this->steps()->recordStatement(self::PID, StatementDelivery::Pdf, [
            new StatementVisit($this->ids[99993101], 99993101, '30.00'),
            new StatementVisit($this->ids[99993102], 99993102, '20.50'),
        ], 812);

        $this->assertSame([
            [99993101, self::TODAY, 'mail', '30.00', 812, self::USER_ID],
            [99993102, self::TODAY, 'mail', '20.50', 812, self::USER_ID],
        ], $this->logged(self::PID));
        $this->assertSame([[99993101, 3, self::TODAY], [99993102, 1, self::TODAY], [99993201, 0, null]], $this->counts());
    }

    public function testAPortalStatementIsLoggedWithNoDocument(): void
    {
        $this->steps()->recordStatement(self::OTHER_PID, StatementDelivery::Portal, [
            new StatementVisit($this->ids[99993201], 99993201, '50.00'),
        ], null);

        $this->assertSame([[99993201, self::TODAY, 'portal', '50.00', null, self::USER_ID]], $this->logged(self::OTHER_PID));
        $this->assertSame([], $this->logged(self::PID));
    }

    public function testTheLogWritesNothingForAStatementWithNoVisits(): void
    {
        StatementLog::record(self::PID, StatementDelivery::Email, [], 812, self::TODAY, self::USER_ID);

        $this->assertSame([], $this->logged(self::PID));
    }

    public function testAVisitsStatementsReadBackOldestFirst(): void
    {
        $this->addDocument(self::DOCUMENT_ID, self::PID, false);
        $this->addDocument(self::OTHER_DOCUMENT_ID, self::OTHER_PID, false);
        $later = [new StatementVisit($this->ids[99993101], 99993101, '30.00'), new StatementVisit($this->ids[99993102], 99993102, '20.50')];
        StatementLog::record(self::PID, StatementDelivery::Email, $later, self::DOCUMENT_ID, '2026-12-01', self::USER_ID);
        StatementLog::record(self::PID, StatementDelivery::Portal, [$later[0]], null, '2026-11-01', self::USER_ID);
        StatementLog::record(self::OTHER_PID, StatementDelivery::Pdf, [new StatementVisit($this->ids[99993201], 99993201, '50.00')], self::OTHER_DOCUMENT_ID, '2026-11-15', self::USER_ID);

        $this->assertEquals([
            new StatementLogEntry('2026-11-01', 'portal', '30.00', null),
            new StatementLogEntry('2026-12-01', 'email', '30.00', self::DOCUMENT_ID),
        ], StatementLog::forVisit(self::PID, 99993101));
        $this->assertEquals([new StatementLogEntry('2026-12-01', 'email', '20.50', self::DOCUMENT_ID)], StatementLog::forVisit(self::PID, 99993102));
        $this->assertSame([], StatementLog::forVisit(self::OTHER_PID, 99993101));
    }

    public function testAStatementWhoseDocumentWasDeletedReadsBackWithNone(): void
    {
        $this->addDocument(self::DOCUMENT_ID, self::PID, true);
        StatementLog::record(self::PID, StatementDelivery::Pdf, [new StatementVisit($this->ids[99993101], 99993101, '30.00')], self::DOCUMENT_ID, '2026-12-01', self::USER_ID);

        $this->assertEquals([new StatementLogEntry('2026-12-01', 'mail', '30.00', null)], StatementLog::forVisit(self::PID, 99993101));
    }

    public function testAStatementWhoseDocumentWasMovedToAnotherPatientReadsBackWithNone(): void
    {
        $this->addDocument(self::DOCUMENT_ID, self::OTHER_PID, false);
        StatementLog::record(self::PID, StatementDelivery::Pdf, [new StatementVisit($this->ids[99993101], 99993101, '30.00')], self::DOCUMENT_ID, '2026-12-01', self::USER_ID);

        $this->assertEquals([new StatementLogEntry('2026-12-01', 'mail', '30.00', null)], StatementLog::forVisit(self::PID, 99993101));
    }

    private function steps(): PageStatementRunSteps
    {
        $session = new Session(new MockArraySessionStorage());
        return new PageStatementRunSteps(
            static fn(array $stmt): string => '',
            new StatementEmail(new NullLogger(), $session, ''),
            new StatementPortal(false, '', $session, null),
            false,
            false,
            self::TODAY,
            self::USER_ID,
        );
    }

    /**
     * @return list<array{int, ?string, string, string, ?int, int}>
     */
    private function logged(int $pid): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
                SELECT
                    encounter,
                    statement_date,
                    method,
                    amount,
                    document_id,
                    created_by
                FROM patient_statements
                WHERE pid = ?
                ORDER BY encounter
                SQL,
            [$pid]
        );
        $logged = [];
        foreach ($rows as $row) {
            $logged[] = [
                self::int($row['encounter'] ?? null),
                is_string($row['statement_date'] ?? null) ? $row['statement_date'] : null,
                is_string($row['method'] ?? null) ? $row['method'] : '',
                is_string($row['amount'] ?? null) ? $row['amount'] : '',
                is_numeric($row['document_id'] ?? null) ? (int) $row['document_id'] : null,
                self::int($row['created_by'] ?? null),
            ];
        }
        return $logged;
    }

    /**
     * @return list<array{int, int, ?string}>
     */
    private function counts(): array
    {
        $rows = QueryUtils::fetchRecords(
            "SELECT encounter, stmt_count, last_stmt_date FROM form_encounter WHERE pid IN (?, ?) ORDER BY encounter",
            [self::PID, self::OTHER_PID]
        );
        $counts = [];
        foreach ($rows as $row) {
            $date = $row['last_stmt_date'] ?? null;
            $counts[] = [self::int($row['encounter'] ?? null), self::int($row['stmt_count'] ?? null), is_string($date) ? substr($date, 0, 10) : null];
        }
        return $counts;
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function addEncounter(int $pid, int $encounter, int $stmtCount): int
    {
        return QueryUtils::sqlInsert(
            "INSERT INTO form_encounter (date, reason, facility_id, pid, encounter, provider_id, stmt_count) " .
            "VALUES ('2026-05-01 00:00:00', 'statement log test', 3, ?, ?, 1, ?)",
            [$pid, $encounter, $stmtCount]
        );
    }

    private function addDocument(int $id, int $pid, bool $deleted): void
    {
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO documents (id, foreign_id, mimetype, deleted) VALUES (?, ?, 'application/pdf', ?)",
            [$id, $pid, $deleted ? 1 : 0]
        );
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM documents WHERE id IN (?, ?)", [self::DOCUMENT_ID, self::OTHER_DOCUMENT_ID]);
        foreach ([self::PID, self::OTHER_PID] as $pid) {
            QueryUtils::sqlStatementThrowException("DELETE FROM patient_statements WHERE pid = ?", [$pid]);
            QueryUtils::sqlStatementThrowException("DELETE FROM form_encounter WHERE pid = ?", [$pid]);
        }
        $this->ids = [];
    }
}
