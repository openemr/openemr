<?php

/**
 * The OIDC token revocation list, which signs a session out before its token expires.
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

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;

final readonly class TokenRevocationService implements TokenRevocationCheckerInterface
{
    /** Longest key oidc_token_revocation.jti holds. */
    public const MAX_KEY_LENGTH = 512;

    public function __construct(
        private EventAuditLogger $auditLogger,
    ) {
    }

    /**
     * Revoking a key twice stores one entry and audits both requests.
     *
     * @param non-empty-string $revocationKey a ValidatedToken's revocationKey
     * @param \DateTimeImmutable $tokenExpiry when the token expires; the entry is not needed after it
     * @throws \DomainException when the key is longer than MAX_KEY_LENGTH
     */
    public function revoke(string $revocationKey, \DateTimeImmutable $tokenExpiry): void
    {
        if (strlen($revocationKey) > self::MAX_KEY_LENGTH) {
            throw new \DomainException('Revocation key is too long');
        }

        // INSERT IGNORE lets concurrent revocations of one key both succeed.
        QueryUtils::sqlStatementThrowException(
            'INSERT IGNORE INTO `oidc_token_revocation` (`jti`, `token_expiry`) VALUES (?, FROM_UNIXTIME(?))',
            [$revocationKey, $tokenExpiry->getTimestamp()],
            true,
        );
        $this->auditLogger->newEvent('security', '', '', 1, 'OIDC token revoked: ' . $revocationKey);
    }

    /**
     * Matches on the SHA-256 column, which compares bytes: the text column's
     * collation ignores case, and token ids are case-sensitive.
     */
    public function isRevoked(string $revocationKey): bool
    {
        $rows = QueryUtils::fetchRecords(
            'SELECT 1 FROM `oidc_token_revocation` WHERE `jti_sha256` = UNHEX(SHA2(?, 256))',
            [$revocationKey],
            true,
        );

        return $rows !== [];
    }
}
