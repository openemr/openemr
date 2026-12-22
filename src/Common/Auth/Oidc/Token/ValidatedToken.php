<?php

/**
 * An OIDC ID token that passed validation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Token;

use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;

final readonly class ValidatedToken
{
    /**
     * @param array<string, mixed> $claims every claim, with dates as Unix timestamps
     * @param ?non-empty-string $jti the jti claim, or null when the provider sent none
     * @param non-empty-string $revocationKey a key derived from iss and the jti, or from iss, sub and iat;
     *   store this, not $jti, to revoke or track the token later
     */
    public function __construct(
        public NormalizedIdentity $identity,
        public array $claims,
        public \DateTimeImmutable $expiresAt,
        public ?string $jti,
        public string $revocationKey,
    ) {
    }
}
