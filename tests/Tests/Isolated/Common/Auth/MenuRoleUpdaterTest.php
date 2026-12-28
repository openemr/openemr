<?php

/**
 * Isolated unit tests for MenuRoleUpdater.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use Doctrine\DBAL\Exception as DbalException;
use OpenEMR\Common\Auth\MenuRoleUpdater;
use OpenEMR\Common\Logging\EventAuditLogger;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;

final class MenuRoleUpdaterTest extends TestCase
{
    public function testAuditEventEmittedOnlyForChangedRolesAndPreRecordedBeforeCommit(): void
    {
        $order = [];
        $updated = [];

        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->once())
            ->method('recordsSecurityAdministration')
            ->with('admin')
            ->willReturn(true);
        $auditLogger->expects($this->once())
            ->method('newEvent')
            ->with(
                'security-administration-update',
                'admin',
                'Default',
                1,
                'Main menu role for clerk (7) changed from "standard" to "answering"',
            )
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'audit';
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('notice')
            ->with(
                'Menu role change committing',
                $this->callback(function (array $context): bool {
                    $this->assertSame('admin', $context['user']);
                    $this->assertSame(
                        ['Main menu role for clerk (7) changed from "standard" to "answering"'],
                        $context['comments'],
                    );
                    return true;
                }),
            )
            ->willReturnCallback(function () use (&$order): void {
                $order[] = 'pre-record';
            });
        $logger->expects($this->never())->method('error');

        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static function (callable $work) use (&$order): array {
                $res = $work();
                $order[] = 'commit';
                return $res;
            },
            fetchUserRow: static fn (mixed $id): array => [
                'username' => 'clerk',
                'main_menu_role' => 'standard',
                'patient_menu_role' => 'standard',
            ],
            updateRoleColumn: static function (string $col, string $val, mixed $id) use (&$updated): void {
                $updated[] = [$col, $val, $id];
            },
        );

        $request = (new Request(request: [
            'id' => '7',
            'main_menu_role' => 'answering',
            'patient_menu_role' => 'standard',
        ]))->request;
        $updater->updateFromRequest($request, 'admin', 'Default');

        $this->assertSame([['main_menu_role', 'answering', 7]], $updated);
        $this->assertSame(['pre-record', 'commit', 'audit'], $order);
    }

    public function testAuditDbalFailureIsLoggedWithoutThrowing(): void
    {
        $dbalFailure = new class ('audit insert failed') extends \RuntimeException implements DbalException {
        };

        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->once())
            ->method('recordsSecurityAdministration')
            ->with('admin')
            ->willReturn(true);
        $auditLogger->expects($this->once())
            ->method('newEvent')
            ->willThrowException($dbalFailure);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('notice');
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Menu role audit was not saved',
                $this->callback(function (array $context) use ($dbalFailure): bool {
                    $this->assertSame('security-administration-update', $context['event']);
                    $this->assertSame(1, $context['success']);
                    $this->assertSame($dbalFailure, $context['exception']);
                    return true;
                }),
            );

        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static fn (callable $work): array => $work(),
            fetchUserRow: static fn (mixed $id): array => [
                'username' => 'clerk',
                'main_menu_role' => 'standard',
                'patient_menu_role' => 'standard',
            ],
            updateRoleColumn: static function (string $col, string $val, mixed $id): void {
            },
        );

        $updater->updateFromRequest((new Request(request: ['id' => '7', 'main_menu_role' => 'answering']))->request, 'admin', 'Default');
    }

    public function testSecurityAdminOptOutSkipsNewEvent(): void
    {
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->once())
            ->method('recordsSecurityAdministration')
            ->with('admin')
            ->willReturn(false);
        $auditLogger->expects($this->never())->method('newEvent');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('notice');
        $logger->expects($this->never())->method('error');

        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static fn (callable $work): array => $work(),
            fetchUserRow: static fn (mixed $id): array => [
                'username' => 'clerk',
                'main_menu_role' => 'standard',
                'patient_menu_role' => 'standard',
            ],
            updateRoleColumn: static function (string $col, string $val, mixed $id): void {
            },
        );

        $updater->updateFromRequest((new Request(request: ['id' => '7', 'main_menu_role' => 'answering']))->request, 'admin', 'Default');
    }

    public function testRejectedRoleUpdateRecordsFailureAuditEventAndRethrows(): void
    {
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->once())
            ->method('recordsSecurityAdministration')
            ->with('admin')
            ->willReturn(true);
        $auditLogger->expects($this->once())
            ->method('newEvent')
            ->with(
                'security-administration-update',
                'admin',
                'Default',
                0,
                'Menu role update failed for user (7)',
            );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('notice');
        $logger->expects($this->never())->method('error');

        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static fn (callable $work): array => $work(),
            fetchUserRow: static fn (mixed $id): array => [
                'username' => 'clerk',
                'main_menu_role' => 'standard',
                'patient_menu_role' => 'standard',
            ],
            updateRoleColumn: static function (string $col, string $val, mixed $id): never {
                throw new \RuntimeException('UPDATE rejected');
            },
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('UPDATE rejected');
        $updater->updateFromRequest((new Request(request: ['id' => '7', 'main_menu_role' => 'answering']))->request, 'admin', 'Default');
    }

    public function testMalformedUserIdIsRejectedBeforeTouchingDatabase(): void
    {
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->never())->method('newEvent');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('notice');
        $logger->expects($this->never())->method('error');

        $called = false;
        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static function (callable $work) use (&$called): array {
                $called = true;
                return $work();
            },
            fetchUserRow: static fn (mixed $id): never => throw new \RuntimeException('should not query'),
            updateRoleColumn: static function (string $col, string $val, mixed $id): void {
            },
        );

        $updater->updateFromRequest(
            (new Request(request: ['id' => "7)\nForged line", 'main_menu_role' => 'answering']))->request,
            'admin',
            'Default',
        );

        $this->assertFalse($called);
    }

    public function testNonCanonicalNumericUserIdIsNormalizedAndAuditedFromRowId(): void
    {
        $recorded = [];
        $updated = [];

        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->exactly(2))
            ->method('recordsSecurityAdministration')
            ->with('admin')
            ->willReturn(true);
        $auditLogger->expects($this->exactly(2))
            ->method('newEvent')
            ->willReturnCallback(function (string $event, string $user, string $group, int $success, string $comment) use (&$recorded): void {
                $recorded[] = [$success, $comment];
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->exactly(2))->method('notice');
        $logger->expects($this->never())->method('error');

        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static fn (callable $work): array => $work(),
            fetchUserRow: static fn (mixed $id): array => [
                'id' => 7,
                'username' => 'clerk',
                'main_menu_role' => 'standard',
                'patient_menu_role' => 'standard',
            ],
            updateRoleColumn: static function (string $col, string $val, mixed $id) use (&$updated): void {
                $updated[] = [$col, $val, $id];
            },
        );

        $updater->updateFromRequest(
            (new Request(request: ['id' => ' 7 ', 'main_menu_role' => 'answering']))->request,
            'admin',
            'Default',
        );
        $updater->updateFromRequest(
            (new Request(request: ['id' => '+7', 'main_menu_role' => 'answering']))->request,
            'admin',
            'Default',
        );

        $this->assertSame(
            [
                ['main_menu_role', 'answering', 7],
                ['main_menu_role', 'answering', 7],
            ],
            $updated,
        );
        $this->assertSame(
            [
                [1, 'Main menu role for clerk (7) changed from "standard" to "answering"'],
                [1, 'Main menu role for clerk (7) changed from "standard" to "answering"'],
            ],
            $recorded,
        );
    }

    public function testIntegerUserIdIsIncludedOnSuccessAndFailureAuditComments(): void
    {
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->exactly(2))
            ->method('recordsSecurityAdministration')
            ->with('admin')
            ->willReturn(true);
        $recorded = [];
        $auditLogger->expects($this->exactly(2))
            ->method('newEvent')
            ->willReturnCallback(function (string $event, string $user, string $group, int $success, string $comment) use (&$recorded): void {
                $recorded[] = [$success, $comment];
            });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('notice');
        $logger->expects($this->never())->method('error');

        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static fn (callable $work): array => $work(),
            fetchUserRow: static fn (mixed $id): array => [
                'username' => 'clerk',
                'main_menu_role' => 'standard',
                'patient_menu_role' => 'standard',
            ],
            updateRoleColumn: static function (string $col, string $val, mixed $id): void {
            },
        );

        $updater->updateFromRequest(
            (new Request(request: ['id' => 42, 'main_menu_role' => 'answering']))->request,
            'admin',
            'Default',
        );

        $failingUpdater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static fn (callable $work): array => $work(),
            fetchUserRow: static fn (mixed $id): never => throw new \RuntimeException('db down'),
            updateRoleColumn: static function (string $col, string $val, mixed $id): void {
            },
        );

        try {
            $failingUpdater->updateFromRequest(
                (new Request(request: ['id' => 42, 'main_menu_role' => 'answering']))->request,
                'admin',
                'Default',
            );
            $this->fail('Expected RuntimeException');
        } catch (\RuntimeException) {
            // expected
        }

        $this->assertSame(
            [
                [1, 'Main menu role for clerk (42) changed from "standard" to "answering"'],
                [0, 'Menu role update failed for user (42)'],
            ],
            $recorded,
        );
    }

    public function testArrayUserIdIsIgnoredWithoutThrowingBadRequest(): void
    {
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->never())->method('newEvent');
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $called = false;

        $updater = new MenuRoleUpdater(
            auditLogger: $auditLogger,
            logger: $logger,
            runInTransaction: static function (callable $work) use (&$called): array {
                $called = true;
                return $work();
            },
            fetchUserRow: static fn (mixed $id): false => false,
            updateRoleColumn: static function (string $col, string $val, mixed $id): void {
            },
        );

        $updater->updateFromRequest(
            (new Request(request: ['id' => ['1'], 'main_menu_role' => 'answering']))->request,
            'admin',
            'Default',
        );

        $this->assertFalse($called);
    }
}
