<?php

/**
 * Database test of the audit chain writer and reader.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Common\Logging;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\AuditChainFailure;
use OpenEMR\Common\Logging\Audit\AuditChainFailureItem;
use OpenEMR\Common\Logging\Audit\AuditChainKey;
use OpenEMR\Common\Logging\Audit\AuditChainReader;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\LogTablesSink;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class AuditChainDatabaseTest extends TestCase
{
    private const string DAY = '2091-05-06';

    private Connection $conn;

    private LogTablesSink $sink;

    private string $key;

    private int $floor = 0;

    /** @var array<string, mixed>|false */
    private array|false $savedAnchor = false;

    protected function setUp(): void
    {
        $site = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        $this->key = AuditChainKey::fromSiteDirectory($site, false)->value();
        $this->conn = self::connect();
        $this->savedAnchor = $this->conn->fetchAssociative('SELECT * FROM log_chain_anchor WHERE id = 1');
        $this->floor = self::int($this->conn->fetchOne('SELECT COALESCE(MAX(id), 0) FROM log'));
        $this->sink = new LogTablesSink(conn: $this->conn, chainKey: $this->key, logger: new NullLogger());
        // The first row absorbs any damage an earlier test left in the shared chain.
        if ($this->savedAnchor === false) {
            $this->conn->executeStatement(AuditChain::genesisAnchorStatement(), AuditChain::genesisAnchorValues($this->key));
        }
        $this->write('2091-05-01 00:00:00');
    }

    protected function tearDown(): void
    {
        if ($this->conn->isTransactionActive()) {
            $this->conn->rollBack();
        }
        $this->conn->executeStatement('DELETE FROM log_chain_link WHERE log_id > ?', [$this->floor]);
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id > ?', [$this->floor]);
        $this->conn->executeStatement('DELETE FROM log WHERE id > ?', [$this->floor]);
        $this->conn->executeStatement('DELETE FROM log_chain_anchor');
        if ($this->savedAnchor !== false) {
            $this->conn->insert('log_chain_anchor', $this->savedAnchor);
        }
        $this->conn->close();
    }

    public function testAnIntactChainMatchesTheAnchor(): void
    {
        $this->write();
        $this->write();
        $report = AuditChainReader::report(self::DAY . ' 00:00:00', self::DAY . ' 23:59:59');
        self::assertSame([], $report['failures']);
        self::assertTrue($report['anchored']);
    }

    public function testATailDeletedWithACopiedAnchorIsReported(): void
    {
        $kept = $this->write();
        $this->write();
        $this->write();
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id > ?', [$kept]);
        $this->conn->executeStatement('DELETE FROM log WHERE id > ?', [$kept]);
        $chain = $this->conn->fetchOne('SELECT chain FROM log_comment_encrypt WHERE log_id = ?', [$kept]);
        $this->conn->executeStatement('UPDATE log_chain_anchor SET log_id = ?, chain = ? WHERE id = 1', [$kept, $chain]);

        $report = AuditChainReader::report(self::DAY . ' 00:00:00', self::DAY . ' 23:59:59');
        self::assertContains(AuditChainFailure::Anchor, self::kinds($report['failures']));
        self::assertFalse($report['anchored']);

        $this->write();
        self::assertContains(AuditChainFailure::Anchor, self::kinds(self::failures()));
    }

    public function testADeletedAnchorIsReported(): void
    {
        $this->conn->executeStatement('DELETE FROM log_chain_anchor');
        self::assertContains(AuditChainFailure::Anchor, self::kinds(self::failures()));
    }

    public function testAnEditedBusyRowIsReportedAfterTheNextWrite(): void
    {
        $this->write();
        [, $second] = $this->writeWhileBusy(2);
        $this->write();

        $this->conn->executeStatement('UPDATE log SET user = ? WHERE id = ?', ['mallory', $second]);
        $row = $this->conn->fetchAssociative(
            'SELECT date, event, category, user, groupname, comments, user_notes, patient_id, success, crt_user, log_from, menu_item_id, ccda_doc_id FROM log WHERE id = ?',
            [$second],
        );
        self::assertIsArray($row);
        $this->conn->executeStatement(
            'UPDATE log_comment_encrypt SET checksum = ? WHERE log_id = ?',
            [AuditChain::boundedChecksum(array_values($row)), $second],
        );
        self::assertNotSame([], self::tampering());
    }

    public function testBusyRowsAreCountedUntilTheNextWriteLinksThem(): void
    {
        $this->write();
        [$first] = $this->writeWhileBusy(2);
        $failures = self::failures();
        self::assertSame([AuditChainFailure::Deferred], self::kinds($failures));
        self::assertSame((string) $first, $failures[0]->id);
        self::assertSame(2, $failures[0]->count);

        $this->write();
        self::assertSame([], self::failures());
    }

    public function testLinkingLeavesTheSealedRowUnchanged(): void
    {
        $this->write();
        [$busy] = $this->writeWhileBusy(1);
        $query = 'SELECT version, chain FROM log_comment_encrypt WHERE log_id = ?';
        $sealed = $this->conn->fetchAssociative($query, [$busy]);
        self::assertIsArray($sealed);
        self::assertSame(7, self::int($sealed['version'] ?? null));

        $this->write();
        self::assertSame($sealed, $this->conn->fetchAssociative($query, [$busy]));
        self::assertSame([], self::failures());
    }

    public function testADeletedLinkRecordIsReported(): void
    {
        $this->write();
        [$busy] = $this->writeWhileBusy(1);
        $this->write();
        $this->conn->executeStatement('DELETE FROM log_chain_link WHERE log_id = ?', [$busy]);
        self::assertContains(AuditChainFailure::Break, self::kinds(self::failures()));
    }

    public function testRowsWithoutAKeyAreAllCounted(): void
    {
        $this->write();
        $unkeyed = new LogTablesSink(conn: $this->conn, logger: new NullLogger());
        $unkeyed->record(self::event(self::DAY . ' 12:00:00'));
        $unkeyed->record(self::event(self::DAY . ' 12:00:00'));
        $this->write();
        $failures = self::failures();
        self::assertSame([AuditChainFailure::Checksum], self::kinds($failures));
        self::assertSame(2, $failures[0]->count);
    }

    public function testADeletedDayIsReported(): void
    {
        $gone = $this->write();
        $this->write('2091-05-07 12:00:00');
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id = ?', [$gone]);
        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$gone]);
        self::assertContains(AuditChainFailure::Break, self::kinds(self::failures()));
    }

    public function testADeletedBusyRowIsReportedAfterTheNextWrite(): void
    {
        $this->write();
        [, $second] = $this->writeWhileBusy(2);
        $this->write();
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id = ?', [$second]);
        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$second]);
        self::assertContains(AuditChainFailure::Break, self::kinds(self::failures()));
    }

    /**
     * @return list<int>
     */
    private function writeWhileBusy(int $count): array
    {
        $holder = self::connect();
        $holder->beginTransaction();
        $holder->fetchOne('SELECT log_id FROM log_chain_anchor WHERE id = 1 FOR UPDATE');
        $ids = [];
        try {
            for ($i = 0; $i < $count; $i++) {
                $ids[] = $this->write();
            }
        } finally {
            $holder->rollBack();
            $holder->close();
        }

        return $ids;
    }

    private function write(string $date = self::DAY . ' 12:00:00'): int
    {
        $this->sink->record(self::event($date));

        return self::int($this->conn->fetchOne('SELECT MAX(id) FROM log'));
    }

    private static function event(string $date): Event
    {
        return new Event($date, 'chain-test', 'Other', 'tester', 'Default', 'dGVzdA==', '', null, 1, 'open-emr', null, null, null);
    }

    /**
     * @return list<AuditChainFailureItem>
     */
    private static function failures(): array
    {
        return AuditChainReader::report(self::DAY . ' 00:00:00', self::DAY . ' 23:59:59')['failures'];
    }

    /**
     * @return list<AuditChainFailure>
     */
    private static function tampering(): array
    {
        return array_values(array_filter(
            self::kinds(self::failures()),
            static fn (AuditChainFailure $kind): bool => in_array($kind, [AuditChainFailure::Break, AuditChainFailure::Content, AuditChainFailure::Missing], true),
        ));
    }

    /**
     * @param list<AuditChainFailureItem> $items
     * @return list<AuditChainFailure>
     */
    private static function kinds(array $items): array
    {
        return array_map(static fn (AuditChainFailureItem $item): AuditChainFailure => $item->kind, $items);
    }

    private static function connect(): Connection
    {
        $site = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');

        return DriverManager::getConnection(DatabaseConnectionOptions::forSite($site)->toDbalParams());
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
