<?php

/**
 * What an OIDC ID token must match to be accepted.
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

final readonly class OidcValidationParameters
{
    public const DEFAULT_CLOCK_SKEW_SECONDS = 30;
    public const DEFAULT_MAX_TOKEN_AGE_SECONDS = 86400;

    /**
     * @param non-empty-string $expectedIssuer the iss claim the token must carry
     * @param non-empty-string $expectedAudience the client id the aud claim must include
     * @param non-negative-int $clockSkewSeconds leeway for exp, nbf and iat
     * @param non-negative-int $maxTokenAgeSeconds how long after iat a token is still accepted
     * @param non-empty-list<non-empty-string> $allowedAlgorithms
     */
    public function __construct(
        public string $expectedIssuer,
        public string $expectedAudience,
        public int $clockSkewSeconds = self::DEFAULT_CLOCK_SKEW_SECONDS,
        public int $maxTokenAgeSeconds = self::DEFAULT_MAX_TOKEN_AGE_SECONDS,
        public array $allowedAlgorithms = ['RS256'],
    ) {
    }
}
