<?php

/**
 * Verifies LogTablesSink wraps log + log_comment_encrypt inserts in a transaction.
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
use Doctrine\DBAL\Exception\InvalidArgumentException;
use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\LogTablesSink;
use PHPUnit\Framework\TestCase;

final class LogTablesSinkTransactionTest extends TestCase
{
    public function testRecordCommitsWhenBothInsertsSucceed(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())->method('beginTransaction');
        $conn->expects($this->exactly(2))->method('insert')->willReturn(1);
        $conn->expects($this->once())->method('lastInsertId')->willReturn('101');
        $conn->expects($this->once())->method('commit');
        $conn->expects($this->never())->method('rollBack');

        $sink = new LogTablesSink($conn);
        $sink->record($this->sampleEvent());
    }

    public function testRecordRollsBackOrphanLogRowWhenCompanionInsertFails(): void
    {
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())->method('beginTransaction');
        $conn->expects($this->exactly(2))
            ->method('insert')
            ->willReturnCallback(static function (string $table): int {
                if ($table === 'log_comment_encrypt') {
                    throw new InvalidArgumentException('companion insert failed');
                }
                return 1;
            });
        $conn->expects($this->once())->method('lastInsertId')->willReturn('101');
        $conn->expects($this->once())->method('isTransactionActive')->willReturn(true);
        $conn->expects($this->once())->method('rollBack');
        $conn->expects($this->never())->method('commit');

        $sink = new LogTablesSink($conn);
        $this->expectException(InvalidArgumentException::class);
        $sink->record($this->sampleEvent());
    }

    private function sampleEvent(): Event
    {
        return new Event(
            current_datetime: '2026-12-27 12:00:00',
            event: 'patient-record-update',
            category: 'Patient Demographics',
            user: 'drwho',
            group: 'default',
            comments: 'c2VjcmV0',
            user_notes: '',
            patientId: 42,
            success: 1,
            logFrom: 'open-emr',
            menuItemId: null,
            ccdaDocId: null,
            api: null,
        );
    }

    public function testOriginalExceptionIsPreservedWhenRollbackAlsoThrows(): void
    {
        $rootCause = new InvalidArgumentException('original insert failure');
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())->method('beginTransaction');
        $conn->expects($this->once())->method('insert')->willThrowException($rootCause);
        $conn->expects($this->once())->method('isTransactionActive')->willReturn(true);
        $conn->expects($this->once())->method('rollBack')->willThrowException(
            new InvalidArgumentException('connection gone during rollback')
        );

        $sink = new LogTablesSink($conn);

        try {
            $sink->record($this->sampleEvent());
            $this->fail('Expected root cause exception');
        } catch (InvalidArgumentException $caught) {
            $this->assertSame($rootCause, $caught);
        }
    }

    public function testBeginTransactionFailureRollsBackActiveTransactionState(): void
    {
        $failure = new InvalidArgumentException('read-only server');
        $conn = $this->createMock(Connection::class);
        $conn->expects($this->once())
            ->method('beginTransaction')
            ->willThrowException($failure);
        $conn->expects($this->once())
            ->method('isTransactionActive')
            ->willReturn(true);
        $conn->expects($this->once())
            ->method('rollBack');

        $sink = new LogTablesSink($conn);

        $this->expectExceptionObject($failure);
        $sink->record($this->sampleEvent());
    }
}
