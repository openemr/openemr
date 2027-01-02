<?php

/**
 * Tests for the audit chain key command and epoch records.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use Doctrine\DBAL\Connection;
use OpenEMR\Common\Command\AuditChainKeyCommand;
use OpenEMR\Common\Logging\Audit\AuditChain;
use OpenEMR\Common\Logging\Audit\AuditChainEpoch;
use OpenEMR\Common\Logging\Audit\AuditChainEpochKind;
use OpenEMR\Common\Logging\Audit\AuditChainFailure;
use OpenEMR\Common\Logging\Audit\AuditChainFailureItem;
use OpenEMR\Common\Logging\Audit\AuditChainHistory;
use OpenEMR\Common\Logging\Audit\AuditChainKeyChange;
use OpenEMR\Common\Logging\Audit\AuditChainKeyManager;
use OpenEMR\Common\Logging\Audit\AuditChainRefusal;
use OpenEMR\Common\Logging\Audit\AuditChainState;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Console\Tester\CommandTester;

final class AuditChainKeyCommandTest extends TestCase
{
    public function testNothingChangesWithoutConfirmation(): void
    {
        $tester = new CommandTester(new AuditChainKeyCommand($this->idleManager('cli')));
        self::assertSame(1, $tester->execute(['action' => 'restart', '--actor' => 'Jane', '--reason' => 'Lost key']));
        self::assertStringContainsString('Nothing was changed', $tester->getDisplay());
    }

    public function testAReasonIsRequired(): void
    {
        $tester = new CommandTester(new AuditChainKeyCommand($this->idleManager('cli')));
        self::assertSame(1, $tester->execute(['action' => 'rotate', '--actor' => 'Jane', '--confirm' => true]));
        self::assertSame(2, $tester->execute(['action' => 'reset', '--actor' => 'Jane', '--reason' => 'x', '--confirm' => true]));
    }

    public function testAWebRequestIsRefused(): void
    {
        $this->expectException(AuditChainRefusal::class);
        $this->idleManager('fpm-fcgi')->apply(new AuditChainKeyChange(AuditChainEpochKind::Restart, 'Jane', 'Lost key', 'www-data'));
    }

    public function testAnEditedRecordDoesNotVerify(): void
    {
        $epoch = self::epoch(AuditChainEpochKind::Rotation, AuditChainState::Verified)->signed('new', 'old');
        self::assertTrue($epoch->verifies('new'));
        self::assertTrue($epoch->handoverVerifies('old'));
        self::assertFalse($epoch->handoverVerifies('new'));

        $edited = AuditChainEpoch::fromRow(['actor' => 'Mallory'] + $epoch->columns());
        self::assertNotNull($edited);
        self::assertFalse($edited->verifies('new'));
    }

    public function testAMissingRetiredKeyIsReported(): void
    {
        $epoch = self::epoch(AuditChainEpochKind::Rotation, AuditChainState::Verified)->signed('new', 'old');
        $history = AuditChainHistory::load(new ScriptedChainRows([], ['log_chain_epoch' => [$epoch->columns()]]), 'new', static fn (string $id): string => '');
        self::assertSame(AuditChainFailure::RetiredKey, $history->problems[0]->kind);
        self::assertSame(0, $history->indexAt('10'));
        self::assertSame(1, $history->indexAt('11'));
        self::assertSame(AuditChain::genesis(), $history->seed(0));
        self::assertSame($epoch->mac, $history->seed(1));
    }

    public function testRestartNumbersNextEpochPastAGapInEpochHistory(): void
    {
        $site = sys_get_temp_dir() . '/oe-chain-gap-' . bin2hex(random_bytes(4));
        mkdir($site . '/documents/logs_and_misc', 0700, true);
        $oldKey = str_repeat('a', 64);
        file_put_contents($site . '/documents/logs_and_misc/audit-chain.key', $oldKey);
        chmod($site . '/documents/logs_and_misc/audit-chain.key', 0600);
        try {
            $gapEpoch = (new AuditChainEpoch('2', AuditChainEpochKind::Rotation, '10', '2026-12-29 10:00:00', 'Jane', 'www-data', 'Rotate', AuditChainEpoch::keyId($oldKey), AuditChainEpoch::keyId('earlier'), AuditChainState::Verified, '10', 'chain', '', '10', 'digest'))->signed($oldKey, 'earlier');
            $insertedEpoch = null;
            $conn = $this->createMock(Connection::class);
            $conn->method('beginTransaction');
            $conn->method('commit');
            $conn->method('fetchAssociative')->willReturnCallback(static fn (string $sql): array|false => match (true) {
                str_contains($sql, 'log_chain_anchor') => ['log_id' => '10', 'chain' => 'c', 'mac' => 'bad'],
                default => false,
            });
            $conn->method('fetchAllAssociative')->willReturnCallback(static fn (string $sql): array => str_contains($sql, 'log_chain_epoch') ? [$gapEpoch->columns()] : []);
            $conn->method('fetchOne')->willReturnCallback(static fn (string $sql): string => match (true) {
                str_contains($sql, 'GET_LOCK') => '1',
                str_contains($sql, 'MAX(epoch_no)') => '2',
                str_contains($sql, 'MAX(id)') => '12',
                str_contains($sql, 'MAX(log_id)') => '12',
                default => '0',
            });
            $conn->method('insert')->willReturnCallback(static function (string $table, array $data) use (&$insertedEpoch): int {
                if ($table === 'log_chain_epoch') {
                    $insertedEpoch = $data;
                }
                return 1;
            });
            $conn->method('lastInsertId')->willReturn('13');
            $conn->method('executeStatement')->willReturn(1);

            $clock = $this->createStub(ClockInterface::class);
            $clock->method('now')->willReturn(new \DateTimeImmutable('2026-12-30 09:00:00', new \DateTimeZone('UTC')));

            $manager = new AuditChainKeyManager($conn, $site, $clock, new NullLogger(), 'cli');
            $result = $manager->apply(new AuditChainKeyChange(AuditChainEpochKind::Restart, 'Jane', 'Recover gap', 'www-data'));
            self::assertSame('3', $result->number);
            self::assertIsArray($insertedEpoch);
            self::assertSame('3', $insertedEpoch['epoch_no']);
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($site);
        }
    }

    public function testActivationFailureAfterCommitExplainsManualRecovery(): void
    {
        $site = sys_get_temp_dir() . '/oe-chain-act-' . bin2hex(random_bytes(4));
        mkdir($site . '/documents/logs_and_misc', 0700, true);
        $oldKey = str_repeat('b', 64);
        $keyFile = $site . '/documents/logs_and_misc/audit-chain.key';
        file_put_contents($keyFile, $oldKey);
        chmod($keyFile, 0600);
        try {
            $conn = $this->createMock(Connection::class);
            $conn->method('beginTransaction');
            $conn->method('commit')->willReturnCallback(static function () use ($keyFile): void {
                // Make rename() onto audit-chain.key fail even when tests run as root.
                unlink($keyFile);
                mkdir($keyFile, 0700);
                file_put_contents($keyFile . '/blocker', 'x');
            });
            $conn->method('fetchAssociative')->willReturnCallback(static fn (string $sql): array|false => match (true) {
                str_contains($sql, 'log_chain_anchor') => ['log_id' => '10', 'chain' => 'c', 'mac' => 'bad'],
                default => false,
            });
            $conn->method('fetchAllAssociative')->willReturn([]);
            $conn->method('fetchOne')->willReturnCallback(static fn (string $sql): string => match (true) {
                str_contains($sql, 'GET_LOCK') => '1',
                str_contains($sql, 'MAX(epoch_no)') => '0',
                str_contains($sql, 'MAX(id)') => '10',
                str_contains($sql, 'MAX(log_id)') => '10',
                default => '0',
            });
            $conn->method('insert')->willReturn(1);
            $conn->method('lastInsertId')->willReturn('11');
            $conn->method('executeStatement')->willReturn(1);

            $clock = $this->createStub(ClockInterface::class);
            $clock->method('now')->willReturn(new \DateTimeImmutable('2027-01-01 12:00:00', new \DateTimeZone('UTC')));

            $manager = new AuditChainKeyManager($conn, $site, $clock, new NullLogger(), 'cli');
            $tester = new CommandTester(new AuditChainKeyCommand($manager));
            $exitCode = $tester->execute([
                'action' => 'restart',
                '--actor' => 'Jane',
                '--reason' => 'Activation failure test',
                '--confirm' => true,
            ]);
            self::assertSame(1, $exitCode);
            $display = \Composer\Pcre\Preg::replace('/\s+/', ' ', $tester->getDisplay());
            $compact = str_replace(' ', '', $display);
            self::assertStringContainsString('epoch 1', $display);
            self::assertStringContainsString('Do not run this command again', $display);
            self::assertStringContainsString('audit-chain.key', $display);
            self::assertStringContainsString('other web servers', $display);
            self::assertMatchesRegularExpression('/audit-chain\.[0-9a-f]{64}\.key/', $compact);
        } finally {
            (new \Symfony\Component\Filesystem\Filesystem())->remove($site);
        }
    }

    public function testARestartInRangeCountsAsTampering(): void
    {
        $epoch = self::epoch(AuditChainEpochKind::Restart, AuditChainState::KeyMissing)->signed('new');
        $item = new AuditChainFailureItem(AuditChainFailure::Restart, '10', 0, $epoch);
        self::assertTrue($item->kind->isTampering());
        self::assertTrue(AuditChainFailure::EarlierRestart->isNotice());
    }

    private function idleManager(string $sapi): AuditChainKeyManager
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->never())->method('beginTransaction');

        return new AuditChainKeyManager($conn, '/nonexistent', $this->createStub(ClockInterface::class), new NullLogger(), $sapi);
    }

    private static function epoch(AuditChainEpochKind $kind, AuditChainState $state): AuditChainEpoch
    {
        return new AuditChainEpoch('1', $kind, '10', '2026-12-29 10:00:00', 'Jane', 'www-data', 'Lost key', AuditChainEpoch::keyId('new'), AuditChainEpoch::keyId('old'), $state, '10', 'chain', '', '10', 'digest');
    }
}
