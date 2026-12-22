<?php

/**
 * Isolated tests for DocumentIntegrityCheckEvent and its fail-open notifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\PatientDocuments;

use OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEvent;
use OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEventNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
final class DocumentIntegrityCheckEventTest extends TestCase
{
    public function testEventExposesHashDataAndAppendsMessages(): void
    {
        $event = new DocumentIntegrityCheckEvent(
            12,
            4,
            'stored',
            'current',
            false,
            'base message',
        );

        $this->assertSame(12, $event->getDocumentId());
        $this->assertSame(4, $event->getPid());
        $this->assertSame('stored', $event->getStoredHash());
        $this->assertSame('current', $event->getCurrentHash());
        $this->assertFalse($event->hashMatches());
        $this->assertSame('base message', $event->getMessages());

        $event->appendMessage('OpenPGP: valid');
        $this->assertSame('base message | OpenPGP: valid', $event->getMessages());
        $this->assertSame(['OpenPGP: valid'], $event->getExtraMessages());
    }

    public function testNotifierDispatchesExactlyOnceAndReturnsAugmentedMessages(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            DocumentIntegrityCheckEvent::EVENT_NAME,
            static function (DocumentIntegrityCheckEvent $event): void {
                $event->appendMessage('extra');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $result = (new DocumentIntegrityCheckEventNotifier($dispatcher, $logger))->notify(
            1,
            2,
            'h1',
            'h1',
            true,
            'ok',
        );

        $this->assertSame('ok | extra', $result);
    }

    public function testNotifierWithNoListenersReturnsOriginalMessages(): void
    {
        $dispatcher = new EventDispatcher();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        $result = (new DocumentIntegrityCheckEventNotifier($dispatcher, $logger))->notify(
            1,
            null,
            'a',
            'a',
            true,
            'unchanged',
        );

        $this->assertSame('unchanged', $result);
    }

    public function testThrowingListenerReturnsOriginalMessagesAndLogs(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            DocumentIntegrityCheckEvent::EVENT_NAME,
            static function (): void {
                throw new \RuntimeException('integrity listener boom');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                DocumentIntegrityCheckEvent::EVENT_NAME . ' listener failed',
                $this->callback(static fn(array $context): bool => ($context['document_id'] ?? null) === 3
                    && ($context['event'] ?? null) === DocumentIntegrityCheckEvent::EVENT_NAME
                    && isset($context['listener'])
                    && is_string($context['listener'])
                    && str_contains($context['listener'], '{closure}')
                    && ($context['exception'] ?? null) instanceof \RuntimeException),
            );

        $result = (new DocumentIntegrityCheckEventNotifier($dispatcher, $logger))->notify(
            3,
            1,
            'a',
            'b',
            false,
            'original',
        );

        $this->assertSame('original', $result);
    }

    public function testDispatchIsInvokedOnceViaMock(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->isInstanceOf(DocumentIntegrityCheckEvent::class),
                DocumentIntegrityCheckEvent::EVENT_NAME,
            )
            ->willReturnCallback(static fn(DocumentIntegrityCheckEvent $event): \OpenEMR\Events\PatientDocuments\DocumentIntegrityCheckEvent => $event);

        (new DocumentIntegrityCheckEventNotifier($dispatcher, $logger))->notify(
            1,
            1,
            'a',
            'a',
            true,
            'm',
        );
    }

    public function testTypeErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            DocumentIntegrityCheckEvent::EVENT_NAME,
            static function (): void {
                throw new \TypeError('forced type error');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\TypeError::class);
        (new DocumentIntegrityCheckEventNotifier($dispatcher, $logger))->notify(
            1,
            1,
            'a',
            'a',
            true,
            'm',
        );
    }

    public function testErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            DocumentIntegrityCheckEvent::EVENT_NAME,
            static function (): void {
                throw new \Error('hard');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\Error::class);
        (new DocumentIntegrityCheckEventNotifier($dispatcher, $logger))->notify(
            1,
            1,
            'a',
            'a',
            true,
            'm',
        );
    }
}
