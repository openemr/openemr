<?php

/**
 * Custom Password Grant
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2020 Brady Miller <brady.g.miller@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\Grant;

use DateInterval;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\PasswordGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class CustomPasswordGrant extends PasswordGrant
{
    use ClientGrantTypeGuardTrait;
    use ClientTokenVersionTrait;

    private readonly LoggerInterface $logger;

    /**
     * Set to true after validateUser() has run successfully outside the
     * transaction, so the parent grant's re-call of validateUser() inside
     * the transaction reuses the already-validated user instead of
     * re-running credential (and TOTP) checks.
     *
     * @var bool
     */
    private $userAlreadyValidated = false;

    /**
     * The user entity returned by the first validateUser() call, reused
     * by the parent grant's re-call inside the transaction.
     *
     * @var UserEntityInterface|null
     */
    private $validatedUser;

    /**
     * Memoized validateClient() result, keyed by spl_object_id($request).
     * The parent grant re-calls validateClient() inside the transaction;
     * caching prevents a redundant DB query that could read a stale
     * token version if the client is revoked between the two calls.
     *
     * @var array<int, ClientEntity>
     */
    private array $validateClientMemo = [];

    public function __construct(
        private readonly SessionInterface $session,
        UserRepositoryInterface $userRepository,
        RefreshTokenRepositoryInterface $refreshTokenRepository,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        parent::__construct($userRepository, $refreshTokenRepository);
    }

    /**
     * @throws OAuthServerException
     *
     * @return UserEntityInterface
     */
    protected function validateUser(ServerRequestInterface $request, ClientEntityInterface $client)
    {
        $username = $this->getRequestParameter('username', $request);

        if (\is_null($username)) {
            throw OAuthServerException::invalidRequest('username');
        }

        $password = $this->getRequestParameter('password', $request);

        if (\is_null($password)) {
            throw OAuthServerException::invalidRequest('password');
        }

        $userrole = $this->getRequestParameter('user_role', $request);

        if (\is_null($userrole)) {
            throw OAuthServerException::invalidRequest('user_role');
        }

        $email = $this->getRequestParameter('email', $request);

        if (\is_null($email) && ($userrole == 'patient')) {
            throw OAuthServerException::invalidRequest('email');
        }

        // Reuse the already-validated user when the parent grant re-calls
        // validateUser() inside the transaction. This prevents double
        // credential checks (and double TOTP code consumption).
        if ($this->userAlreadyValidated && $this->validatedUser !== null) {
            return $this->validatedUser;
        }

        $identifier = $this->getIdentifier();

        // Capture the user's token version before password verification,
        // so any revocation during this request invalidates token issuance.
        // Staff users are looked up in the users table; patient users in the
        // patient_data table. No UUID means no token — do not backfill.
        $isPatient = ($userrole === 'patient');

        if ($isPatient) {
            // Patient: resolve via patient_access_onsite.portal_login_username,
            // then patient_data.pid → patient_data.uuid. patient_data has no
            // username column.
            $uuidRow = QueryUtils::querySingleRow(
                'SELECT pd.pid, pd.uuid FROM patient_access_onsite pao
                 JOIN patient_data pd ON pao.pid = pd.pid
                 WHERE BINARY pao.portal_login_username = ?',
                [$username],
                false
            );
        } else {
            $uuidRow = QueryUtils::querySingleRow(
                'SELECT id, uuid FROM users WHERE BINARY username = ?',
                [$username],
                false
            );
        }
        if (is_array($uuidRow)) {
            $uuid = $uuidRow['uuid'] ?? null;
            if ($uuid === null || $uuid === '') {
                // UUID is NULL - create it before capture
                $id = $uuidRow['id'] ?? $uuidRow['pid'] ?? null;
                if ($id !== null && (is_int($id) || is_string($id))) {
                    $table = $isPatient ? 'patient_data' : 'users';
                    $idColumn = $isPatient ? 'pid' : 'id';
                    UuidRegistry::createMissingUuidForRow($table, $idColumn, $id);
                    $uuidRow = QueryUtils::querySingleRow(
                        'SELECT uuid FROM ' . $table . ' WHERE BINARY username = ?',
                        [$username],
                        false
                    );
                    $uuid = $uuidRow['uuid'] ?? null;
                }
            }
            if ($uuid !== null && $uuid !== '') {
                $userUuid = UuidRegistry::uuidToString($uuid);
                UserTokenVersionGuard::capture($userUuid, $isPatient ? 'patient' : 'staff');
            }
            // If no row or uuid still NULL after creation, fall through -
            // password check below will handle it.
        }

        $user = $this->userRepository->getCustomUserEntityByUserCredentials(
            $userrole,
            $username,
            $password,
            $email,
            $identifier,
            $client,
        );

        if ($user instanceof UserEntityInterface === false) {
            $this->getEmitter()->emit(new RequestEvent(RequestEvent::USER_AUTHENTICATION_FAILED, $request));
            // Inverted guard: the branch body dereferences $client, so it
            // must run when $client IS a real ClientEntity, not when
            // empty. Fall back to "undefined" otherwise.
            $clientVars = "undefined";
            if ($client instanceof ClientEntity) {
                $clientVars = ['id' => $client->getIdentifier(), 'name' => $client->getName(), 'redirectUri' => $client->getRedirectUri()];
            }

            $this->logger->debug(
                "CustomPasswordGrant->validateUser() Failed to find user for request",
                ['userrole' => $userrole, 'username' => $username, 'email' => $email, 'identifier' => $identifier,
                'client' => $clientVars]
            );
            throw OAuthServerException::invalidGrant('Failed Authentication');
        }

        $this->session->set('pass_user_id', $user->getIdentifier());
        $this->session->set('pass_username', $username);
        $this->session->set('pass_user_role', $userrole);
        $this->session->set('pass_user_email', $email);

        // Mark as validated so the parent grant's re-call inside the
        // transaction reuses this user instead of re-checking credentials.
        $this->userAlreadyValidated = true;
        $this->validatedUser = $user;

        return $user;
    }

    protected function validateClient(ServerRequestInterface $request)
    {
        $requestKey = spl_object_id($request);
        if (isset($this->validateClientMemo[$requestKey])) {
            return $this->validateClientMemo[$requestKey];
        }

        $tokenVersion = $this->readTokenVersion($request);
        $client = parent::validateClient($request);
        if (!($client instanceof ClientEntity)) {
            // $client may be false / null / a non-ClientEntity, so
            // don't dereference it here. Log the client_id from the
            // request if we can get it.
            $this->logger->error(
                "Client returned was not a valid ClientEntity",
                ['client' => $this->getRequestParameter('client_id', $request, null)]
            );
            throw OAuthServerException::invalidClient($request);
        }
        $client->setTokenVersion($tokenVersion);

        if (!$client->isEnabled()) {
            $this->logger->error("Client {client} returned was not enabled", ['client' => $client->getIdentifier()]);
            throw OAuthServerException::invalidClient($request);
        }
        $this->assertClientMayUseGrant($client, $this->getIdentifier(), $this->logger);
        $this->validateClientMemo[$requestKey] = $client;
        return $client;
    }

    /**
     * Save the access token and refresh token in a single grant-level transaction,
     * so if the refresh guard fails the access token rolls back too. Lock order:
     * client first, then user (each repository nests ClientTokenVersionGuard outside
     * UserTokenVersionGuard, so the client row lock is taken before the user row lock).
     * The refresh grant's own transaction is left untouched.
     *
     * Client and user validation run OUTSIDE the transaction so that failed
     * authentication (lockout counter increments in confirmPassword) commits
     * independently of token persistence. A wrong password commits its counters
     * and throws; only a correct password proceeds to the token-saving transaction.
     */
    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL
    ): ResponseTypeInterface {
        // Validate client and user outside the transaction so failed-authentication
        // side effects (lockout counters) commit independently of token saves.
        $client = $this->validateClient($request);
        $this->validateUser($request, $client);

        return QueryUtils::inOuterTransaction(function () use ($request, $responseType, $accessTokenTTL): ResponseTypeInterface {
            return parent::respondToAccessTokenRequest($request, $responseType, $accessTokenTTL);
        });
    }
}
