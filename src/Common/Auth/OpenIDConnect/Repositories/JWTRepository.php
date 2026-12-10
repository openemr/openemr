<?php

/**
 * Records the JWT ids (jti) clients present, so each one is accepted once.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2021 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\Repositories;

use OpenEMR\BC\Deprecation;
use OpenEMR\Common\Database\QueryUtils;

class JWTRepository
{
    /**
     * Longest jti, in bytes, that jwt_grant_history stores (its column is
     * VARCHAR(512)). A longer jti is refused rather than truncated, because
     * two jtis that share their first 512 characters would then collide.
     */
    public const MAX_JTI_LENGTH = 512;

    /**
     * How long a record outlives its jti_exp before purgeExpired() deletes it.
     * Validators accept a token for a short clock-drift leeway after exp, and
     * the record must still exist then; this is far longer than any leeway.
     */
    public const PURGE_GRACE_SECONDS = 3600;

    /**
     * Retrieves the jwt grant history for a given jti and expiration.  If the expiration is null it returns all records
     * for that jti.  If an expiration is provided it will return only jti records that are have not expired within the given time frame.
     * @deprecated since 8.7.0; it is not scoped to a client. Scheduled for removal no earlier than 8.8.0.
     *             Use getClientJwtGrantHistory().
     * @param $jti string
     * @param int|null $expiration timestamp in milliseconds of when the jti should expire
     */
    public function getJwtGrantHistoryForJTI($jti, $expiration = null): array
    {
        Deprecation::emit('JWTRepository::getJwtGrantHistoryForJTI() is deprecated; use getClientJwtGrantHistory().');
        $sql = "select * FROM jwt_grant_history WHERE jti = ?";
        $params = [$jti];
        if (!empty($expiration)) {
            $sql .= " AND jti_exp > ?";
            $params[] = $expiration;
        }
        $records = QueryUtils::fetchRecords($sql, $params, true);
        return $records;
    }

    /**
     * One client's records of a jti. With $now, only the records still in
     * force at that Unix time: a NULL jti_exp never expires.
     *
     * @return list<array<mixed>>
     */
    public function getClientJwtGrantHistory(string $clientId, string $jti, ?int $now = null): array
    {
        $sql = 'SELECT * FROM jwt_grant_history WHERE client_id = ? AND jti_sha256 = UNHEX(SHA2(?, 256))';
        $params = [$clientId, $jti];
        if ($now !== null) {
            // jti_exp is a TIMESTAMP. Compared with a bare integer, MySQL
            // reads it as the number YYYYMMDDhhmmss, which is larger than
            // any Unix time, so FROM_UNIXTIME() is needed.
            $sql .= ' AND (jti_exp IS NULL OR jti_exp > FROM_UNIXTIME(?))';
            $params[] = $now;
        }
        return QueryUtils::fetchRecords($sql, $params, true);
    }

    /**
     * Records that a client used a jti. The unique key on (client_id,
     * jti_sha256) makes concurrent requests with the same jti agree on one
     * row, so exactly one of them gets true.
     *
     * @param ?int $expiration Unix time the token expires; null keeps the record in force until deleted
     * @return bool false when the client already recorded this jti, or the jti is longer than MAX_JTI_LENGTH
     */
    public function saveJwtHistory(string $jti, string $clientId, ?int $expiration): bool
    {
        if (strlen($jti) > self::MAX_JTI_LENGTH) {
            return false;
        }
        // IGNORE turns a duplicate key into "no row inserted." It would also
        // let an over-long value be truncated: the check above rules that out
        // for jti, and client_id comes from oauth_clients, a column as wide.
        QueryUtils::sqlStatementThrowException(
            'INSERT IGNORE INTO jwt_grant_history (jti, client_id, jti_exp, creation_date) VALUES (?, ?, FROM_UNIXTIME(?), NOW())',
            [$jti, $clientId, $expiration],
            true,
        );
        return QueryUtils::affectedRows() === 1;
    }

    /**
     * Deletes records whose jti_exp passed more than PURGE_GRACE_SECONDS ago.
     * The JWT_Grant_History_Purge background service runs it hourly.
     */
    public function purgeExpired(): void
    {
        QueryUtils::sqlStatementThrowException(
            'DELETE FROM jwt_grant_history WHERE jti_exp < NOW() - INTERVAL ? SECOND',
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
