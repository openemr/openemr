<?php

/**
 * Isolated tests for FailOpenEventDispatch logging and catch scope.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Supermagnum
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events;

use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Events\FailOpenEventDispatch;
use OpenEMR\Events\ListenerFailure;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\GenericEvent;
use Symfony\Contracts\EventDispatcher\Event;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

#[Group('isolated')]
final class FailOpenEventDispatchTest extends TestCase
{
    public function testLogsEventNameAndListenerClassOnRuntimeException(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', [new class {
            public function __invoke(): never
            {
                throw new \RuntimeException('boom');
            }
        }, '__invoke']);

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Event listener failed',
                $this->callback(static fn(array $context): bool => ($context['event'] ?? null) === 'test.event'
                    && isset($context['listener'])
                    && is_string($context['listener'])
                    && $context['listener'] !== ''
                    && $context['listener'] !== 'unknown'
                    && ($context['exception'] ?? null) instanceof \RuntimeException),
            );

        $ok = FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
        $this->assertFalse($ok);
    }

    public function testLogsClosureListenerAsClosure(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', static function (): never {
            throw new \RuntimeException('closure boom');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Event listener failed',
                $this->callback(static fn(array $context): bool => ($context['event'] ?? null) === 'test.event'
                    && isset($context['listener'])
                    && is_string($context['listener'])
                    && str_contains($context['listener'], '{closure}')),
            );

        FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
    }

    public function testLogicExceptionFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', static function (): never {
            throw new \LogicException('coding error');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $this->expectException(\LogicException::class);
        FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
    }

    public function testCryptoGenExceptionFromListenerIsCaughtAndLogged(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', static function (): never {
            throw new CryptoGenException('crypto failed');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('error')
            ->with(
                'Event listener failed',
                $this->callback(static fn(array $context): bool => ($context['exception'] ?? null) instanceof CryptoGenException),
            );

        $ok = FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
        $this->assertFalse($ok);
    }

    public function testPlainExceptionFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', static function (): never {
            throw new \Exception('plain exception');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $this->expectException(\Exception::class);
        FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
    }

    public function testErrorExceptionFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', static function (): never {
            throw new \ErrorException('converted warning');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $this->expectException(\ErrorException::class);
        FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
    }

    public function testTypeErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', static function (): never {
            throw new \TypeError('forced type error');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $this->expectException(\TypeError::class);
        FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
    }

    public function testErrorFromListenerPropagates(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener('test.event', static function (): never {
            throw new \Error('hard error');
        });

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('error');

        $this->expectException(\Error::class);
        FailOpenEventDispatch::dispatch(
            $dispatcher,
            $logger,
            new GenericEvent(),
            'test.event',
        );
    }

    /** One listener's failure doesn't stop the ones after it; each failure is returned with its listener. */
    public function testEachListenerRunsAndFailuresAreReturned(): void
    {
        $dispatcher = new EventDispatcher();
        $ran = [];
        $dispatcher->addListener('test.event', static function (): never {
            throw new \RuntimeException('first is down');
        }, 20);
        $dispatcher->addListener('test.event', [new class {
            /** Fails, as a module listener whose service is down would. */
            public function onEvent(): never
            {
                throw new \RuntimeException('second is down');
            }
        }, 'onEvent'], 10);
        $dispatcher->addListener('test.event', static function () use (&$ran): void {
            $ran[] = 'last';
        }, 0);

        $failures = FailOpenEventDispatch::dispatchEach($dispatcher, new NullLogger(), new GenericEvent(), 'test.event');

        self::assertSame(['last'], $ran, 'the listener after the failures still ran');
        self::assertCount(2, $failures);
        self::assertContainsOnlyInstancesOf(ListenerFailure::class, $failures);
        self::assertSame(self::class . '::{closure}', $failures[0]->listener);
        self::assertStringEndsWith('::onEvent', $failures[1]->listener);
        self::assertSame('first is down', $failures[0]->exception->getMessage());
        self::assertFalse(FailOpenEventDispatch::dispatch($dispatcher, new NullLogger(), new GenericEvent(), 'test.event'));
    }

    /**
     * A lazy listener whose factory fails while the listeners are listed is one failure, logged and
     * returned, not an exception that would make the saved work look failed; the next dispatch, once
     * the factory works, calls every listener again.
     */
    public function testALazyListenerFactoryThatFailsIsReturnedAsAFailure(): void
    {
        $dispatcher = new EventDispatcher();
        // What the listeners did, and whether the lazy listener's service is down.
        $state = new class {
            public bool $down = true;

            /** @var list<string> */
            public array $ran = [];

            /** Records that the lazy listener ran. */
            public function onEvent(): void
            {
                $this->ran[] = 'lazy';
            }
        };
        $dispatcher->addListener('test.event', static function () use ($state): void {
            $state->ran[] = 'first';
        }, 10);
        $dispatcher->addListener('test.event', [static function () use ($state): object {
            if ($state->down) {
                throw new \RuntimeException('the listener service is down');
            }
            return $state;
        }, 'onEvent']);

        $failures = FailOpenEventDispatch::dispatchEach($dispatcher, new NullLogger(), new GenericEvent(), 'test.event');

        self::assertCount(1, $failures);
        self::assertSame('the listener service is down', $failures[0]->exception->getMessage());
        self::assertSame([], $state->ran, 'no listener can be called when they can\'t be listed');

        // Once the factory works, the next dispatch builds the listeners again and calls them all,
        // rather than finding the empty list Symfony cached when the factory failed.
        $state->down = false;
        self::assertSame([], FailOpenEventDispatch::dispatchEach($dispatcher, new NullLogger(), new GenericEvent(), 'test.event'));
        self::assertSame(['first', 'lazy'], $state->ran);
    }

    /** A listener that stops the event keeps the later ones from running, as the dispatcher does. */
    public function testAStoppedEventStopsLaterListeners(): void
    {
        $dispatcher = new EventDispatcher();
        $ran = [];
        $dispatcher->addListener('test.event', static function (Event $event): void {
            $event->stopPropagation();
        }, 10);
        $dispatcher->addListener('test.event', static function () use (&$ran): void {
            $ran[] = 'later';
        }, 0);

        self::assertTrue(FailOpenEventDispatch::dispatch($dispatcher, new NullLogger(), new Event(), 'test.event'));
        self::assertSame([], $ran);
    }

    /** A listener gets the event, its name and the dispatcher, as the dispatcher would pass them. */
    public function testListenersGetTheDispatchersArguments(): void
    {
        $dispatcher = new EventDispatcher();
        $seen = [];
        $dispatcher->addListener('test.event', static function (object $event, string $name, object $from) use (&$seen): void {
            $seen = [$event, $name, $from];
        });
        $event = new GenericEvent();

        FailOpenEventDispatch::dispatch($dispatcher, new NullLogger(), $event, 'test.event');

        self::assertSame([$event, 'test.event', $dispatcher], $seen);
    }

    /** A dispatcher that can't list its listeners is dispatched whole, and its failure still caught. */
    public function testADispatcherWithoutAListenerListIsDispatchedWhole(): void
    {
        $dispatcher = new class implements EventDispatcherInterface {
            public function dispatch(object $event, ?string $eventName = null): object
            {
                throw new \RuntimeException('down');
            }
        };

        $failures = FailOpenEventDispatch::dispatchEach($dispatcher, new NullLogger(), new GenericEvent(), 'test.event');

        self::assertCount(1, $failures);
        self::assertSame('down', $failures[0]->exception->getMessage());
    }
}
