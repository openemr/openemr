<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc;

use OpenEMR\Common\Auth\Oidc\Event\OidcProviderReadinessEvent;
use OpenEMR\Common\Auth\Oidc\OidcProviderReadiness;
use OpenEMR\Common\Auth\Oidc\OidcReadiness;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class OidcProviderReadinessIsolatedTest extends TestCase
{
    #[Test]
    public function noProviderWhenNoListenerAnswers(): void
    {
        self::assertSame(OidcReadiness::NoProvider, $this->resolve(new EventDispatcher()));
    }

    #[Test]
    public function notReadyWhenAProviderAnswersWithoutMarkingReady(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcProviderReadinessEvent::EVENT_NAME, static function (): void {
        });

        self::assertSame(OidcReadiness::NotReady, $this->resolve($dispatcher));
    }

    #[Test]
    public function readyWhenAProviderMarksReady(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(
            OidcProviderReadinessEvent::EVENT_NAME,
            static fn (OidcProviderReadinessEvent $event) => $event->markReady(),
        );

        self::assertSame(OidcReadiness::Ready, $this->resolve($dispatcher));
        self::assertTrue($this->resolve($dispatcher)->isReady());
    }

    #[Test]
    public function probeFailedAndLoggedWhenAProviderThrows(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcProviderReadinessEvent::EVENT_NAME, static function (): void {
            throw new \RuntimeException('config table missing');
        });
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with(
            'OIDC readiness: a provider listener failed',
            self::callback(static fn (array $context): bool => ($context['exception'] ?? null) instanceof \RuntimeException),
        );

        self::assertSame(OidcReadiness::ProbeFailed, (new OidcProviderReadiness($dispatcher, $logger))->resolve());
        self::assertFalse(OidcReadiness::ProbeFailed->isReady());
    }

    #[Test]
    public function aFailingProviderDoesNotHideAReadyOne(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcProviderReadinessEvent::EVENT_NAME, static function (): void {
            throw new \RuntimeException('bad provider');
        });
        $dispatcher->addListener(
            OidcProviderReadinessEvent::EVENT_NAME,
            static fn (OidcProviderReadinessEvent $event) => $event->markReady(),
        );

        self::assertSame(OidcReadiness::Ready, $this->resolve($dispatcher));
    }

    #[Test]
    public function probeFailedWhenListingTheListenersFails(): void
    {
        $dispatcher = new class extends EventDispatcher {
            public function getListeners(?string $eventName = null): array
            {
                throw new \RuntimeException('lazy listener failed');
            }
        };
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error')->with('OIDC readiness: could not list the provider listeners');

        self::assertSame(OidcReadiness::ProbeFailed, (new OidcProviderReadiness($dispatcher, $logger))->resolve());
    }

    #[Test]
    public function aProviderDefectIsNotSwallowed(): void
    {
        $dispatcher = new EventDispatcher();
        $dispatcher->addListener(OidcProviderReadinessEvent::EVENT_NAME, static function (): void {
            throw new \LogicException('defect');
        });

        $this->expectException(\LogicException::class);
        $this->resolve($dispatcher);
    }

    private function resolve(EventDispatcher $dispatcher): OidcReadiness
    {
        return (new OidcProviderReadiness($dispatcher, new NullLogger()))->resolve();
    }
}
