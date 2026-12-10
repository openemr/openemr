<?php

/**
 * Isolated tests for PatientDocumentCreatedEvent and its fail-open notifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\PatientDocuments;

use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEvent;
use OpenEMR\Events\PatientDocuments\PatientDocumentCreatedEventNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
final class PatientDocumentCreatedEventTest extends TestCase
{
    public function testEventExposesConstructorDataAndLazyPlaintext(): void
    {
        $counter = new \stdClass();
        $counter->calls = 0;
        $event = new PatientDocumentCreatedEvent(
            42,
            'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee',
            7,
            'application/pdf',
            str_repeat('a', 128),
            static function () use ($counter): string {
                $counter->calls++;
                return 'plaintext-bytes';
            },
        );

        $this->assertSame(42, $event->getDocumentId());
        $this->assertSame('aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee', $event->getUuid());
        $this->assertSame(7, $event->getPid());
        $this->assertSame('application/pdf', $event->getMimetype());
        $this->assertSame(str_repeat('a', 128), $event->getHash());
        $this->assertSame(0, $counter->calls);
        $this->assertSame('plaintext-bytes', $event->getPlaintext());
        $this->assertSame(1, $counter->calls);
    }

    public function testNotifierDispatchesExactlyOnceWithCorrectEvent(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->callback(static fn(PatientDocumentCreatedEvent $event): bool => $event->getDocumentId() === 99
                    && $event->getUuid() === 'uuid-99'
                    && $event->getPid() === 3
                    && $event->getMimetype() === 'text/plain'
                    && $event->getHash() === 'hash-99'
                    && $event->getPlaintext() === 'body'),
                PatientDocumentCreatedEvent::EVENT_NAME,
            )
            ->willReturnArgument(0);

        (new PatientDocumentCreatedEventNotifier($dispatcher, $logger))->notify(
            99,
            'uuid-99',
            3,
            'text/plain',
            'hash-99',
            static fn (): string => 'body',
        );
    }

    public function testNotifierWithNoListenersCompletesWithoutSideEffects(): void
    {
        $dispatcher = new EventDispatcher();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        $plaintextCalls = 0;
        (new PatientDocumentCreatedEventNotifier($dispatcher, $logger))->notify(
            1,
            'uuid',
            1,
            'text/plain',
            'hash',
            static function () use (&$plaintextCalls): string {
                $plaintextCalls++;
                return 'x';
            },
        );

        // No listener means the callable is never forced by the notifier itself.
        $this->assertSame(0, $plaintextCalls);
    }

    public function testThrowingListenerIsCaughtAndLogged(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentCreatedEvent::EVENT_NAME,
            static function (): void {
                throw new \RuntimeException('listener boom');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                PatientDocumentCreatedEvent::EVENT_NAME . ' listener failed',
                $this->callback(static fn(array $context): bool => ($context['document_id'] ?? null) === 5
                    && ($context['event'] ?? null) === PatientDocumentCreatedEvent::EVENT_NAME
                    && isset($context['listener'])
                    && is_string($context['listener'])
                    && str_contains($context['listener'], '{closure}')
                    && ($context['exception'] ?? null) instanceof \RuntimeException),
            );

        (new PatientDocumentCreatedEventNotifier($dispatcher, $logger))->notify(
            5,
            'uuid',
            1,
            'text/plain',
            'hash',
            static fn (): string => 'x',
        );
    }

    public function testNestedDispatchFromListenerIsSkipped(): void
    {
        $dispatcher = new EventDispatcher();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('debug')
            ->with(
                'Skipping nested patient.document.created dispatch',
                $this->callback(static fn(array $context): bool => ($context['document_id'] ?? null) === 2),
            );
        $logger->expects($this->never())->method('error');

        $notifier = new PatientDocumentCreatedEventNotifier($dispatcher, $logger);
        $nestedCalls = 0;
        $dispatcher->addListener(
            PatientDocumentCreatedEvent::EVENT_NAME,
            static function () use ($notifier, &$nestedCalls): void {
                $nestedCalls++;
                $notifier->notify(
                    2,
                    'uuid-nested',
                    1,
                    'text/plain',
                    'hash',
                    static fn (): string => 'nested',
                );
            },
        );

        $notifier->notify(
            1,
            'uuid',
            1,
            'text/plain',
            'hash',
            static fn (): string => 'outer',
        );

        $this->assertSame(1, $nestedCalls);
    }

    public function testTypeErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentCreatedEvent::EVENT_NAME,
            static function (): void {
                throw new \TypeError('forced type error');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\TypeError::class);
        (new PatientDocumentCreatedEventNotifier($dispatcher, $logger))->notify(
            1,
            'u',
            1,
            'text/plain',
            'h',
            static fn (): string => 'x',
        );
    }

    public function testErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            PatientDocumentCreatedEvent::EVENT_NAME,
            static function (): void {
                throw new \Error('hard');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\Error::class);
        (new PatientDocumentCreatedEventNotifier($dispatcher, $logger))->notify(
            1,
            'u',
            1,
            'text/plain',
            'h',
            static fn (): string => 'x',
        );
    }
}
