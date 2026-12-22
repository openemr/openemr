<?php

/**
 * Isolated tests for PatientDocumentBeforeEmailEvent and its fail-open notifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\PatientDocuments;

use OpenEMR\Events\PatientDocuments\PatientDocumentBeforeEmailEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentBeforeEmailEventNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
final class PatientDocumentBeforeEmailEventTest extends TestCase
{
    public function testReplaceAttachmentAndCancel(): void
    {
        $event = new PatientDocumentBeforeEmailEvent(
            'a@example.com',
            9,
            'plain-bytes',
            'orig.pdf',
            'application/pdf',
            'note body',
            'Ada Lovelace',
        );

        $this->assertSame('a@example.com', $event->getRecipientEmail());
        $this->assertSame(9, $event->getDocumentId());
        $this->assertSame('plain-bytes', $event->getAttachmentContents());
        $this->assertSame('orig.pdf', $event->getAttachmentFilename());
        $this->assertSame('application/pdf', $event->getAttachmentMimeType());
        $this->assertSame('note body', $event->getBody());
        $this->assertSame('Ada Lovelace', $event->getPatientName());
        $this->assertFalse($event->isCancelled());

        $event->replaceAttachment('encrypted-bytes', 'orig.pdf.pgp', 'application/pgp-encrypted');
        $this->assertSame('encrypted-bytes', $event->getAttachmentContents());
        $event->addWarning('no verified key');
        $this->assertSame(['no verified key'], $event->getWarnings());
        $this->assertSame('orig.pdf.pgp', $event->getAttachmentFilename());
        $this->assertSame('application/pgp-encrypted', $event->getAttachmentMimeType());

        $event->cancel('No verified recipient key');
        $this->assertTrue($event->isCancelled());
        $this->assertSame('No verified recipient key', $event->getCancelReason());
    }

    public function testNotifierDispatchesExactlyOnce(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->isInstanceOf(PatientDocumentBeforeEmailEvent::class),
                PatientDocumentBeforeEmailEvent::EVENT_NAME,
            )
            ->willReturnArgument(0);

        $event = (new PatientDocumentBeforeEmailEventNotifier($dispatcher, $logger))->notify(
            'b@example.com',
            1,
            'bytes-a',
            'a.txt',
            'text/plain',
            'body',
            'Name',
        );

        $this->assertFalse($event->isCancelled());
        $this->assertSame('bytes-a', $event->getAttachmentContents());
    }

    public function testNotifierWithNoListenersLeavesSendUnchanged(): void
    {
        $dispatcher = new EventDispatcher();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        $event = (new PatientDocumentBeforeEmailEventNotifier($dispatcher, $logger))->notify(
            'c@example.com',
            2,
            'plain',
            'plain.txt',
            'text/plain',
            'body',
            'Name',
        );

        $this->assertFalse($event->isCancelled());
        $this->assertSame('plain', $event->getAttachmentContents());
        $this->assertSame('plain.txt', $event->getAttachmentFilename());
    }

    public function testListenerCanReplaceAttachment(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentBeforeEmailEvent::EVENT_NAME,
            static function (PatientDocumentBeforeEmailEvent $event): void {
                $event->replaceAttachment('replaced', 'replaced.pgp', 'application/pgp-encrypted');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $event = (new PatientDocumentBeforeEmailEventNotifier($dispatcher, $logger))->notify(
            'd@example.com',
            3,
            'plain',
            'plain.txt',
            'text/plain',
            'body',
            'Name',
        );

        $this->assertSame('replaced', $event->getAttachmentContents());
        $this->assertSame('replaced.pgp', $event->getAttachmentFilename());
        $this->assertFalse($event->isCancelled());
    }

    public function testThrowingListenerDoesNotCancelSend(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentBeforeEmailEvent::EVENT_NAME,
            static function (): void {
                throw new \RuntimeException('email listener boom');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                PatientDocumentBeforeEmailEvent::EVENT_NAME . ' listener failed',
                $this->callback(static fn(array $context): bool => ($context['event'] ?? null) === PatientDocumentBeforeEmailEvent::EVENT_NAME
                    && isset($context['listener'])
                    && is_string($context['listener'])
                    && str_contains($context['listener'], '{closure}')
                    && ($context['exception'] ?? null) instanceof \RuntimeException),
            );

        $event = (new PatientDocumentBeforeEmailEventNotifier($dispatcher, $logger))->notify(
            'e@example.com',
            4,
            'plain',
            'plain.txt',
            'text/plain',
            'body',
            'Name',
        );

        $this->assertFalse($event->isCancelled());
        $this->assertSame('plain', $event->getAttachmentContents());
    }

    public function testTypeErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentBeforeEmailEvent::EVENT_NAME,
            static function (): void {
                throw new \TypeError('forced type error');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\TypeError::class);
        (new PatientDocumentBeforeEmailEventNotifier($dispatcher, $logger))->notify(
            'e@example.com',
            4,
            'plain',
            'plain.txt',
            'text/plain',
            'body',
            'Name',
        );
    }

    public function testErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentBeforeEmailEvent::EVENT_NAME,
            static function (): void {
                throw new \Error('hard');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\Error::class);
        (new PatientDocumentBeforeEmailEventNotifier($dispatcher, $logger))->notify(
            'e@example.com',
            4,
            'plain',
            'plain.txt',
            'text/plain',
            'body',
            'Name',
        );
    }
}
