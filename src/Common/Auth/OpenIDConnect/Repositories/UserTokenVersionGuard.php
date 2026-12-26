<?php

/**
 * Keeps a token request from saving tokens after the user's tokens were all revoked.
 *
 * Every revocation of all of a user's tokens raises users.user_token_version, and a token
 * is saved only while the version its request captured is still the stored one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\Repositories;

use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Auth\Uuid\UuidRegistry;
use OpenEMR\Common\Database\QueryUtils;

final class UserTokenVersionGuard
{
    /**
     * Captured user_token_version values, keyed by user UUID string.
     * Populated by capture() before token issuance, checked by
     * runUnlessRevoked() before token persistence.
     *
     * @var array<string, int>
     */
    private static array $capturedVersions = [];

    /**
     * Capture the current user_token_version for a user before any token
     * save operation. Call this once per request after authenticating the
     * user but before issuing new tokens.
     *
     * @param string|null $userUuid The user's UUID string (as stored in users.uuid),
     *                              or null to skip capture.
     */
    public static function capture(?string $userUuid): void
    {
        if ($userUuid === null || $userUuid === '') {
            return;
        }
        if (isset(self::$capturedVersions[$userUuid])) {
            return;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT user_token_version FROM users WHERE uuid = ?',
            [UuidRegistry::uuidToBytes($userUuid)],
            false
        );
        self::$capturedVersions[$userUuid] = is_array($row)
            ? (int) ($row['user_token_version'] ?? 0)
            : 0;
    }

    /**
     * Run $saveTokens only if the user's token version has not changed since
     * capture(). Throws OAuthServerException::invalidGrant if the user's
     * tokens were revoked (version bumped) in between.
     *
     * @param string|null $userUuid The user's UUID string, or null to skip check
     * @param callable(): mixed $saveTokens Token persistence logic
     * @return mixed
     * @throws OAuthServerException invalid_grant when user tokens were revoked
     */
    public static function runUnlessRevoked(?string $userUuid, callable $saveTokens): mixed
    {
        if ($userUuid === null || $userUuid === '') {
            return $saveTokens();
        }
        if (!isset(self::$capturedVersions[$userUuid])) {
            return $saveTokens();
        }
        $capturedVersion = self::$capturedVersions[$userUuid];
        return QueryUtils::inOuterTransaction(static function () use ($userUuid, $capturedVersion, $saveTokens): mixed {
            $row = QueryUtils::querySingleRow(
                'SELECT user_token_version FROM users WHERE uuid = ? LOCK IN SHARE MODE',
                [UuidRegistry::uuidToBytes($userUuid)],
                false
            );
            if (!is_array($row) || self::fromColumn($row['user_token_version'] ?? null) !== $capturedVersion) {
                throw OAuthServerException::invalidGrant("The user's tokens were revoked during this request");
            }
            return $saveTokens();
        });
    }

    /**
     * Drivers may return an integer column as a numeric string.
     */
    private static function fromColumn(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Clear the captured version for a user (test helper).
     */
    public static function clearCapture(string $userUuid): void
    {
        unset(self::$capturedVersions[$userUuid]);
    }
}
