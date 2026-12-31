<?php

/**
 * Tests audit classification of SQL writes behind a comment or a WITH clause.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\PrefixedSqlWrite;
use OpenEMR\Common\Logging\Audit\SinkInterface;
use OpenEMR\Common\Logging\AuditConfig;
use OpenEMR\Common\Logging\BreakglassCheckerInterface;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Logging\EventCategory;
use ParagonIE\ConstantTime\Base64;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class PrefixedSqlWriteTest extends TestCase
{
    /**
     * @return array<string, array{string, string}>
     */
    public static function writeProvider(): array
    {
        return [
            'block comment' => ["/* note */ UPDATE patient_data SET fname = 'a' WHERE pid = 7", 'patient-record-update'],
            'parentheses in comment' => ['/* note (1) */ DELETE FROM patient_data WHERE pid = 7', 'patient-record-delete'],
            'dash comment' => ["-- note\nINSERT INTO patient_data (fname) VALUES ('a')", 'patient-record-insert'],
            'empty dash comment' => ["--\nUPDATE patient_data SET fname = 'a'", 'patient-record-update'],
            'hash comment' => ["# note\nREPLACE INTO patient_data (fname) VALUES ('a')", 'patient-record-replace'],
            'several comments' => ["/* one */ -- two\n  # three\n\tupdate patient_data SET fname = 'a'", 'patient-record-update'],
            'delete predicate' => ["/* trace */ DELETE FROM users WHERE username = 'billing'", 'security-administration-delete'],
            'executable comment' => ["/* trace */ UPDATE /*! patient_data */ SET fname = 'a' WHERE pid = 7", 'patient-record-update'],
            'mariadb executable comment' => ["/* trace */ UPDATE /*M! patient_data */ SET fname = 'a' WHERE pid = 7", 'patient-record-update'],
            'uncategorized table' => ['/* note */ UPDATE scratch_table SET value = 1', 'other-update'],
            'with update' => ["WITH target AS (SELECT id FROM users) UPDATE patient_data SET fname = 'a' WHERE pid IN (SELECT id FROM target)", 'patient-record-update'],
            'with delete' => ['WITH target AS (SELECT pid FROM patient_data WHERE pid = 7) DELETE FROM patient_data WHERE pid IN (SELECT pid FROM target)', 'patient-record-delete'],
            'comment before with' => ["-- note\nwith target as (select 1) delete from patient_data", 'patient-record-delete'],
            'with column list' => ["WITH target (a, b) AS (SELECT 1, 2) UPDATE patient_data SET fname = 'a'", 'patient-record-update'],
            'several ctes' => ["WITH RECURSIVE a AS (SELECT (1)), /* c */ b AS (SELECT 2) -- c\nUPDATE patient_data SET fname = 'a'", 'patient-record-update'],
            'quoted parentheses' => ["WITH `) x` AS (SELECT ')', \"it\"\"s )\", 'a\\')', 'b'')' /* ) */ -- )\n) UPDATE patient_data SET fname = 'a'", 'patient-record-update'],
            'arithmetic minus' => ["WITH x AS (SELECT 5--1, 4/2) UPDATE patient_data SET fname = 'a'", 'patient-record-update'],
            'unprefixed' => ["UPDATE patient_data SET fname = 'a'", 'patient-record-update'],
            'comment after verb with parenthesis' => ["/* trace */ UPDATE /* batch (1) */ patient_data SET fname = 'a' WHERE pid = 7", 'patient-record-update'],
            'line comment after verb with parenthesis' => ["-- trace
UPDATE -- batch (1)
patient_data SET fname = 'a' WHERE pid = 7", 'patient-record-update'],
            'parenthesized update target after a comment' => ["/* trace */ UPDATE (patient_data) SET fname = 'a' WHERE pid = 7", 'patient-record-update'],
            'parenthesized update target after with' => ["WITH x AS (SELECT 7 AS pid) UPDATE (patient_data AS p JOIN x ON p.pid = x.pid) SET p.fname = 'a'", 'patient-record-update'],
            'update target parenthesis with no space' => ["/* trace */ UPDATE(patient_data) SET fname = 'a' WHERE pid = 7", 'patient-record-update'],
            'update target parenthesis with no space after with' => ["WITH x AS (SELECT 7 AS pid) UPDATE(patient_data AS p JOIN x ON p.pid = x.pid) SET p.fname = 'a'", 'patient-record-update'],
            'low priority update target parenthesis with no space' => ["/* trace */ UPDATE LOW_PRIORITY(patient_data) SET fname = 'a'", 'patient-record-update'],
            'ignore update target parenthesis with no space' => ["/* trace */ UPDATE IGNORE(patient_data) SET fname = 'a'", 'patient-record-update'],
        ];
    }

    #[DataProvider('writeProvider')]
    public function testWriteIsRecordedAsAWriteWithoutSelectLogging(string $sql, string $event): void
    {
        $events = $this->audit($sql, false);

        self::assertCount(1, $events);
        self::assertSame($event, $events[0]->event);
        self::assertSame($sql, Base64::decode($events[0]->comments, true));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function readProvider(): array
    {
        return [
            'commented select' => ['/* note */ SELECT fname FROM patient_data'],
            'column named like a verb' => ["# a comment\nSELECT fname,\nupdated FROM patient_data"],
            'with select' => ["WITH x AS (SELECT REPLACE(fname, 'a', 'b') FROM patient_data) SELECT * FROM x, patient_data"],
            'with select replace call' => ["WITH x AS (SELECT 1) SELECT REPLACE(fname, 'a', 'b') FROM patient_data, x"],
            'verb only in comment' => ["/* UPDATE patient_data SET fname = 'a' */ SELECT fname FROM patient_data"],
            'word starting with verb' => ['/* note */ updated_at FROM patient_data'],
        ];
    }

    #[DataProvider('readProvider')]
    public function testOtherStatementsStaySelects(string $sql): void
    {
        self::assertSame([], $this->audit($sql, false));

        $events = $this->audit($sql, true);
        self::assertCount(1, $events);
        self::assertSame('patient-record-select', $events[0]->event);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unrecognizedProvider(): array
    {
        return [
            'empty' => [''],
            'only a comment' => ['-- UPDATE t'],
            'unterminated block comment' => ['/* UPDATE t SET a = 1'],
            'unterminated cte' => ['WITH x AS (SELECT 1 UPDATE t SET a = 1'],
            'unterminated string' => ["WITH x AS (SELECT ') UPDATE t SET a = 1"],
            'with nothing' => ['WITH'],
            'column list without body' => ['WITH x (a) AS b'],
            'parenthesized select' => ['WITH x AS (SELECT 1) (SELECT 2)'],
            'replace call' => ['WITH x AS (SELECT 1) REPLACE (a, b, c)'],
            'closed cte with nothing after' => ['WITH x AS (SELECT 1)'],
            'mysql executable comment' => ['/*!50000 */ UPDATE t SET a = 1'],
            'mariadb executable comment' => ['/*M!100201 */ UPDATE t SET a = 1'],
            'executable comment inside cte' => ["WITH x AS (SELECT 1 /*!99999 ) UPDATE patient_data SET fname = 'a' */) SELECT * FROM x"],
            'mariadb executable comment inside cte' => ["WITH x AS (SELECT 1 /*M!999999 ) UPDATE patient_data SET fname = 'a' */) SELECT * FROM x"],
            'executable comment before cte body' => ["WITH /*!99999 x AS (SELECT 1) UPDATE patient_data SET fname = 'a' */ x AS (SELECT 1) SELECT * FROM x"],
        ];
    }

    #[DataProvider('unrecognizedProvider')]
    public function testUnrecognizedStatementsAreNotPrefixedWrites(string $sql): void
    {
        self::assertNull(PrefixedSqlWrite::find($sql));
    }

    public function testStatementStartsAtTheVerb(): void
    {
        $write = PrefixedSqlWrite::find('/* note */ WITH x AS (SELECT 1) DELETE FROM t');

        self::assertNotNull($write);
        self::assertSame('delete', $write->verb);
        self::assertSame('DELETE FROM t', $write->statement);
    }

    public function testUnprefixedWriteKeepsCommentParenthesisTruncation(): void
    {
        $events = $this->audit("UPDATE /* batch (1) */ patient_data SET fname = 'a' WHERE pid = 7", false);

        self::assertCount(1, $events);
        self::assertSame('other-update', $events[0]->event);
    }

    public function testCommentTextDoesNotChooseTheTableForAPrefixedWrite(): void
    {
        $sql = "/* trace */ UPDATE /* billing (1) */ users SET active = 1";
        $events = $this->audit($sql, false);

        self::assertCount(1, $events);
        self::assertSame('security-administration-update', $events[0]->event);
    }

    public function testCommentTextDoesNotChooseTheSubtypeForAPrefixedWrite(): void
    {
        $events = $this->audit("/* lists 'allergy' */ DELETE FROM lists WHERE id = 5", false);
        self::assertCount(1, $events);
        self::assertNotSame('Allergy', $events[0]->category);

        $events = $this->audit("/* lists 'allergy' */ DELETE FROM lists WHERE type = ?", false, ['medication']);
        self::assertCount(1, $events);
        self::assertSame('Medication', $events[0]->category);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function clauseWhitespaceProvider(): array
    {
        return [
            // No parenthesis comes before 'billing', so only the clause keyword can end the table part.
            'crlf after set' => ["/* trace */ UPDATE users SET\r\nusername = 'billing'", 'security-administration-update'],
            'carriage return before set' => ["/* trace */ UPDATE users\rSET username = 'billing'", 'security-administration-update'],
            'tab before set' => ["/* trace */ UPDATE users\tSET username = 'billing'", 'security-administration-update'],
            'form feed after where' => ["/* trace */ DELETE FROM users WHERE\fusername = 'billing'", 'security-administration-delete'],
            'vertical tab after insert set' => ["/* trace */ INSERT INTO users SET\vusername = 'billing'", 'security-administration-insert'],
            'vertical tab after set' => ["/* trace */ UPDATE users SET\x0busername = 'billing'", 'security-administration-update'],
        ];
    }

    #[DataProvider('clauseWhitespaceProvider')]
    public function testAnyWhitespaceEndsTheTablePartOfAPrefixedWrite(string $sql, string $event): void
    {
        $events = $this->audit($sql, false);

        self::assertCount(1, $events);
        self::assertSame($event, $events[0]->event);
    }

    public function testPrefixedUpdateIncludesGroupedTableAfterJoinUntilTopLevelSet(): void
    {
        $events = $this->audit("/* trace */ UPDATE users JOIN (patient_data)SET active = 1", false);

        self::assertCount(1, $events);
        self::assertSame('patient-record-update', $events[0]->event);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function insertSourceProvider(): array
    {
        return [
            'insert select with where' => ["/* trace */ INSERT INTO users
SELECT * FROM users WHERE username = 'billing'", 'security-administration-insert'],
            'insert select from' => ['/* trace */ INSERT INTO users SELECT * FROM billing', 'security-administration-insert'],
            'replace select from' => ['/* trace */ REPLACE INTO users SELECT * FROM billing', 'security-administration-replace'],
            'insert select after with prefix' => ['WITH x AS (SELECT 1) INSERT INTO users SELECT * FROM billing', 'security-administration-insert'],
            'insert with source' => ['/* trace */ INSERT INTO users WITH x AS (SELECT 1) SELECT * FROM billing', 'security-administration-insert'],
            'insert table source' => ['/* trace */ INSERT INTO users TABLE billing', 'security-administration-insert'],
            'insert grouped select source' => ['/* trace */ INSERT INTO users (SELECT * FROM billing)', 'security-administration-insert'],
            'insert select after closing parenthesis' => ['/* trace */ INSERT INTO users(username)SELECT username FROM billing', 'security-administration-insert'],
            'patient target with users source' => ['/* trace */ INSERT INTO patient_data SELECT * FROM users', 'patient-record-insert'],
            'select with no space before star' => ['/* trace */ INSERT INTO users SELECT*FROM billing', 'security-administration-insert'],
            'select right after quoted target' => ['/* trace */ INSERT INTO `users`SELECT * FROM billing', 'security-administration-insert'],
            'select right before quoted column' => ['/* trace */ INSERT INTO users SELECT`username` FROM billing', 'security-administration-insert'],
            'table right before quoted source' => ['/* trace */ INSERT INTO users TABLE`billing`', 'security-administration-insert'],
            'target name containing select' => ['/* trace */ INSERT INTO users_select_log SELECT * FROM billing', 'security-administration-insert'],
        ];
    }

    #[DataProvider('insertSourceProvider')]
    public function testPrefixedInsertSourceDoesNotChooseTheCategory(string $sql, string $event): void
    {
        $events = $this->audit($sql, false);

        self::assertCount(1, $events);
        self::assertSame($event, $events[0]->event);
        self::assertSame($sql, Base64::decode($events[0]->comments, true));
    }

    public function testQuotedSelectDoesNotEndThePrefixedInsertTarget(): void
    {
        $events = $this->audit("/* trace */ INSERT INTO `audit select users` SELECT * FROM billing", false);

        self::assertCount(1, $events);
        self::assertSame('security-administration-insert', $events[0]->event);
    }

    public function testUnprefixedInsertSelectKeepsItsHandling(): void
    {
        $events = $this->audit('INSERT INTO users SELECT * FROM billing', false);

        self::assertCount(1, $events);
        self::assertSame('patient-record-insert', $events[0]->event);
    }

    public function testUnprefixedUpdateStillStopsAtParenthesis(): void
    {
        $events = $this->audit("UPDATE users JOIN x ON (billing.id = users.id) SET active = 1", false);

        self::assertCount(1, $events);
        self::assertSame('security-administration-update', $events[0]->event);
    }

    public function testQuotedTabInWhereLiteralDoesNotCutDeleteTarget(): void
    {
        $events = $this->audit(
            "/* trace */ DELETE p FROM (SELECT ' where\t' AS marker) AS x JOIN patient_data AS p ON p.pid=7",
            false,
        );

        self::assertCount(1, $events);
        self::assertSame('patient-record-delete', $events[0]->event);
    }

    public function testLeadingBindDoesNotChooseTheSubtype(): void
    {
        $sql = 'WITH x AS (SELECT ? AS t) DELETE FROM lists WHERE id = ?';
        $events = $this->audit($sql, false, ['allergy', '5']);
        self::assertCount(1, $events);
        self::assertNotSame('Allergy', $events[0]->category);

        $events = $this->audit($sql, false, [1 => 'allergy', 2 => '5']);
        self::assertCount(1, $events);
        self::assertNotSame('Allergy', $events[0]->category);
    }

    /**
     * @param array<int, string>|null $binds
     * @return list<Event>
     */
    private function audit(string $sql, bool $queryEvents, ?array $binds = null): array
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', 'clinician');
        $session->set('authProvider', 'Default');
        $session->set('pid', 7);

        $sink = new class implements SinkInterface {
            /** @var list<Event> */
            public array $events = [];

            public function record(Event $event): void
            {
                $this->events[] = $event;
            }
        };

        $logger = new EventAuditLogger(
            sink: $sink,
            session: $session,
            config: new AuditConfig(
                enabled: true,
                forceBreakglass: false,
                queryEvents: $queryEvents,
                httpRequestEvents: false,
                enabledEventTypes: EventCategory::cases(),
            ),
            breakglassChecker: self::createStub(BreakglassCheckerInterface::class),
            clock: new FrozenClock(new \DateTimeImmutable('2026-01-15 10:30:00')),
        );
        $logger->auditSQLEvent($sql, true, $binds);

        return $sink->events;
    }
}
