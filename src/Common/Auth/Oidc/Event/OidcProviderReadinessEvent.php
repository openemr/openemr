<?php

/**
 * Asks OIDC provider modules whether one is configured to sign users in.
 *
 * A provider module listens for this event and calls markReady() once its
 * connection settings are complete. It is a configuration check, not a
 * reachability check: a provider whose identity provider is down still
 * reports ready. Core never names a provider, so any number of them can
 * answer.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Event;

use Symfony\Contracts\EventDispatcher\Event;

final class OidcProviderReadinessEvent extends Event
{
    public const EVENT_NAME = 'oidc.provider.readiness';

    private bool $ready = false;

    /** Any one provider marking ready is enough. */
    public function markReady(): void
    {
        $this->ready = true;
    }

    public function isReady(): bool
    {
        return $this->ready;
    }
}
