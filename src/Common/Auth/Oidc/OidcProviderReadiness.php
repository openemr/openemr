<?php

/**
 * Asks the OIDC provider modules whether one is ready to sign users in.
 *
 * Sign-in and the globals save both decide from this one answer. Each
 * listener runs on its own, so a provider that throws a RuntimeException
 * can't hide another provider's markReady(), and the failure resolves to
 * ProbeFailed instead of failing the login page while OIDC-only login is on.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc;

use OpenEMR\Common\Auth\Oidc\Event\OidcProviderReadinessEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;

final readonly class OidcProviderReadiness
{
    public function __construct(
        private EventDispatcherInterface $dispatcher,
        private LoggerInterface $logger,
    ) {
    }

    public function resolve(): OidcReadiness
    {
        try {
            $listeners = $this->dispatcher->getListeners(OidcProviderReadinessEvent::EVENT_NAME);
        } catch (\RuntimeException $e) {
            // A lazy listener can fail while the dispatcher builds it.
            $this->logger->error('OIDC readiness: could not list the provider listeners', ['exception' => $e]);
            return OidcReadiness::ProbeFailed;
        }

        $event = new OidcProviderReadinessEvent();
        $probeFailed = false;
        $answered = false;
        foreach ($listeners as $listener) {
            if (!is_callable($listener)) {
                continue;
            }
            $answered = true;
            try {
                $listener($event, OidcProviderReadinessEvent::EVENT_NAME, $this->dispatcher);
            } catch (\RuntimeException $e) {
                $probeFailed = true;
                $this->logger->error('OIDC readiness: a provider listener failed', ['exception' => $e]);
            }
        }

        return match (true) {
            $event->isReady() => OidcReadiness::Ready,
            $probeFailed => OidcReadiness::ProbeFailed,
            $answered => OidcReadiness::NotReady,
            default => OidcReadiness::NoProvider,
        };
    }
}
