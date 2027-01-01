<?php

/**
 * Authorization Server Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2020 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\Repositories;

use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\RefreshTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Database\QueryUtils;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

class RefreshTokenRepository implements RefreshTokenRepositoryInterface
{
    use LoggerAwareTrait;

    /**
     * @var bool
     */
    private $issueNewRefreshToken;

    /**
     * @param bool $issueNewRefreshToken Whether a new refresh token should be issued when called.
     */
    public function __construct($issueNewRefreshToken = true)
    {
        $this->issueNewRefreshToken = $issueNewRefreshToken === true;
    }

    public function persistNewRefreshToken(RefreshTokenEntityInterface $refreshTokenEntity)
    {
        $token = $this->getTokenByToken($refreshTokenEntity->getIdentifier());
        if (!empty($token)) {
            throw UniqueTokenIdentifierConstraintViolationException::create();
        }

        $exp_date = $refreshTokenEntity->getExpiryDateTime()->format('Y-m-d H:i:s');
        $user_id = $refreshTokenEntity->getAccessToken()->getUserIdentifier();
        $unique_id = $refreshTokenEntity->getIdentifier();
        $client = $refreshTokenEntity->getAccessToken()->getClient();
        $client_id = $client->getIdentifier();

        // TODO: Do we need to throw the UniqueTokenIdentifierConstraintViolationException?? if our token is already used?
        $sql = " INSERT INTO api_refresh_token SET";
        $sql .= " `user_id` = ?,";
        $sql .= " `token` = ?,";
        $sql .= " `expiry` = ?, `client_id` = ? ";
        $binds = [$user_id, $unique_id, $exp_date, $client_id];
        ClientTokenVersionGuard::runUnlessRevoked($client, static function () use ($sql, $binds, $user_id): void {
            UserTokenVersionGuard::runUnlessRevoked(is_string($user_id) ? $user_id : (string) $user_id, static function () use ($sql, $binds): void {
                QueryUtils::sqlStatementThrowException($sql, $binds, true);
            });
        });
    }

    public function revokeRefreshToken($tokenId)
    {
        // Some logic to revoke the refresh token in a database
        $this->logger()->debug(self::class . "->revokeRefreshToken() attempting to revoke refresh token ", ['tokenId' => $tokenId]);
        $sql = 'UPDATE api_refresh_token SET revoked = 1 WHERE id = ?';
        QueryUtils::sqlStatementThrowException($sql, [$this->findRowId($tokenId)], true);
    }

    /**
     * Locks a refresh token's row until the caller's transaction ends. Until then a revocation of
     * the token waits, whether it is for this token, its user or its client.
     *
     * @return bool false when the token is revoked or has no row
     */
    public function lockUnrevoked(string $tokenId): bool
    {
        if (!QueryUtils::isInTransaction()) {
            throw new \LogicException('Locking a refresh token needs an open transaction');
        }
        $row = QueryUtils::querySingleRow(
            'SELECT id FROM api_refresh_token WHERE id = ? AND revoked = 0 FOR UPDATE',
            [$this->findRowId($tokenId)],
            false
        );
        return is_array($row) && $row !== [];
    }

    /**
     * Finds the primary key to lock a token's row by. Locking by token value makes MariaDB also
     * lock the gap before it in the token index, where another request may be saving a token, so
     * unrelated requests could deadlock.
     */
    private function findRowId(string $tokenId): ?int
    {
        $row = QueryUtils::querySingleRow('SELECT id FROM api_refresh_token WHERE token = ?', [$tokenId], false);
        $id = is_array($row) ? ($row['id'] ?? null) : null;
        return is_numeric($id) ? (int) $id : null;
    }

    public function isRefreshTokenRevoked($tokenId)
    {
        $sql = " SELECT * FROM api_refresh_token WHERE token = ? AND revoked = 1 ";
        $resource = QueryUtils::sqlStatementThrowException($sql, [$tokenId], true);
        $result = QueryUtils::fetchArrayFromResultSet($resource);
        return !empty($result); // if the result set is not empty then its been revoked, otherwise its a good token
    }

    /**
     * Returns a RefreshToken if the repository's issueNewRefreshToken property is set to true.  Certain scopes like
     * offline_access determines whether a refresh token is issued to the requesting client.  If the scope is not
     * authorized we do not issue a refresh token for the app to have offline access.
     *
     * @return RefreshTokenEntityInterface|RefreshTokenEntity|null
     */
    public function getNewRefreshToken()
    {
        $token = null;
        if ($this->issueNewRefreshToken) {
            $token = new RefreshTokenEntity();
        }
        $this->logger()->debug(self::class . "->getNewRefreshToken() returning new refresh token", ['issueNewRefreshToken' => $this->issueNewRefreshToken]);
        return $token;
    }

    public function getActiveTokensForUser($clientId, $userUuid)
    {
        // note user_id is the STRING representation of the uuid, not the binary representation
        $sql = "SELECT * FROM api_refresh_token WHERE user_id = ? AND client_id = ? AND expiry > NOW() AND revoked = 0 ";
        return QueryUtils::fetchRecords($sql, [$userUuid, $clientId]);
    }

    public function getTokenById($id)
    {
        $sql = " SELECT * FROM api_refresh_token WHERE id = ?";
        $resource = QueryUtils::sqlStatementThrowException($sql, [$id], true);
        $result = QueryUtils::fetchArrayFromResultSet($resource);
        return $result ?? null; // if the result set is not empty then its been revoked, otherwise its a good token
    }

    public function getTokenByToken($token)
    {
        $sql = " SELECT * FROM api_refresh_token WHERE token = ?";
        $resource = QueryUtils::sqlStatementThrowException($sql, [$token], true);
        $result = QueryUtils::fetchArrayFromResultSet($resource);
        return $result ?? null; // if the result set is not empty then its been revoked, otherwise its a good token
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
