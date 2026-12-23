<?php

/**
 * Isolated tests for ESignSignedEvent and its fail-open notifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\ESign;

use OpenEMR\Events\ESign\ESignSignedEvent;
use OpenEMR\Events\ESign\ESignSignedEventNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
final class ESignSignedEventTest extends TestCase
{
    public function testEventExposesConstructorData(): void
    {
        $event = new ESignSignedEvent(10, 55, 'form_soap', 7, true, 'note', ['a' => 1]);

        $this->assertSame(10, $event->getSignatureId());
        $this->assertSame(55, $event->getTableId());
        $this->assertSame('form_soap', $event->getTableName());
        $this->assertSame(7, $event->getUserId());
        $this->assertTrue($event->isLocked());
        $this->assertSame('note', $event->getAmendment());
        $this->assertSame(['a' => 1], $event->getData());
        $this->assertSame([], $event->getWarnings());
        $event->addWarning('OpenPGP e-sign was requested but this user has no server-side secret key.');
        $this->assertSame(
            ['OpenPGP e-sign was requested but this user has no server-side secret key.'],
            $event->getWarnings(),
        );
    }

    public function testNotifierDispatchesExactlyOnce(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->callback(static fn(ESignSignedEvent $event): bool => $event->getSignatureId() === 3
                    && $event->getTableId() === 9
                    && $event->getTableName() === 'form_vitals'
                    && $event->getUserId() === 2
                    && $event->isLocked() === false
                    && $event->getAmendment() === null
                    && $event->getData() === ['x' => 'y']),
                ESignSignedEvent::EVENT_NAME,
            )
            ->willReturnArgument(0);

        (new ESignSignedEventNotifier($dispatcher, $logger))->notify(
            3,
            9,
            'form_vitals',
            2,
            false,
            null,
            ['x' => 'y'],
        );
    }

    public function testNotifyAfterSignPreservesDecimalStringUserId(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->callback(static fn(ESignSignedEvent $event): bool => $event->getUserId() === 7),
                ESignSignedEvent::EVENT_NAME,
            )
            ->willReturnArgument(0);

        (new ESignSignedEventNotifier($dispatcher, $logger))->notifyAfterSign(
            3,
            9,
            'form_vitals',
            '7',
            false,
            null,
            ['x' => 'y'],
        );
    }

    public function testNotifierWithNoListenersCompletesWithoutLogging(): void
    {
        $dispatcher = new EventDispatcher();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        (new ESignSignedEventNotifier($dispatcher, $logger))->notify(
            1,
            1,
            'form_soap',
            1,
            false,
            null,
            [],
        );
    }

    public function testThrowingListenerIsCaughtAndLogged(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignSignedEvent::EVENT_NAME,
            static function (): never {
                throw new \RuntimeException('esign listener boom');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Event listener failed',
                $this->callback(static fn(array $context): bool => ($context['signature_id'] ?? null) === 8
                    && ($context['event'] ?? null) === ESignSignedEvent::EVENT_NAME
                    && isset($context['listener'])
                    && is_string($context['listener'])
                    && str_contains($context['listener'], '{closure}')
                    && ($context['exception'] ?? null) instanceof \RuntimeException),
            );

        (new ESignSignedEventNotifier($dispatcher, $logger))->notify(
            8,
            1,
            'form_soap',
            1,
            false,
            null,
            [],
        );
    }

    public function testTypeErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignSignedEvent::EVENT_NAME,
            static function (): never {
                throw new \TypeError('forced type error');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\TypeError::class);
        (new ESignSignedEventNotifier($dispatcher, $logger))->notify(
            1,
            1,
            'form_soap',
            1,
            false,
            null,
            [],
        );
    }

    public function testErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignSignedEvent::EVENT_NAME,
            static function (): never {
                throw new \Error('hard');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\Error::class);
        (new ESignSignedEventNotifier($dispatcher, $logger))->notify(
            1,
            1,
            'form_soap',
            1,
            false,
            null,
            [],
        );
    }
}
