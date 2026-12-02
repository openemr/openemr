<?php

/**
 * JWTRepository.php
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\Repositories;

use OpenEMR\Common\Database\QueryUtils;

class JWTRepository
{
    /**
     * Longest jti jwt_grant_history stores (its column is VARCHAR(512)).
     * Longer values must be refused, not stored: MySQL outside strict mode
     * truncates them, and two jtis sharing their first 512 characters would
     * then collide as a false replay.
     */
    public const MAX_JTI_LENGTH = 512;

    /**
     * How long a replay record outlives its jti_exp before purgeExpired()
     * may delete it. Validators accept a token for a short clock-drift
     * leeway after exp, and the record must still exist then or the token
     * could be replayed; this is far longer than any leeway in use.
     */
    public const PURGE_GRACE_SECONDS = 3600;

    /**
     * Retrieves one client's jwt grant history for a jti, limited to records not yet expired at $expiration
     * when one is given. The lookup is scoped to the client because a client chooses its own JTIs: unscoped,
     * one client could block another client's tokens, or an OIDC sign-in (keyed by issuer URL).
     *
     * @param string $clientId oauth_clients.client_id, or the issuer URL for an OIDC ID token.
     * @param string $jti The JWT id, or the OIDC validator's replay key.
     * @param int|null $expiration Unix timestamp (seconds since epoch) below which records are considered expired.
     * @return list<array<mixed>>
     */
    public function getClientJwtGrantHistory(string $clientId, string $jti, ?int $expiration = null): array
    {
        $sql = 'SELECT * FROM jwt_grant_history WHERE client_id = ? AND jti_sha256 = UNHEX(SHA2(?, 256))';
        $params = [$clientId, $jti];
        if ($expiration !== null) {
            // jti_exp is a TIMESTAMP column, $expiration is a Unix timestamp.
            // Without FROM_UNIXTIME() MySQL coerces the TIMESTAMP to its
            // YYYYMMDDhhmmss numeric form and the comparison is effectively
            // always-true — expired rows leak through and the table never
            // ages out of the replay window.
            //
            // The IS NULL branch catches legacy rows inserted before the
            // validator hardening landed (where a token without `exp` could
            // store NULL). Without it, `NULL > x` is `NULL` (not true) and
            // the row escapes the lookup, letting the same JTI be replayed
            // indefinitely. Treating NULL as "never expires, always in the
            // replay window" is fail-closed.
            $sql .= ' AND (jti_exp IS NULL OR jti_exp > FROM_UNIXTIME(?))';
            $params[] = $expiration;
        }
        $records = QueryUtils::fetchRecords($sql, $params, true);
        return $records;
    }

    /**
     * Records the JTI a client used to request a grant, so the JWT cannot be
     * replayed. `INSERT IGNORE` against the unique key on (client_id, jti)
     * makes concurrent presentations converge on one row. Other database
     * errors still throw, so an outage is not misread as a replay.
     *
     * @param string $jti        The JWT id used to request the grant
     * @param string $clientId   The client that requested the grant
     * @param int    $expiration Unix timestamp when the jti expires
     * @return bool true if this call inserted the row; false if the client
     *              already recorded this jti (a replay) or it is too long.
     */
    public function saveJwtHistory(string $jti, string $clientId, int $expiration): bool
    {
        if (strlen($jti) > self::MAX_JTI_LENGTH) {
            // Fail closed: the caller rejects the token as it would a replay.
            return false;
        }
        $sql = 'INSERT IGNORE INTO jwt_grant_history (jti, client_id, `jti_exp`, `creation_date`) VALUES(?, ?, FROM_UNIXTIME(?), NOW())';
        QueryUtils::sqlStatementThrowException($sql, [$jti, $clientId, $expiration], true);
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * Remove rows whose jti_exp passed more than PURGE_GRACE_SECONDS ago, so
     * the table does not grow without bound as clients authenticate. The
     * JWT_Grant_History_Purge background service runs it hourly.
     */
    public function purgeExpired(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM jwt_grant_history WHERE jti_exp IS NOT NULL AND jti_exp < NOW() - INTERVAL ? SECOND',
            [self::PURGE_GRACE_SECONDS],
        );
    }

    /**
     * The JWT_Grant_History_Purge background_services row names this method.
     * The runner calls it with no arguments.
     */
    public static function runBackgroundService(): void
    {
        (new self())->purgeExpired();
    }
}
