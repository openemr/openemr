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
     * Retrieves one client's jwt grant history for a jti. If the expiration is null it returns all of that
     * client's records for the jti. If an expiration is provided it returns only records that have not expired
     * by then.
     *
     * The lookup is scoped to the client because JTIs are only unique per client: a client chooses its own JTIs,
     * so an unscoped lookup would let one client record JTIs that block another client's tokens, or an OIDC
     * sign-in (whose replay keys are recorded under the issuer URL).
     *
     * @param string $clientId oauth_clients.client_id, or the issuer URL for an OIDC ID token.
     * @param string $jti The JWT id, or the OIDC validator's replay key.
     * @param int|null $expiration Unix timestamp (seconds since epoch) below which records are considered expired.
     * @return list<array<mixed>>
     */
    public function getClientJwtGrantHistory(string $clientId, string $jti, ?int $expiration = null): array
    {
        $sql = "SELECT * FROM jwt_grant_history WHERE client_id = ? AND jti_sha256 = UNHEX(SHA2(?, 256))";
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
            $sql .= " AND (jti_exp IS NULL OR jti_exp > FROM_UNIXTIME(?))";
            $params[] = $expiration;
        }
        $records = QueryUtils::fetchRecords($sql, $params, true);
        return $records;
    }

    /**
     * Saves off a historical record of the JWT unique id that was used for
     * requesting a grant access token. By saving off the client's requesting
     * JTI and the date the JWT is valid for we can avoid replay attacks.
     *
     * Uses `INSERT IGNORE` against the table's unique key on
     * (client_id, jti) so concurrent presentations of the same JWT
     * race-safely converge on a single row. Returns true when this call
     * inserted the row, false when the unique constraint blocked it (i.e.
     * the same client already recorded this jti — the canonical
     * "race victim" / replay signal). Other errors
     * (connection lost, permissions, etc.) still throw so infrastructure
     * problems aren't silently misread as replays.
     *
     * @param $jti        string   The unique JWT token id that was used for
     *                             requesting a grant access token
     * @param $client_id  string   The client id that the jwt was requested from
     * @param $expiration int|null Unix timestamp (seconds since epoch) of when
     *                             the jti should expire.
     * @return bool true if the row was inserted, false if a duplicate-key
     *              skip occurred (caller treats this as replay detected).
     */
    public function saveJwtHistory($jti, $client_id, $expiration): bool
    {
        if (!is_string($jti) || strlen($jti) > self::MAX_JTI_LENGTH) {
            // Fail closed: the caller rejects the token as it would a replay.
            return false;
        }
        $sql = 'INSERT IGNORE INTO jwt_grant_history (jti, client_id, `jti_exp`, `creation_date`) VALUES(?, ?, FROM_UNIXTIME(?), NOW())';
        QueryUtils::sqlStatementThrowException($sql, [$jti, $client_id, $expiration], true);
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * Remove rows whose jti_exp passed more than PURGE_GRACE_SECONDS ago.
     * Intended to be called periodically (cron or on-demand) to keep the
     * table from growing unbounded as users authenticate over time.
     */
    public function purgeExpired(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM jwt_grant_history WHERE jti_exp IS NOT NULL AND jti_exp < NOW() - INTERVAL ? SECOND',
            [self::PURGE_GRACE_SECONDS],
        );
    }
}
