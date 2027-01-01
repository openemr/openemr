<?php

/**
 * Keeps a token request from saving tokens after the user's tokens were all revoked.
 *
 * Every revocation of all of a user's tokens raises users.user_token_version, and a token
 * is saved only while the version its request captured is still the stored one.
 *
 * Patient users carry no row in the users table, so they are never subject to the
 * staff user_token_version check — capture() records a "skip check" flag for them and
 * runUnlessRevoked() proceeds straight to saving.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 MR. Cyber Pulse
 * @author    Harsh Saini (mrcyberharsh)
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\Repositories;

use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;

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
     * Flag keyed by user UUID: true when the captured user is a patient and the
     * user_token_version check should be skipped entirely.
     *
     * @var array<string, bool>
     */
    private static array $skipUserCheck = [];

    /**
     * Capture the current user_token_version for a user before any token
     * save operation. Call this once per request after authenticating the
     * user but before issuing new tokens.
     *
     * For staff users, capture() queries the users table; a missing row throws
     * OAuthServerException::invalid_grant. For patient users, no users-table
     * lookup is performed and the version check is skipped entirely.
     *
     * When $version is supplied (already read earlier, e.g. from the OAuth
     * session), it is used directly instead of re-reading from the database.
     *
     * @param string|null $userUuid      The user's UUID string (as stored in users.uuid or patient_data.uuid),
     *                                   or null to skip capture
     * @param string      $identityType  'staff' or 'patient'; determines whether the
     *                                   users table is consulted
     * @param int|null    $version       Pre-read user_token_version, or null to read from the database
     * @throws OAuthServerException invalid_grant when identityType is 'staff' and no users row exists
     * @throws \LogicException when no capture exists for this user
     */
    public static function capture(?string $userUuid, string $identityType = 'staff', ?int $version = null): void
    {
        if ($userUuid === null || $userUuid === '') {
            return;
        }
        if (isset(self::$capturedVersions[$userUuid])) {
            return;
        }

        if ($identityType === 'patient') {
            // Patient: no staff/users table check, no version check later.
            self::$capturedVersions[$userUuid] = 0;
            self::$skipUserCheck[$userUuid] = true;
            return;
        }

        // Staff: must have a users row.
        if ($version !== null) {
            // Version was read earlier (e.g. from the OAuth session); use it directly.
            self::$capturedVersions[$userUuid] = $version;
        } else {
            $row = QueryUtils::querySingleRow(
                'SELECT user_token_version FROM users WHERE uuid = ?',
                [UuidRegistry::uuidToBytes($userUuid)],
                false
            );
            if (!is_array($row)) {
                throw OAuthServerException::invalidGrant("The user's tokens were revoked during this request");
            }
            $version = ClientTokenVersionGuard::fromColumn($row['user_token_version'] ?? 0);
            if ($version === null) {
                throw OAuthServerException::invalidGrant("The user's tokens were revoked during this request");
            }
            self::$capturedVersions[$userUuid] = $version;
        }
        self::$skipUserCheck[$userUuid] = false;
    }

    /**
     * Run $saveTokens only if the user's token version has not changed since
     * capture(). For patients the check is skipped entirely.
     *
     * Throws OAuthServerException::invalidGrant if the staff user's tokens were
     * revoked (version bumped) in between, or if the staff user row is gone.
     * Throws LogicException when capture() was never called for this user —
     * never save a token without a version check.
     *
     * @param string|null $userUuid The user's UUID string, or null to skip check
     * @param callable(): mixed $saveTokens Token persistence logic
     * @return mixed
     * @throws OAuthServerException invalid_grant when staff user tokens were revoked
     * @throws \LogicException when no capture exists for this user
     */
    public static function runUnlessRevoked(?string $userUuid, callable $saveTokens): mixed
    {
        if ($userUuid === null || $userUuid === '') {
            return $saveTokens();
        }
        if (!isset(self::$capturedVersions[$userUuid])) {
            throw new \LogicException(
                "UserTokenVersionGuard: no capture for uuid '$userUuid'; call capture() first"
            );
        }

        // Patient: capture happened, but skip the version check entirely.
        if (self::$skipUserCheck[$userUuid] ?? false) {
            return $saveTokens();
        }

        $capturedVersion = self::$capturedVersions[$userUuid];
        return QueryUtils::inOuterTransaction(static function () use ($userUuid, $capturedVersion, $saveTokens): mixed {
            $row = QueryUtils::querySingleRow(
                'SELECT user_token_version FROM users WHERE uuid = ? LOCK IN SHARE MODE',
                [UuidRegistry::uuidToBytes($userUuid)],
                false
            );
            if (!is_array($row) || ClientTokenVersionGuard::fromColumn($row['user_token_version'] ?? null) !== $capturedVersion) {
                throw OAuthServerException::invalidGrant("The user's tokens were revoked during this request");
            }
            return $saveTokens();
        });
    }

    /**
     * Clear the captured version for a user (test helper).
     */
    public static function clearCapture(string $userUuid): void
    {
        unset(self::$capturedVersions[$userUuid]);
        unset(self::$skipUserCheck[$userUuid]);
    }
}
