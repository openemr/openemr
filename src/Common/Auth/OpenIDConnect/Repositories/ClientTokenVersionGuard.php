<?php

/**
 * Keeps a token request from saving tokens after the client's tokens were all revoked.
 *
 * Every revocation of all of a client's tokens raises oauth_clients.token_version, and a token
 * is saved only while the version its request started from is still the stored one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect\Repositories;

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Database\QueryUtils;

final class ClientTokenVersionGuard
{
    /**
     * Saves tokens in a transaction that holds a shared lock on the client's row, so a revocation
     * either commits first and is seen here, or waits and revokes the new tokens too. Token
     * requests don't block each other. Calls may nest, and join the outermost transaction.
     *
     * @template T
     * @param callable(): T $saveTokens Keep slow work out of it: the lock is held throughout.
     * @return T
     * @throws OAuthServerException invalid_grant, with nothing saved, when the tokens were revoked or the client removed
     */
    public static function runUnlessRevoked(ClientEntityInterface $client, callable $saveTokens): mixed
    {
        $version = $client instanceof ClientEntity ? $client->getTokenVersion() : null;
        if ($version === null) {
            throw new \LogicException('Tokens can only be saved for a client read from the database');
        }
        $clientId = $client->getIdentifier();
        return QueryUtils::inOuterTransaction(static function () use ($clientId, $version, $saveTokens): mixed {
            // MariaDB has no FOR SHARE.
            $row = QueryUtils::querySingleRow(
                'SELECT token_version FROM oauth_clients WHERE client_id = ? LOCK IN SHARE MODE',
                [$clientId],
                false
            );
            if (!is_array($row) || self::fromColumn($row['token_version'] ?? null) !== $version) {
                throw OAuthServerException::invalidGrant("The client's tokens were revoked during this request");
            }
            return $saveTokens();
        });
    }

    /**
     * Raises the client's version and revokes all its access and refresh tokens. Call it inside
     * the transaction that makes the change the revocation is for.
     */
    public static function revokeAll(string $clientId): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE oauth_clients SET token_version = token_version + 1 WHERE client_id = ?',
            [$clientId]
        );
        // For a client that holds most of the tokens, the database would rather scan the whole table.
        // That locks every client's rows, and can deadlock with another client's refresh. AuthUtils
        // forces indexes for the same reason when it revokes a user's tokens.
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE api_refresh_token FORCE INDEX (api_refresh_token_usr_client_idx)
            SET revoked = 1
            WHERE client_id = ? AND revoked = 0
            SQL,
            [$clientId]
        );
        QueryUtils::sqlStatementThrowException(
            <<<'SQL'
            UPDATE api_token FORCE INDEX (api_token_usr_client_idx)
            SET revoked = 1
            WHERE client_id = ? AND revoked = 0
            SQL,
            [$clientId]
        );
    }

    /**
     * Drivers may return an integer column as a numeric string.
     */
    public static function fromColumn(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
