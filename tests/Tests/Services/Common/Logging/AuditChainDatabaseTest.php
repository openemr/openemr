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
use OpenEMR\Common\Command\AuditChainKeyCommand;
use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\AuditChainConnectionRows;
use OpenEMR\Common\Logging\Audit\AuditChainEpoch;
use OpenEMR\Common\Logging\Audit\AuditChainEpochKind;
use OpenEMR\Common\Logging\Audit\AuditChainFailure;
use OpenEMR\Common\Logging\Audit\AuditChainFailureItem;
use OpenEMR\Common\Logging\Audit\AuditChainKey;
use OpenEMR\Common\Logging\Audit\AuditChainKeyChange;
use OpenEMR\Common\Logging\Audit\AuditChainKeyManager;
use OpenEMR\Common\Logging\Audit\AuditChainReader;
use OpenEMR\Common\Logging\Audit\AuditChainRefusal;
use OpenEMR\Common\Logging\Audit\AuditChainState;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\LogTablesSink;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

final class AuditChainDatabaseTest extends TestCase
{
    private const string DAY = '2091-05-06';

    /** Inside the TIMESTAMP range MySQL enforces, because api_log.created_time is a TIMESTAMP. */
    private const string API_DAY = '2031-05-06';

    private Connection $conn;

    private LogTablesSink $sink;

    private string $key;

    private int $floor = 0;

    private string $site = '';

    /** @var array<string, mixed>|false */
    private array|false $savedAnchor = false;

    /** @var list<array<string, mixed>> */
    private array $savedEpochs = [];

    private string $linkFloor = '0';

    /** @var list<int> */
    private array $savedLinks = [];

    /** @var list<int> */
    private array $savedPending = [];

    protected function setUp(): void
    {
        $site = OEGlobalsBag::getInstance()->getString('OE_SITE_DIR');
        $this->key = AuditChainKey::fromSiteDirectory($site, false)->value();
        $this->conn = self::connect();
        $this->savedAnchor = $this->conn->fetchAssociative('SELECT * FROM log_chain_anchor WHERE id = 1');
        // A table can keep a row for a log row that is gone, so the floor covers all of them.
        $this->floor = self::int($this->conn->fetchOne(
            <<<'SQL'
            SELECT GREATEST(
                (SELECT COALESCE(MAX(id), 0) FROM log),
                (SELECT COALESCE(MAX(log_id), 0) FROM log_comment_encrypt),
                (SELECT COALESCE(MAX(log_id), 0) FROM api_log),
                (SELECT COALESCE(MAX(log_id), 0) FROM log_chain_link),
                (SELECT COALESCE(MAX(log_id), 0) FROM log_chain_pending)
            )
            SQL,
        ));
        // The first write links rows that were already waiting and takes them out of the queue.
        $this->savedPending = array_map(self::int(...), $this->conn->fetchFirstColumn('SELECT log_id FROM log_chain_pending'));
        $this->savedEpochs = $this->conn->fetchAllAssociative('SELECT * FROM log_chain_epoch');
        $this->conn->executeStatement('DELETE FROM log_chain_epoch');
        // Linking only adds records above the anchor the test started with.
        $this->linkFloor = (string) self::int($this->savedAnchor === false ? 0 : ($this->savedAnchor['log_id'] ?? 0));
        $this->savedLinks = array_map(self::int(...), $this->conn->fetchFirstColumn('SELECT log_id FROM log_chain_link WHERE log_id > ?', [$this->linkFloor]));
        $this->sink = new LogTablesSink(conn: $this->conn, chainKey: $this->key, logger: new NullLogger());
        // The first row absorbs any damage an earlier test left in the shared chain.
        if ($this->savedAnchor === false) {
            $this->conn->executeStatement(AuditChain::genesisAnchorStatement(), AuditChain::genesisAnchorValues($this->key));
        } elseif ($this->savedEpochs !== []) {
            // Without its epochs the anchor needs the first epoch's signature.
            $chain = $this->savedAnchor['chain'] ?? '';
            $this->conn->executeStatement(
                'UPDATE log_chain_anchor SET mac = ? WHERE id = 1',
                [AuditChain::anchorMac($this->linkFloor, is_string($chain) ? $chain : '', $this->key)],
            );
        }
        $this->write('2091-05-01 00:00:00');
    }

    protected function tearDown(): void
    {
        if ($this->conn->isTransactionActive()) {
            $this->conn->rollBack();
        }
        $this->conn->executeStatement('DELETE FROM log_chain_epoch');
        foreach ($this->savedEpochs as $epoch) {
            $this->conn->insert('log_chain_epoch', $epoch);
        }
        if ($this->site !== '') {
            (new Filesystem())->remove($this->site);
        }
        $this->conn->executeStatement('DELETE FROM log_chain_pending WHERE log_id > ?', [$this->floor]);
        $this->conn->executeStatement('DELETE FROM log_chain_link WHERE log_id > ?', [$this->floor]);
        foreach ($this->conn->fetchFirstColumn('SELECT log_id FROM log_chain_link WHERE log_id > ?', [$this->linkFloor]) as $link) {
            if (!in_array(self::int($link), $this->savedLinks, true)) {
                $this->conn->executeStatement('DELETE FROM log_chain_link WHERE log_id = ?', [self::int($link)]);
            }
        }
        foreach ($this->savedPending as $pending) {
            $this->conn->executeStatement('INSERT IGNORE INTO log_chain_pending (log_id) VALUES (?)', [$pending]);
        }
        $this->conn->executeStatement('DELETE FROM api_log WHERE log_id > ?', [$this->floor]);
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
        self::assertContains(AuditChainFailure::Anchor, self::kinds(self::failures()));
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
        self::assertContains(AuditChainFailure::Anchor, self::kinds(self::failures()));
    }

    public function testARestartAfterKeyLossChainsAgainAndKeepsHistory(): void
    {
        $old = $this->write();
        $before = $this->conn->fetchAssociative('SELECT * FROM log_comment_encrypt WHERE log_id = ?', [$old]);
        $manager = $this->manager(false);
        self::assertSame([AuditChainFailure::Key], self::kinds($this->siteFailures()));

        $epoch = $manager->apply(self::change(AuditChainEpochKind::Restart));
        self::assertSame(AuditChainState::KeyMissing, $epoch->previousState);
        self::assertSame((string) $old, $epoch->previousLogId);
        self::assertSame('Jane Doe', $this->conn->fetchOne('SELECT user FROM log WHERE event = ? AND id > ?', ['audit-chain-restart', $old]));
        self::assertSame($before, $this->conn->fetchAssociative('SELECT * FROM log_comment_encrypt WHERE log_id = ?', [$old]));

        $this->writeWithSiteKey('2091-05-09 12:00:00');
        $this->writeWithSiteKey('2091-05-09 12:00:01');
        self::assertSame(
            [AuditChainFailure::Restart, AuditChainFailure::Unverified],
            self::kinds($this->siteFailures()),
        );
        self::assertSame([AuditChainFailure::EarlierRestart], self::kinds($this->siteFailures('2091-05-09')));
        self::assertStringContainsString('restore without sites', $this->siteFailures()[0]->message());

        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id = ?', [$old]);
        self::assertContains(AuditChainFailure::Epoch, self::kinds($this->siteFailures()));
    }

    public function testARestartReplacesADeletedAnchorAndKeepsTheOldKey(): void
    {
        $this->write();
        $manager = $this->manager(true);
        $this->conn->executeStatement('DELETE FROM log_chain_anchor');
        $epoch = $manager->apply(self::change(AuditChainEpochKind::Restart));
        self::assertSame(AuditChainState::AnchorMissing, $epoch->previousState);
        self::assertSame(AuditChainEpoch::keyId($this->key), $epoch->previousKeyId);
        self::assertSame([AuditChainFailure::Restart], self::kinds($this->siteFailures()));
    }

    public function testARestartKeepsTheOldKeyAfterAnEarlierBreak(): void
    {
        $gone = $this->write();
        $this->write();
        $this->write();
        $manager = $this->manager(true);
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id = ?', [$gone]);
        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$gone]);
        $this->conn->executeStatement('DELETE FROM log_chain_anchor');
        $epoch = $manager->apply(self::change(AuditChainEpochKind::Restart));
        self::assertSame(AuditChainEpoch::keyId($this->key), $epoch->previousKeyId);
        self::assertContains(AuditChainFailure::Break, self::kinds($this->siteFailures()));
    }

    public function testARestartDoesNotKeepAKeyThatDidNotSignTheChain(): void
    {
        $this->write();
        $manager = $this->manager(false);
        AuditChainKey::activate($this->site, AuditChainKey::generate());
        $this->conn->executeStatement('DELETE FROM log_chain_anchor');
        $epoch = $manager->apply(self::change(AuditChainEpochKind::Restart));
        self::assertSame('', $epoch->previousKeyId);
    }

    public function testAClearedLinkBeforeARestartDoesNotBlockARotation(): void
    {
        $cleared = $this->write();
        $this->conn->executeStatement('UPDATE log_comment_encrypt SET chain = NULL WHERE log_id = ?', [$cleared]);
        $manager = $this->cleanManager();
        $this->write();
        $epoch = $manager->apply(self::change(AuditChainEpochKind::Rotation));
        self::assertSame(AuditChainState::Verified, $epoch->previousState);
        self::assertContains(AuditChainFailure::Missing, self::kinds($this->siteFailures()));
    }

    public function testABusyWriteIsNotSealedWithALostKey(): void
    {
        $manager = $this->manager(true);
        $this->sink = new LogTablesSink(conn: $this->conn, siteDir: $this->site, logger: new NullLogger());
        $this->write();
        (new Filesystem())->remove($this->site . '/documents/logs_and_misc/audit-chain.key');
        [$busy] = $this->writeWhileBusy(1);
        self::assertSame(6, self::int($this->conn->fetchOne('SELECT version FROM log_comment_encrypt WHERE log_id = ?', [$busy])));

        $manager->apply(self::change(AuditChainEpochKind::Restart));
        [$next] = $this->writeWhileBusy(1);
        self::assertSame(7, self::int($this->conn->fetchOne('SELECT version FROM log_comment_encrypt WHERE log_id = ?', [$next])));
        $epoch = $manager->apply(self::change(AuditChainEpochKind::Rotation));
        self::assertSame(AuditChainState::Verified, $epoch->previousState);
    }

    public function testABusyWriteIsNotSealedWithAReplacedKey(): void
    {
        $this->manager(true);
        $other = $this->site;
        $this->sink = new LogTablesSink(conn: $this->conn, siteDir: $other, logger: new NullLogger());
        $this->write();
        try {
            // Another web server restarts the chain and this one still has the old key.
            $this->manager(false)->apply(self::change(AuditChainEpochKind::Restart));
            [$busy] = $this->writeWhileBusy(1);
            self::assertSame(6, self::int($this->conn->fetchOne('SELECT version FROM log_comment_encrypt WHERE log_id = ?', [$busy])));
        } finally {
            (new Filesystem())->remove($other);
        }
    }

    public function testARotationContinuesTheChain(): void
    {
        $manager = $this->cleanManager();
        $this->write();
        $this->writeWhileBusy(1);
        $running = new LogTablesSink(conn: $this->conn, siteDir: $this->site, logger: new NullLogger());
        $running->record(self::event(self::DAY . ' 12:00:00'));

        $tester = new CommandTester(new AuditChainKeyCommand($manager));
        $status = $tester->execute(['action' => 'rotate', '--actor' => 'Jane Doe', '--reason' => 'Annual rotation', '--confirm' => true]);
        self::assertSame(0, $status, $tester->getDisplay());
        self::assertNotSame($this->key, AuditChainKey::current($this->site));
        self::assertSame($this->key, AuditChainKey::archived($this->site, AuditChainEpoch::keyId($this->key)));

        $running->record(self::event('2091-05-09 12:00:00'));
        self::assertContains(AuditChainFailure::Rotation, self::kinds($this->siteFailures()));
        self::assertSame([AuditChainFailure::EarlierRestart], self::kinds($this->siteFailures('2091-05-09')));

        // An interrupted swap leaves the retired key in place.
        AuditChainKey::activate($this->site, $this->key);
        $this->writeWithSiteKey('2091-05-09 12:00:01');
        self::assertSame([AuditChainFailure::EarlierRestart], self::kinds($this->siteFailures('2091-05-09')));

        $this->conn->executeStatement('UPDATE log_chain_epoch SET reason = ?', ['edited']);
        self::assertContains(AuditChainFailure::Epoch, self::kinds($this->siteFailures()));
    }

    public function testRotationWaitsForAnUncommittedDeferredRowBelowALaterCommit(): void
    {
        $manager = $this->cleanManager();
        $this->write();

        $deferred = self::connect();
        $database = $deferred->getDatabase();
        $lockName = 'oe-audit-deferred-' . md5(is_string($database) ? $database : '');
        self::assertSame(1, self::int($deferred->fetchOne('SELECT GET_LOCK(?, 5)', [$lockName])));
        $deferred->beginTransaction();
        $logData = [
            'date' => self::DAY . ' 12:00:00',
            'event' => 'deferred-open',
            'category' => 'Other',
            'user' => 'tester',
            'groupname' => 'Default',
            'comments' => 'dGVzdA==',
            'user_notes' => '',
            'patient_id' => null,
            'success' => 1,
            'crt_user' => '',
            'log_from' => 'open-emr',
            'menu_item_id' => null,
            'ccda_doc_id' => null,
        ];
        $deferred->insert('log', $logData);
        $deferredId = self::int($deferred->fetchOne('SELECT LAST_INSERT_ID()'));
        $checksum = AuditChain::boundedChecksum(array_values($logData));
        $seal = AuditChain::deferredSeal((string) $deferredId, $checksum, $this->key);
        $deferred->executeStatement(
            'INSERT INTO log_comment_encrypt (log_id, encrypt, checksum, checksum_api, version, chain) VALUES (?, ?, ?, ?, 7, ?)',
            [$deferredId, 'No', $checksum, '', $seal],
        );
        $deferred->executeStatement('INSERT INTO log_chain_pending (log_id) VALUES (?)', [$deferredId]);

        $laterId = $this->write(self::DAY . ' 12:00:01');
        self::assertGreaterThan($deferredId, $laterId);
        self::assertSame(0, self::int($this->conn->fetchOne('SELECT COUNT(*) FROM log WHERE id = ?', [$deferredId])));

        $root = dirname(__DIR__, 5);
        $code = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$conn = Doctrine\DBAL\DriverManager::getConnection(
    OpenEMR\BC\DatabaseConnectionOptions::forSite($argv[1] . '/sites/default')->toDbalParams(),
);
$manager = new OpenEMR\Common\Logging\Audit\AuditChainKeyManager(
    $conn,
    $argv[2],
    new class implements Psr\Clock\ClockInterface {
        public function now(): \DateTimeImmutable
        {
            return new \DateTimeImmutable('2091-05-06 13:00:00');
        }
    },
    new Psr\Log\NullLogger(),
);
$manager->apply(new OpenEMR\Common\Logging\Audit\AuditChainKeyChange(
    OpenEMR\Common\Logging\Audit\AuditChainEpochKind::Rotation,
    'Jane Doe',
    'wait for deferred row',
    'www-data',
));
PHP;
        $process = new Process([PHP_BINARY, '-r', $code, '--', $root, $this->site]);
        $process->setTimeout(40);
        $process->start();

        $deadline = microtime(true) + 8.0;
        $waiting = false;
        while (microtime(true) < $deadline) {
            $waiting = self::int($this->conn->fetchOne(
                "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE '%GET_LOCK%'",
            )) > 0;
            if ($waiting || !$process->isRunning()) {
                break;
            }
            usleep(50_000);
        }
        self::assertTrue($waiting, 'Rotation must wait for the open deferred write. ' . $process->getErrorOutput());

        $deferred->commit();
        $deferred->fetchOne('SELECT RELEASE_LOCK(?)', [$lockName]);
        $deferred->close();
        $exit = $process->wait();
        self::assertSame(0, $exit, $process->getErrorOutput() . $process->getOutput());

        $boundary = self::int($this->conn->fetchOne('SELECT after_log_id FROM log_chain_epoch ORDER BY epoch_no DESC LIMIT 1'));
        self::assertGreaterThanOrEqual($laterId, $boundary);
        self::assertGreaterThan($deferredId, $boundary);

        $this->writeWithSiteKey(self::DAY . ' 12:00:02');
        self::assertNotContains(AuditChainFailure::Epoch, self::kinds($this->siteFailures()));
    }

    public function testARotationIsNotedWhenTheRangeStartsWithItsEvent(): void
    {
        $this->cleanManager();
        $this->write();
        (new AuditChainKeyManager($this->conn, $this->site, self::clock('2091-05-07 09:00:00'), new NullLogger()))
            ->apply(self::change(AuditChainEpochKind::Rotation));
        $this->writeWithSiteKey('2091-05-08 12:00:00');

        self::assertSame(
            [AuditChainFailure::EarlierRestart, AuditChainFailure::Rotation],
            self::kinds($this->siteFailures('2091-05-07')),
        );
        self::assertSame([AuditChainFailure::EarlierRestart], self::kinds($this->siteFailures('2091-05-08')));
    }

    public function testARemovedEpochRecordIsReported(): void
    {
        $this->write();
        $this->cleanManager()->apply(self::change(AuditChainEpochKind::Rotation));
        $this->writeWithSiteKey('2091-05-09 12:00:00');
        $this->conn->executeStatement('DELETE FROM log_chain_epoch WHERE epoch_no = 2');
        self::assertContains(AuditChainFailure::Break, self::kinds($this->siteFailures()));
        self::assertContains(AuditChainFailure::Anchor, self::kinds($this->siteFailures('2091-05-09')));
    }

    public function testADeletedTailBeforeARotationIsReported(): void
    {
        $manager = $this->cleanManager();
        $tail = $this->write();
        $manager->apply(self::change(AuditChainEpochKind::Rotation));
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id = ?', [$tail]);
        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$tail]);
        self::assertContains(AuditChainFailure::Epoch, self::kinds($this->siteFailures()));
    }

    public function testAPlantedLinkRecordDoesNotStopWrites(): void
    {
        $this->write();
        [$busy] = $this->writeWhileBusy(1);
        $this->conn->insert('log_chain_link', ['log_id' => $busy, 'chain' => 'planted']);
        $next = $this->write();
        self::assertGreaterThan($busy, $next);
        self::assertContains(AuditChainFailure::Break, self::kinds(self::failures()));
    }

    public function testAHealthyChainIsNotRestarted(): void
    {
        $manager = $this->cleanManager();
        $this->expectException(AuditChainRefusal::class);
        $manager->apply(self::change(AuditChainEpochKind::Restart));
    }

    public function testADamagedChainIsNotRotated(): void
    {
        $gone = $this->write();
        $this->write();
        $manager = $this->manager(true);
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id = ?', [$gone]);
        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$gone]);
        $this->expectException(AuditChainRefusal::class);
        $manager->apply(self::change(AuditChainEpochKind::Rotation));
    }

    /**
     * Opens an epoch of its own, so damage other tests left in the shared
     * chain does not block a rotation.
     */
    private function cleanManager(): AuditChainKeyManager
    {
        $manager = $this->manager(false);
        $manager->apply(self::change(AuditChainEpochKind::Restart));
        $this->key = AuditChainKey::current($this->site);
        $this->sink = new LogTablesSink(conn: $this->conn, chainKey: $this->key, logger: new NullLogger());

        return $manager;
    }

    private function manager(bool $withKey): AuditChainKeyManager
    {
        $this->site = sys_get_temp_dir() . '/audit-chain-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($this->site . '/documents/logs_and_misc');
        if ($withKey) {
            AuditChainKey::activate($this->site, $this->key);
        }

        return new AuditChainKeyManager($this->conn, $this->site, self::clock('2091-05-06 13:00:00'), new NullLogger());
    }

    private static function clock(string $now): ClockInterface
    {
        return new readonly class ($now) implements ClockInterface {
            public function __construct(private string $now)
            {
            }

            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable($this->now);
            }
        };
    }

    private static function change(AuditChainEpochKind $kind): AuditChainKeyChange
    {
        return new AuditChainKeyChange($kind, 'Jane Doe', 'restore without sites', 'www-data');
    }

    private function writeWithSiteKey(string $date): void
    {
        (new LogTablesSink(conn: $this->conn, siteDir: $this->site, logger: new NullLogger()))->record(self::event($date));
    }

    /**
     * @return list<AuditChainFailureItem>
     */
    private function siteFailures(string $day = self::DAY): array
    {
        $rows = new AuditChainConnectionRows($this->conn);
        $site = $this->site;
        $key = AuditChainReader::currentKey($rows, AuditChainKey::current($site), $site);
        if ($key === '') {
            return [new AuditChainFailureItem(AuditChainFailure::Key)];
        }

        return AuditChainReader::reportFrom($rows, $day . ' 00:00:00', $day . ' 23:59:59', $key, static fn (string $id): string => AuditChainKey::archived($site, $id))['failures'];
    }

    public function testADeletedLateSealedRowBelowAnchorIsReported(): void
    {
        $first = $this->write();
        // Hold a transaction on log_chain_anchor so a busy write seals a v7 row ($lateId)
        $lateIds = $this->writeWhileBusy(1);
        $lateId = $lateIds[0];
        // Next normal write ($later > $lateId) writes itself first, then links $lateId at linked_after_log_id = $later
        $later = $this->write();
        self::assertGreaterThan($first, $later);
        self::assertGreaterThan($lateId, $later);

        $linkRow = $this->conn->fetchAssociative('SELECT log_id, linked_after_log_id FROM log_chain_link WHERE log_id = ?', [$lateId]);
        self::assertIsArray($linkRow);
        self::assertTrue(is_numeric($linkRow['linked_after_log_id'] ?? null));
        self::assertGreaterThan($lateId, (int) $linkRow['linked_after_log_id']);
        self::assertSame([], self::tampering());

        // Deleting the final deferred link must be detected via the anchor
        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$lateId]);
        $this->conn->executeStatement('DELETE FROM log_comment_encrypt WHERE log_id = ?', [$lateId]);
        $this->conn->executeStatement('DELETE FROM log_chain_link WHERE log_id = ?', [$lateId]);

        self::assertContains(AuditChainFailure::Anchor, self::tampering());
    }

    public function testDeletingOnlyTheLogRowOfATailDeferredLinkBlocksRotationAndAllowsRestart(): void
    {
        $this->write();
        [$lateId] = $this->writeWhileBusy(1);
        $this->write();

        // Delete ONLY the log row of the tail deferred link (leaving log_comment_encrypt and log_chain_link intact)
        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$lateId]);

        self::assertContains(AuditChainFailure::Anchor, self::kinds(self::failures()));

        $manager = $this->manager(true);
        try {
            $manager->apply(self::change(AuditChainEpochKind::Rotation));
            self::fail('Rotation must refuse when the tail deferred link log row is deleted.');
        } catch (AuditChainRefusal $refusal) {
            self::assertStringContainsString('tail-missing', $refusal->getMessage());
        }

        $epoch = $manager->apply(self::change(AuditChainEpochKind::Restart));
        self::assertSame(AuditChainState::TailMissing, $epoch->previousState);
    }

    public function testLinksAtOnePositionAreReadInSigningOrder(): void
    {
        $manager = $this->cleanManager();
        $this->write();
        [$lower, $higher] = $this->writeWhileBusy(2);
        // The lower busy row is still open when the next write links the higher one.
        $this->conn->executeStatement('DELETE FROM log_chain_pending WHERE log_id = ?', [$lower]);
        $position = $this->write();
        $this->conn->insert('log_chain_pending', ['log_id' => $lower]);
        self::assertSame([AuditChainFailure::Restart, AuditChainFailure::Deferred], self::kinds($this->siteFailures()));

        // rotate links the lower row at the same position, after the higher one.
        $manager->apply(self::change(AuditChainEpochKind::Rotation));
        $links = $this->conn->fetchAllAssociative(
            'SELECT log_id, linked_after_log_id FROM log_chain_link WHERE log_id IN (?, ?) ORDER BY id',
            [$lower, $higher],
        );
        self::assertSame(
            [[$higher, $position], [$lower, $position]],
            array_map(static fn (array $link): array => [self::int($link['log_id']), self::int($link['linked_after_log_id'])], $links),
        );

        self::assertSame([AuditChainFailure::Restart, AuditChainFailure::Rotation], self::kinds($this->siteFailures()));
    }

    public function testTheWalkCrossesPagesWithLinksAndReportsADeletedLogRow(): void
    {
        for ($i = 0; $i < 497; $i++) {
            $this->write();
        }
        // Four links share one position, and the 500-row page ends between them.
        $busy = $this->writeWhileBusy(4);
        $this->write();
        self::assertSame(4, self::int($this->conn->fetchOne(
            'SELECT COUNT(*) FROM log_chain_link WHERE log_id IN (?, ?, ?, ?)',
            $busy,
        )));
        self::assertSame([], self::failures());

        $gone = 0;
        for ($i = 0; $i < 20; $i++) {
            $id = $this->write();
            if ($i === 10) {
                $gone = $id;
            }
        }
        self::assertSame([], self::failures());

        $this->conn->executeStatement('DELETE FROM log WHERE id = ?', [$gone]);
        $kinds = self::kinds(self::failures());
        self::assertContains(AuditChainFailure::Break, $kinds);
        self::assertNotContains(AuditChainFailure::Truncated, $kinds);
    }

    public function testReportOnAuditConnectionIgnoresApplicationTimeZoneForApiRows(): void
    {
        $previousRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $appConn = null;
        try {
            $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
            $apiEvent = new Event(
                self::API_DAY . ' 12:00:00',
                'api-call',
                'API',
                'tester',
                'Default',
                'dGVzdA==',
                '',
                1,
                1,
                'api',
                null,
                null,
                [
                    'user_id' => 1,
                    'client_id' => 'client1',
                    'patient_id' => 1,
                    'method' => 'GET',
                    'request' => '/apis/default/api/patient',
                    'request_url' => '/apis/default/api/patient',
                    'request_body' => '',
                    'response' => '200',
                ],
            );
            for ($i = 0; $i < 3; $i++) {
                $this->sink->record($apiEvent);
            }
            self::assertSame(
                3,
                self::int($this->conn->fetchOne('SELECT COUNT(*) FROM api_log WHERE log_id > ?', [$this->floor])),
                'The API rows must be stored for the time-zone check to mean anything.',
            );

            // Simulate application session running in a non-UTC time zone
            $appConn = self::connect();
            $appConn->executeStatement("SET SESSION time_zone = '+05:45'");
            $report = AuditChainReader::reportOnConnection(
                $this->conn,
                OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'),
                self::API_DAY . ' 00:00:00',
                self::API_DAY . ' 23:59:59',
            );
            self::assertTrue($report['anchored']);
            self::assertSame([], self::kinds($report['failures']));
            // Also verify that reading via the mismatched-TZ connection sees the shifted timestamp,
            // while AuditChainReader::reportOnConnection() on the audit connection remains clean.
            $tzMismatchReport = AuditChainReader::reportOnConnection(
                $appConn,
                OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'),
                self::API_DAY . ' 00:00:00',
                self::API_DAY . ' 23:59:59',
            );
            self::assertContains(AuditChainFailure::Content, self::kinds($tzMismatchReport['failures']));
        } finally {
            $appConn?->close();
            if ($previousRemoteAddr === null) {
                unset($_SERVER['REMOTE_ADDR']);
            } else {
                $_SERVER['REMOTE_ADDR'] = $previousRemoteAddr;
            }
        }
    }

    public function testWaitingWriteSucceedsWhenLockHolderLinksBusyRow(): void
    {
        [$busy] = $this->writeWhileBusy(1);

        $holder = self::connect();
        $holder->beginTransaction();
        $anchor = $holder->fetchAssociative('SELECT log_id, chain, mac FROM log_chain_anchor WHERE id = 1 FOR UPDATE');
        self::assertIsArray($anchor);
        $previous = is_string($anchor['chain'] ?? null) ? $anchor['chain'] : '';

        $waiter = $this->startWaitingWriter(null);
        try {
            $this->waitForAnchorWaiter();
            $holderSink = new LogTablesSink(conn: $holder, chainKey: $this->key, logger: new NullLogger());
            [$holderId, $chain] = $holderSink->appendChained(self::event(self::DAY . ' 12:00:00'), $previous, $this->key);
            $chain = $holderSink->linkDeferred($holderId, $chain, $this->key);
            $holder->executeStatement(
                'UPDATE log_chain_anchor SET log_id = ?, chain = ?, mac = ? WHERE id = 1',
                [$holderId, $chain, AuditChain::anchorMac($holderId, $chain, $this->key)],
            );
            $holder->commit();
        } finally {
            if ($holder->isTransactionActive()) {
                $holder->rollBack();
            }
            $holder->close();
            $this->finishWaitingWriter($waiter);
        }

        $versions = $this->conn->fetchFirstColumn(
            'SELECT version FROM log_comment_encrypt WHERE log_id > ? ORDER BY log_id ASC',
            [$busy],
        );
        self::assertGreaterThanOrEqual(2, count($versions));
        foreach ($versions as $version) {
            self::assertSame(5, self::int($version));
        }
        self::assertSame(0, self::int($this->conn->fetchOne('SELECT COUNT(*) FROM log_chain_pending WHERE log_id > ?', [$this->floor])));
        self::assertSame([], self::failures());
    }

    public function testWaitingWriteSucceedsWhenLockHolderRotatesKey(): void
    {
        $this->cleanManager();
        $this->write();

        $holder = self::connect();
        $holder->beginTransaction();
        $anchor = $holder->fetchAssociative('SELECT log_id, chain, mac FROM log_chain_anchor WHERE id = 1 FOR UPDATE');
        self::assertIsArray($anchor);
        $anchorId = (string) self::int($anchor['log_id'] ?? 0);

        $waiter = $this->startWaitingWriter($this->site);
        try {
            $this->waitForAnchorWaiter();
            (new AuditChainKeyManager($holder, $this->site, self::clock('2091-05-06 12:00:00'), new NullLogger()))
                ->apply(self::change(AuditChainEpochKind::Rotation));
            $holder->commit();
        } finally {
            if ($holder->isTransactionActive()) {
                $holder->rollBack();
            }
            $holder->close();
            $this->finishWaitingWriter($waiter);
        }

        $waiterRow = $this->conn->fetchAssociative(
            'SELECT l.id AS log_id, c.version FROM log l INNER JOIN log_comment_encrypt c ON c.log_id = l.id WHERE l.event = ? AND l.id > ? ORDER BY l.id DESC LIMIT 1',
            ['chain-test-waiter', $anchorId],
        );
        self::assertIsArray($waiterRow);
        self::assertGreaterThan((int) $anchorId, self::int($waiterRow['log_id'] ?? 0));
        self::assertSame(5, self::int($waiterRow['version'] ?? 0));
        $siteKinds = self::kinds($this->siteFailures());
        self::assertContains(AuditChainFailure::Rotation, $siteKinds);
        self::assertSame([], array_values(array_filter(
            $siteKinds,
            static fn (AuditChainFailure $kind): bool => in_array(
                $kind,
                [AuditChainFailure::Anchor, AuditChainFailure::Break, AuditChainFailure::Content, AuditChainFailure::Missing, AuditChainFailure::Epoch],
                true,
            ),
        )));
    }

    private function waitForAnchorWaiter(): void
    {
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $waiting = $this->conn->fetchOne(
                "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND INFO LIKE ? AND INFO LIKE ?",
                ['%log_chain_anchor%', '%FOR UPDATE%'],
            );
            if (self::int($waiting) > 0) {
                return;
            }
            usleep(20_000);
        }
        self::fail('Timed out waiting for the concurrent writer to block on the anchor lock.');
    }

    private function startWaitingWriter(?string $siteDir): Process
    {
        $root = dirname(__DIR__, 5);
        $code = <<<'PHP'
require $argv[1] . '/vendor/autoload.php';
$conn = Doctrine\DBAL\DriverManager::getConnection(
    OpenEMR\BC\DatabaseConnectionOptions::forSite($argv[1] . '/sites/default')->toDbalParams(),
);
$siteDir = $argv[2] !== '' ? $argv[2] : null;
$chainKey = $argv[3];
$sink = new OpenEMR\Common\Logging\Audit\LogTablesSink(
    conn: $conn,
    chainKey: $chainKey,
    logger: new Psr\Log\NullLogger(),
    siteDir: $siteDir,
);
$sink->record(new OpenEMR\Common\Logging\Audit\Event(
    $argv[4],
    'chain-test-waiter',
    'Other',
    'tester',
    'Default',
    'dGVzdA==',
    '',
    null,
    1,
    'open-emr',
    null,
    null,
    null,
));
PHP;
        $process = new Process([
            PHP_BINARY,
            '-r',
            $code,
            '--',
            $root,
            $siteDir ?? '',
            $siteDir === null ? $this->key : '',
            self::DAY . ' 12:00:01',
        ]);
        $process->setTimeout(30);
        $process->start();

        return $process;
    }

    private function finishWaitingWriter(Process $process): void
    {
        $exitCode = $process->wait();
        self::assertSame(0, $exitCode, 'Waiting writer failed: ' . $process->getErrorOutput());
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
            static fn (AuditChainFailure $kind): bool => in_array($kind, [AuditChainFailure::Anchor, AuditChainFailure::Break, AuditChainFailure::Content, AuditChainFailure::Missing], true),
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
