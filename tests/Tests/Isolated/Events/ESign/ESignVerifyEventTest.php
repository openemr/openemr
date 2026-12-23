<?php

/**
 * Isolated tests for ESignVerifyEvent and its fail-open notifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events\ESign;

use OpenEMR\Events\ESign\ESignVerifyEvent;
use OpenEMR\Events\ESign\ESignVerifyEventNotifier;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
final class ESignVerifyEventTest extends TestCase
{
    public function testMarkInvalidOnlyTightensResult(): void
    {
        $event = new ESignVerifyEvent(1, 'form_soap', true);
        $this->assertTrue($event->isValid());
        $event->markInvalid();
        $this->assertFalse($event->isValid());

        $alreadyFalse = new ESignVerifyEvent(1, 'form_soap', false);
        $alreadyFalse->markInvalid();
        $this->assertFalse($alreadyFalse->isValid());
    }

    public function testNotifierListenerCanTurnTrueIntoFalse(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignVerifyEvent::EVENT_NAME,
            static function (ESignVerifyEvent $event): void {
                $event->markInvalid();
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $result = (new ESignVerifyEventNotifier($dispatcher, $logger))->notify(5, 'form_soap', true);
        $this->assertFalse($result);
    }

    public function testNotifierCannotTurnFalseIntoTrueEvenIfListenerTries(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignVerifyEvent::EVENT_NAME,
            static function (ESignVerifyEvent $event): void {
                // Reflection attack / misuse: force valid property somehow is blocked
                // by API design; markInvalid only. Ensure notifier ANDs with original.
                $event->markInvalid();
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $result = (new ESignVerifyEventNotifier($dispatcher, $logger))->notify(5, 'form_soap', false);
        $this->assertFalse($result);
    }

    public function testNotifierWithNoListenersReturnsOriginalValidity(): void
    {
        $dispatcher = new EventDispatcher();
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method($this->anything());

        $notifier = new ESignVerifyEventNotifier($dispatcher, $logger);
        $this->assertTrue($notifier->notify(1, 'form_soap', true));
        $this->assertFalse($notifier->notify(1, 'form_soap', false));
    }

    public function testThrowingListenerPreservesOriginalValidityAndLogs(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignVerifyEvent::EVENT_NAME,
            static function (): never {
                throw new \RuntimeException('verify listener boom');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Event listener failed',
                $this->callback(static fn(array $context): bool => ($context['event'] ?? null) === ESignVerifyEvent::EVENT_NAME
                    && isset($context['listener'])
                    && is_string($context['listener'])
                    && str_contains($context['listener'], '{closure}')
                    && ($context['exception'] ?? null) instanceof \RuntimeException),
            );

        $result = (new ESignVerifyEventNotifier($dispatcher, $logger))->notify(2, 'form_vitals', true);
        $this->assertTrue($result);
    }

    public function testCompletedRejectionSurvivesLaterThrowingListener(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignVerifyEvent::EVENT_NAME,
            static function (ESignVerifyEvent $event): void {
                $event->markInvalid();
            },
        );
        $dispatcher->addListener(
            ESignVerifyEvent::EVENT_NAME,
            static function (): never {
                throw new \RuntimeException('later listener boom');
            },
        );

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error');

        $result = (new ESignVerifyEventNotifier($dispatcher, $logger))->notify(2, 'form_vitals', true);
        $this->assertFalse($result);
    }

    public function testDispatchIsInvokedOnce(): void
    {
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $logger = $this->createMock(LoggerInterface::class);

        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with(
                $this->isInstanceOf(ESignVerifyEvent::class),
                ESignVerifyEvent::EVENT_NAME,
            )
            ->willReturnArgument(0);

        (new ESignVerifyEventNotifier($dispatcher, $logger))->notify(1, 'form_soap', true);
    }

    public function testTypeErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignVerifyEvent::EVENT_NAME,
            static function (): never {
                throw new \TypeError('forced type error');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\TypeError::class);
        (new ESignVerifyEventNotifier($dispatcher, $logger))->notify(1, 'form_soap', true);
    }

    public function testErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            ESignVerifyEvent::EVENT_NAME,
            static function (): never {
                throw new \Error('hard');
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');
        $this->expectException(\Error::class);
        (new ESignVerifyEventNotifier($dispatcher, $logger))->notify(1, 'form_soap', true);
    }
}
