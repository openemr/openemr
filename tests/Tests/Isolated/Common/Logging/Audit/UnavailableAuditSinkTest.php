<?php

/**
 * Events kept when the audit database cannot be opened.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Logging\Audit;

use OpenEMR\Common\Logging\Audit\Event;
use OpenEMR\Common\Logging\Audit\UnavailableAuditSink;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;

final class UnavailableAuditSinkTest extends TestCase
{
    public function testAnOrdinaryEventIsLoggedWithoutItsComment(): void
    {
        $logger = new RecordingAuditLogger();
        $sink = new UnavailableAuditSink(logger: $logger);
        $sink->record($this->event(false));
        $sink->flush();

        $this->assertCount(1, $logger->records);
        $this->assertSame('Audit events were not written', $logger->records[0]['message']);
        $events = $logger->records[0]['context']['events'];
        $this->assertIsArray($events);
        $event = $events[0];
        $this->assertIsArray($event);
        $this->assertSame('test-event', $event['event']);
        $this->assertArrayNotHasKey('comment', $event);
        $this->assertArrayNotHasKey('comments', $event);
        $this->assertSame(['current_datetime', 'event', 'category', 'success'], array_keys($event));
    }

    public function testACommittedEventOmitsPhiCommentPatientIdAndRawException(): void
    {
        $logger = new RecordingAuditLogger();
        $sink = new UnavailableAuditSink(logger: $logger);
        $sink->record($this->event(true));
        $thrown = false;
        try {
            $sink->flush();
        } catch (\RuntimeException) {
            $thrown = true;
        }
        $this->assertTrue($thrown);

        $this->assertCount(1, $logger->records);
        $this->assertSame('Committed audit events were not written', $logger->records[0]['message']);
        $context = $logger->records[0]['context'];
        $this->assertArrayNotHasKey('exception', $context);
        $this->assertSame(\RuntimeException::class, $context['exceptionClass']);
        $events = $context['events'];
        $this->assertIsArray($events);
        $event = $events[0];
        $this->assertIsArray($event);
        $this->assertSame('test-event', $event['event']);
        $this->assertArrayNotHasKey('comment', $event);
        $this->assertArrayNotHasKey('comments', $event);
        $this->assertArrayNotHasKey('patientId', $event);
        $this->assertSame(['current_datetime', 'event', 'category', 'user', 'group', 'success'], array_keys($event));
    }

    private function event(bool $committedWrite): Event
    {
        return new Event(
            current_datetime: '2026-03-11 12:00:00',
            event: 'test-event',
            category: 'test-category',
            user: 'testuser',
            group: 'testgroup',
            comments: base64_encode('stored text'),
            user_notes: 'User notes',
            patientId: 123,
            success: 1,
            logFrom: 'open-emr',
            menuItemId: null,
            ccdaDocId: null,
            api: null,
            committedWrite: $committedWrite,
        );
    }
}

final class RecordingAuditLogger extends AbstractLogger
{
    /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, \Stringable|string $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
