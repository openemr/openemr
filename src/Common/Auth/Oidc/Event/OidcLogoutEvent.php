<?php

/**
 * Dispatched when a user signs out of a session started by an OIDC sign-in,
 * before the session is destroyed. A module can use it to end the session
 * at the provider too. Core closes the local session even when a listener
 * throws, but a listener must not exit: that would leave the session open.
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

final class OidcLogoutEvent extends Event
{
    public const EVENT_NAME = 'oidc.logout';

    /**
     * @param non-empty-string $issuer the provider that signed the user in
     * @param non-empty-string $subject the user's subject at that provider
     * @param string $username the local username, empty when the session no longer has one
     * @param ?non-empty-string $revocationKey the revocation key of the token the session rests on
     */
    public function __construct(
        public readonly string $issuer,
        public readonly string $subject,
        public readonly string $username,
        public readonly ?string $revocationKey,
    ) {
    }
}
