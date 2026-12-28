<?php

/**
 * Database-backed coverage of the lock a send holds on a claim file while it
 * uploads it: what the send does under the lock, and that marking the file as
 * resolved is refused while a send holds it and allowed once that send is gone.
 *
 * A lock belongs to a database connection, and a connection can always take
 * its own lock again, so the other party in each test is a second connection.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Billing;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Lcobucci\Clock\FrozenClock;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Billing\BillingProcessor\X12RemoteSendLock;
use OpenEMR\Billing\BillingProcessor\X12RemoteTracker;
use OpenEMR\Billing\BillingProcessor\X12RemoteTrackerActions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\TestCase;

final class X12RemoteTrackerSendLockTest extends TestCase
{
    private const PARTNER = 99990772;
    private const FILE_PREFIX = 'tracker-send-lock-test-';
    private const QUEUED_AT = '2026-11-01 08:00:00';
    private const NOW = '2026-11-28 15:04:05';

    private X12RemoteSendLock $sendLock;
    private X12RemoteTracker $tracker;
    private X12RemoteTrackerActions $actions;
    private ?Connection $other = null;

    protected function setUp(): void
    {
        $this->cleanUp();
        QueryUtils::sqlStatementThrowException(
            "INSERT INTO x12_partners (id, name) VALUES (?, 'Tracker Send Lock Test Partner')",
            [self::PARTNER]
        );
        $this->sendLock = new X12RemoteSendLock();
        $this->tracker = new X12RemoteTracker();
        $this->actions = new X12RemoteTrackerActions(new FrozenClock(new DateTimeImmutable(self::NOW)), $this->sendLock);
    }

    protected function tearDown(): void
    {
        // Ending the second connection drops any lock a test left it holding.
        $this->other?->close();
        $this->other = null;
        $this->cleanUp();
    }

    private function cleanUp(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM x12_remote_tracker WHERE x12_filename LIKE ?',
            [self::FILE_PREFIX . '%']
        );
        QueryUtils::sqlStatementThrowException('DELETE FROM x12_partners WHERE id = ?', [self::PARTNER]);
    }

    /**
     * @param ?list<string> $messages
     */
    private function file(string $status, ?array $messages = null): int
    {
        return QueryUtils::sqlInsert(
            'INSERT INTO x12_remote_tracker (x12_partner_id, x12_filename, status, claims, messages, created_at, updated_at) '
            . 'VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                self::PARTNER,
                self::FILE_PREFIX . $status . '.txt',
                $status,
                '[]',
                $messages === null ? null : Json::encode($messages),
                self::QUEUED_AT,
                self::QUEUED_AT,
            ]
        );
    }

    /**
     * The row as a send reads it before it takes the lock.
     *
     * @return array{id: int, status: string, messages: list<string>}
     */
    private function asRead(int $id): array
    {
        return ['id' => $id, 'status' => X12RemoteTracker::STATUS_WAITING, 'messages' => []];
    }

    private function statusOf(int $id): string
    {
        $status = QueryUtils::fetchSingleValue('SELECT `status` FROM `x12_remote_tracker` WHERE `id` = ?', 'status', [$id]);
        $this->assertIsString($status);
        return $status;
    }

    /**
     * @return list<string>
     */
    private function messagesOf(int $id): array
    {
        return X12RemoteTrackerActions::decodeMessages(
            QueryUtils::fetchSingleValue('SELECT `messages` FROM `x12_remote_tracker` WHERE `id` = ?', 'messages', [$id])
        );
    }

    private function other(): Connection
    {
        return $this->other ??= DriverManager::getConnection(
            DatabaseConnectionOptions::forSite(OEGlobalsBag::getInstance()->getString('OE_SITE_DIR'))->toDbalParams()
        );
    }

    /**
     * Take a file's send lock on the second connection, as a send in another process holds it.
     */
    private function anotherSendHolds(int $id): void
    {
        $this->assertSame(1, $this->otherTakes($id), 'The second connection should get the free lock');
    }

    /**
     * @return int 1 when the second connection got the lock, 0 when it is held elsewhere
     */
    private function otherTakes(int $id): int
    {
        $got = $this->other()->fetchOne('SELECT GET_LOCK(?, 0)', [$this->sendLock->name($id)]);
        $this->assertIsNumeric($got);
        return (int) $got;
    }

    /**
     * End the second connection, as when the process that held the lock is gone, and wait
     * for the database to drop it: the server does that a moment after the client hangs up.
     */
    private function theOtherSendGoesAway(): void
    {
        $connection = $this->other();
        $connectionId = $connection->fetchOne('SELECT CONNECTION_ID()');
        $connection->close();
        $this->other = null;
        for ($tries = 0; $tries < 200; $tries++) {
            $alive = QueryUtils::fetchSingleValue(
                'SELECT COUNT(*) AS n FROM `information_schema`.`PROCESSLIST` WHERE `ID` = ?',
                'n',
                [$connectionId]
            );
            if (!is_numeric($alive) || (int) $alive === 0) {
                return;
            }
            usleep(10000);
        }
        $this->fail('The database kept the closed connection');
    }

    public function testASendHoldsTheLockWhileItRunsAndRecordsItsOutcome(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_WAITING);
        $duringSend = null;

        $sent = $this->tracker->sendUnderLock($this->sendLock, $this->asRead($id), function (array $taken) use ($id, &$duringSend): array {
            $duringSend = $this->otherTakes($id);
            $taken['status'] = X12RemoteTracker::STATUS_SUCCESS;
            return $taken;
        });

        $this->assertTrue($sent);
        $this->assertSame(0, $duringSend, 'Locked while the send runs');
        $this->assertSame(X12RemoteTracker::STATUS_SUCCESS, $this->statusOf($id));
        $this->assertSame(1, $this->otherTakes($id), 'The lock is free once the outcome is recorded');
    }

    public function testASendWorksFromTheMessagesStoredNowNotTheOnesItReadEarlier(): void
    {
        // Since this run read the file, another run failed it and a biller queued it again.
        $stored = ['Invalid Username or Password.', 'Queued to be sent again by biller on ' . self::NOW];
        $id = $this->file(X12RemoteTracker::STATUS_WAITING, $stored);
        $handedOver = null;

        $this->assertTrue($this->tracker->sendUnderLock($this->sendLock, $this->asRead($id), static function (array $taken) use (&$handedOver): array {
            $handedOver = $taken['messages'] ?? null;
            $taken['status'] = X12RemoteTracker::STATUS_CHDIR_ERROR;
            $taken['messages'] = [...X12RemoteTrackerActions::decodeMessages($handedOver), 'Could not change to SFTP remote DIR.'];
            return $taken;
        }));

        $this->assertSame($stored, $handedOver);
        $this->assertSame(X12RemoteTracker::STATUS_CHDIR_ERROR, $this->statusOf($id));
        $this->assertSame([...$stored, 'Could not change to SFTP remote DIR.'], $this->messagesOf($id));
    }

    public function testASenderRunWritesNothingToAFileAnotherSendHolds(): void
    {
        // The partner has no SFTP settings, so a run that took this file would record a
        // parameter error: the first thing it checks, long before any upload.
        $id = $this->file(X12RemoteTracker::STATUS_WAITING);
        $this->anotherSendHolds($id);

        X12RemoteTracker::sftpSendWaitingFiles();

        $this->assertSame(X12RemoteTracker::STATUS_WAITING, $this->statusOf($id));
        $this->assertSame([], $this->messagesOf($id));
    }

    public function testASenderRunRecordsAnErrorFoundBeforeTheUploadAndFreesTheLock(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_WAITING);

        X12RemoteTracker::sftpSendWaitingFiles();

        $this->assertSame(X12RemoteTracker::STATUS_PARAMETER_ERROR, $this->statusOf($id));
        $this->assertContains('`X12 SFTP Host` is required', $this->messagesOf($id));
        $this->assertSame(1, $this->otherTakes($id));
    }

    public function testASendRecordsAFailedUploadWithItsMessages(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_WAITING);

        $this->assertTrue($this->tracker->sendUnderLock($this->sendLock, $this->asRead($id), static function (array $taken): array {
            $taken['status'] = X12RemoteTracker::STATUS_UPLOAD_ERRROR;
            $taken['messages'] = ['Could not upload file.'];
            return $taken;
        }));

        $this->assertSame(X12RemoteTracker::STATUS_UPLOAD_ERRROR, $this->statusOf($id));
        $this->assertSame(['Could not upload file.'], $this->messagesOf($id));
    }

    public function testAFileAnotherSendHoldsIsLeftAlone(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_WAITING);
        $this->anotherSendHolds($id);
        $uploads = 0;

        $sent = $this->tracker->sendUnderLock($this->sendLock, $this->asRead($id), static function (array $taken) use (&$uploads): array {
            $uploads++;
            return $taken;
        });

        $this->assertFalse($sent);
        $this->assertSame(0, $uploads);
        $this->assertSame(X12RemoteTracker::STATUS_WAITING, $this->statusOf($id));
    }

    public function testAFileSentSinceItWasReadIsNotSentAgain(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_SUCCESS);
        $uploads = 0;

        $sent = $this->tracker->sendUnderLock($this->sendLock, $this->asRead($id), static function (array $taken) use (&$uploads): array {
            $uploads++;
            return $taken;
        });

        $this->assertFalse($sent);
        $this->assertSame(0, $uploads);
        $this->assertSame(X12RemoteTracker::STATUS_SUCCESS, $this->statusOf($id));
        $this->assertSame(1, $this->otherTakes($id), 'The lock is released when the file is left alone');
    }

    public function testARowWithoutAnIdIsLeftAlone(): void
    {
        $this->assertFalse($this->tracker->sendUnderLock(
            $this->sendLock,
            ['status' => X12RemoteTracker::STATUS_WAITING],
            static fn(array $taken): array => $taken
        ));
    }

    public function testASendThatThrowsDuringTheUploadLeavesTheFileInProgressAndTheLockFree(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_WAITING);

        try {
            $this->tracker->sendUnderLock($this->sendLock, $this->asRead($id), function (array $taken): array {
                // As the sender does just before it uploads.
                $taken['status'] = X12RemoteTracker::STATUS_IN_PROGRESS;
                $this->tracker->update($taken);
                throw new \RuntimeException('connection lost');
            });
            $this->fail('The upload error should reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('connection lost', $e->getMessage());
        }

        $this->assertSame(X12RemoteTracker::STATUS_IN_PROGRESS, $this->statusOf($id));
        $this->assertSame(1, $this->otherTakes($id));
    }

    public function testResolveRefusesAFileASendIsUploading(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_IN_PROGRESS);
        $this->anotherSendHolds($id);

        $this->assertFalse($this->actions->resolve($id, 'biller', 'uploaded on the payer portal'));

        $this->assertSame(X12RemoteTracker::STATUS_IN_PROGRESS, $this->statusOf($id));
        $this->assertSame([], $this->messagesOf($id));
    }

    public function testResolveTakesAFileWhoseSendWasInterrupted(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_IN_PROGRESS);
        $this->anotherSendHolds($id);
        $this->theOtherSendGoesAway();

        $this->assertTrue($this->actions->resolve($id, 'biller', ''));

        $this->assertSame(X12RemoteTracker::STATUS_RESOLVED, $this->statusOf($id));
        $this->assertSame(['Marked as resolved by biller on ' . self::NOW], $this->messagesOf($id));
        $this->assertSame(1, $this->otherTakes($id), 'Resolving releases the lock it took');
    }

    public function testAResolvedFileIsNotTakenByASendThatReadItEarlier(): void
    {
        $id = $this->file(X12RemoteTracker::STATUS_IN_PROGRESS);
        $this->assertTrue($this->actions->resolve($id, 'biller', ''));
        $uploads = 0;

        $sent = $this->tracker->sendUnderLock($this->sendLock, $this->asRead($id), static function (array $taken) use (&$uploads): array {
            $uploads++;
            return $taken;
        });

        $this->assertFalse($sent);
        $this->assertSame(0, $uploads);
        $this->assertSame(X12RemoteTracker::STATUS_RESOLVED, $this->statusOf($id));
    }

    public function testEachFileHasItsOwnLockNamedForThisDatabase(): void
    {
        $database = QueryUtils::fetchSingleValue('SELECT DATABASE() AS db', 'db');
        $this->assertIsString($database);

        $this->assertSame('x12_send_41_' . md5($database), $this->sendLock->name(41));
        $this->assertNotSame($this->sendLock->name(41), $this->sendLock->name(42));
        $this->assertLessThanOrEqual(64, strlen($this->sendLock->name(PHP_INT_MAX)));
    }
}
