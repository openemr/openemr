<?php

/**
 * The HTTP status and JSON body that answer an OIDC session refresh.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\Oidc\Session;

final readonly class OidcSessionRefreshResult
{
    /**
     * @param array{success: true, expires_at: int}|array{error: non-empty-string} $body
     */
    private function __construct(
        public int $httpStatus,
        public array $body,
    ) {
    }

    public static function ok(\DateTimeImmutable $expiresAt): self
    {
        return new self(200, ['success' => true, 'expires_at' => $expiresAt->getTimestamp()]);
    }

    /**
     * @param non-empty-string $error a machine-readable code, such as token_invalid
     */
    public static function error(int $httpStatus, string $error): self
    {
        return new self($httpStatus, ['error' => $error]);
    }
}
