<?php

/**
 * Isolated tests for FailOpenEventDispatch logging and catch scope.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Events;

use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Events\FailOpenEventDispatch;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\EventDispatcher\GenericEvent;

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
}
