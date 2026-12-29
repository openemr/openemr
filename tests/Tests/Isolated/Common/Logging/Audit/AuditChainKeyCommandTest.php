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
