<?php

/**
 * Authorization Server Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Auth\OpenIDConnect\Repositories;

use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\ClientConnectionSettings;
use OpenEMR\Common\Auth\OpenIDConnect\ClientGrantTypePolicy;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeySet;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JWKValidatorException;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\HttpUtils;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

class ClientRepository implements ClientRepositoryInterface
{
    use LoggerAwareTrait;

    private CryptoInterface $cryptoGen;

    public function __construct(private readonly ?CacheInterface $jwksCache = null)
    {
        $this->cryptoGen = ServiceContainer::getCrypto();
    }

    public function getCryptoGen(): CryptoInterface
    {
        return $this->cryptoGen;
    }

    public function setCryptoGen(CryptoInterface $cryptoGen): ClientRepository
    {
        $this->cryptoGen = $cryptoGen;
        return $this;
    }

    // TODO: @adunsulag this function needs to be updated to remove usage of superglobals
    public function insertNewClient($clientId, $info, $site): bool
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $user = $session->get('authUserID'); // future use for provider client.
        $is_confidential_client = empty($info['client_secret']) ? 0 : 1;
        $skip_ehr_launch_authorization_flow = ($info['skip_ehr_launch_authorization_flow'] ?? false) == true ? 1 : 0;

        $contacts = $info['contacts'];
        $redirects = $info['redirect_uris'];
        if (is_array($redirects)) {
            // need to combine our redirects if we are an array... this is due to the legacy implementation of this data
            $redirects = implode("|", $redirects);
        }
        $logout_redirect_uris = $info['post_logout_redirect_uris'] ?? null;
        $info['client_secret'] ??= null; // just to be sure empty is null;
        // set our list of default scopes for the registration if our scope is empty
        // This is how a client can set if they support SMART apps and other stuff by passing in the 'launch'
        // scope to the dynamic client registration.
        // per RFC 7591 @see https://tools.ietf.org/html/rfc7591#section-2
        // TODO: adunsulag do we need to reject the registration if there are certain scopes here we do not support
        // TODO: adunsulag should we check these scopes against our '$this->supportedScopes'?
        $info['scope'] ??= 'openid email phone address api:oemr api:fhir api:port';

        $scopes = explode(" ", $info['scope']);
        $scopeRepo = new ScopeRepository();

        if (
            $scopeRepo->hasScopesThatRequireManualApproval(
                $is_confidential_client === 1,
                $scopes,
                OEGlobalsBag::getInstance()->get('oauth_app_manual_approval') ?? '0'
            )
        ) {
            $is_client_enabled = 0; // disabled
        } else {
            $is_client_enabled = 1; // enabled
        }

        // encrypt the client secret
        if (!empty($info['client_secret'])) {
            $cryptoGen = $this->getCryptoGen();
            $info['client_secret'] = $cryptoGen->encryptForDatabase(is_string($info['client_secret']) ? $info['client_secret'] : null);
        }

        // TODO: @adunsulag why do we skip over request_uris when we have it in the outer function?
        $sql = "INSERT INTO `oauth_clients` (`client_id`, `client_role`, `client_name`, `client_secret`, `registration_token`, `registration_uri_path`, `register_date`, `revoke_date`, `contacts`, `redirect_uri`, `grant_types`, `scope`, `user_id`, `site_id`, `is_confidential`, `logout_redirect_uris`, `jwks_uri`, `jwks`, `initiate_login_uri`, `endorsements`, `policy_uri`, `tos_uri`, `is_enabled`, `skip_ehr_launch_authorization_flow`, `dsi_type`) VALUES (?, ?, ?, ?, ?, ?, NOW(), NULL, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)";
        $i_vals = [
            $clientId,
            $info['client_role'],
            $info['client_name'],
            $info['client_secret'],
            $info['registration_access_token'],
            $info['registration_client_uri_path'],
            $contacts,
            $redirects,
            $info['grant_types'] ?? 'authorization_code',
            $info['scope'],
            $user,
            $site,
            $is_confidential_client,
            $logout_redirect_uris,
            ($info['jwks_uri'] ?? null),
            ($info['jwks'] ?? null),
            ($info['initiate_login_uri'] ?? null),
            ($info['endorsements'] ?? null),
            ($info['policy_uri'] ?? null),
            ($info['tos_uri'] ?? null),
            $is_client_enabled,
            $skip_ehr_launch_authorization_flow,
            $info['dsi_type'] ?? 0
        ];

        $result = QueryUtils::sqlInsert($sql, $i_vals);
        return $result !== false;
    }

    public function generateClientId(): string
    {
        return HttpUtils::base64url_encode(random_bytes(32));
    }

    public function generateClientSecret(): string
    {
        return HttpUtils::base64url_encode(random_bytes(64));
    }

    /**
     * The client's `oauth_clients` row as stored, without hydrating a ClientEntity.
     *
     * @return array<mixed>|null null when no client has this id
     */
    public function getRawClientRow(string $clientId): ?array
    {
        $row = QueryUtils::querySingleRow('SELECT * FROM `oauth_clients` WHERE `client_id` = ?', [$clientId]);
        if ($row === false || $row === []) {
            return null;
        }
        return $row;
    }

    /**
     * @return ClientEntity[]
     */
    public function listClientEntities(): array
    {
        $clients = sqlStatementNoLog("Select * From oauth_clients ORDER BY is_enabled DESC, register_date DESC");
        $list = [];
        if (!empty($clients)) {
            while ($client = $clients->FetchRow()) {
                $list[] = $this->hydrateClientEntityFromArray($client);
            }
        }
        return $list;
    }

    public function getClientEntity($clientIdentifier): ClientEntity|false
    {
        $clients = sqlQueryNoLog("Select * From oauth_clients Where client_id=?", [$clientIdentifier]);

        // Check if client is registered
        if ($clients === false) {
            $this->logger()->error(
                "ClientRepository->getClientEntity() no client found for identifier ",
                ["client" => $clientIdentifier]
            );
            return false;
        }

        $this->logger()->debug(
            "ClientRepository->getClientEntity() client found",
            [
                "client" => [
                    "client_name" => $clients['client_name'],
                    "redirect_uri" => $clients['redirect_uri'],
                    "is_confidential" => $clients['is_confidential']
                ]
            ]
        );
        return $this->hydrateClientEntityFromArray($clients);
    }

    public function validateClient($clientIdentifier, $clientSecret, $grantType): bool
    {
        $this->logger()->debug(
            "ClientRepository->validateClient() checking client validation",
            ["client" => $clientIdentifier, "grantType" => $grantType]
        );
        // All shared-secret grants (authorization_code, password,
        // refresh_token, ...) route through the same confidential-
        // client check. Public clients pass; confidential clients
        // must present a matching client_secret. Grant paths that
        // authenticate via private_key_jwt bypass this method — see
        // CustomAuthCodeGrant::validateClient() and
        // CustomRefreshTokenGrant::validateClient().
        $grantTypeStr = is_string($grantType) ? $grantType : '';
        return $this->validateConfidentialClientSecret($clientIdentifier, $clientSecret, $grantTypeStr);
    }

    /**
     * @param mixed $clientIdentifier
     * @param mixed $clientSecret
     */
    private function validateConfidentialClientSecret($clientIdentifier, $clientSecret, string $grantType): bool
    {
        $client = sqlQueryNoLog("SELECT `client_secret`, `is_confidential` FROM `oauth_clients` WHERE `client_id` = ?", [$clientIdentifier]);

        // Check if client is registered
        if ($client === false) {
            $this->logger()->error(
                "ClientRepository->validateClient() no client found for identifier ",
                ["client" => $clientIdentifier]
            );
            return false;
        }

        // Public clients (non-confidential) do not hold a secret. Only PKCE
        // (or an equivalent verifier) protects them, which is enforced
        // elsewhere in the grant flow.
        if (empty($client['is_confidential'])) {
            return true;
        }

        // Confidential client. A missing client_secret is a failed
        // validation, not a permit-with-no-check.
        if (empty($clientSecret)) {
            $this->logger()->error(
                "ClientRepository->validateClient() Confidential client did not present client secret. Validation failed",
                ["client" => $clientIdentifier, "grantType" => $grantType]
            );
            return false;
        }

        try {
            $secret = (ServiceContainer::getCrypto())->decryptFromDatabase(is_string($client['client_secret']) ? $client['client_secret'] : null);
        } catch (CryptoGenException) {
            return false;
        }
        if (empty($secret)) {
            return false;
        }
        $secretMatches = hash_equals(is_string($clientSecret) ? $clientSecret : '', $secret);
        if (!$secretMatches) {
            $this->logger()->error(
                "ClientRepository->validateClient() Confidential client sent invalid client secret.  Validation failed",
                ["client" => $clientIdentifier, "grantType" => $grantType]
            );
        }
        return $secretMatches;
    }

    /**
     * Set a client in the database to be enabled if $isEnabled is true or disabled if $isEnabled is false.
     *
     * @return bool True if it succeeded
     * @throws \RuntimeException If there is a database error in saving.
     */
    public function saveIsEnabled(ClientEntity $client, $isEnabled): bool
    {
        // TODO: adunsulag do we want to eventually just have a save() method.. it would be very handy but not sure
        // we want any oauth2 values being overwritten.
        $isEnabledSaveValue = $isEnabled === true ? 1 : 0;
        $clientId = $client->getIdentifier();
        $params = [$isEnabledSaveValue, $clientId];
        $res = sqlStatement("UPDATE oauth_clients SET is_enabled=? WHERE client_id = ?", $params);
        if ($res === false) {
            // TODO: adunsulag is there a better exception to throw here in OpenEMR than runtime?
            throw new \RuntimeException("Failed to save oauth_clients is_enabled flag.  Check logs for sql error");
        }
        $this->forgetCachedJwks($client->getJwksUri());
        return true;
    }

    private function hydrateClientEntityFromArray($client_record): ClientEntity
    {
        // note redirect_uris in the database is actually named redirect_uri
        $pipedValues = ['contacts', 'redirect_uri', 'request_uri', 'post_logout_redirect_uris', 'grant_types', 'response_types', 'default_acr_values'];
        foreach ($pipedValues as $value) {
            if (!empty($client_record[$value])) {
                $client_record[$value] = explode('|', (string) $client_record[$value]);
            }
        }
        $client = new ClientEntity();
        $client->setIdentifier($client_record['client_id']);
        $client->setName($client_record['client_name']);
        $client->setRedirectUri($client_record['redirect_uri']);
        $client->setIsConfidential($client_record['is_confidential']);
        $client->setScopes($client_record['scope']);
        $client->setClientRole($client_record['client_role']);
        // launch uri is the same as the initiate_login_uri SMART uses launchUri
        // so we will refer to it that way.
        $client->setLaunchUri($client_record['initiate_login_uri']);
        $client->setIsEnabled($client_record['is_enabled'] == "1");
        // Both columns are NULL for a client that registered no key set.
        $client->setJwks(is_string($client_record['jwks']) ? $client_record['jwks'] : null);
        $client->setJwksUri(is_string($client_record['jwks_uri']) ? $client_record['jwks_uri'] : null);
        $client->setLogoutRedirectUris($client_record['logout_redirect_uris']);
        $client->setContacts($client_record['contacts']);
        $client->setRegistrationDate($client_record['register_date']);
        $client->setSkipEHRLaunchAuthorizationFlow($client_record['skip_ehr_launch_authorization_flow'] == "1");
        $client->setDSIType(intval($client_record['dsi_type'] ?? 0));
        $addressBookUuid = is_array($client_record) ? ($client_record['address_book_uuid'] ?? null) : null;
        $client->setAddressBookUuid(is_string($addressBookUuid) && $addressBookUuid !== '' ? UuidRegistry::uuidToString($addressBookUuid) : null);
        $grantTypes = is_array($client_record) ? ($client_record['grant_types'] ?? null) : null;
        $client->setGrantTypes(is_string($grantTypes) || is_array($grantTypes) ? $grantTypes : null);
        $tokenVersion = is_array($client_record) ? ($client_record['token_version'] ?? null) : null;
        $client->setTokenVersion(ClientTokenVersionGuard::fromColumn($tokenVersion));
        return $client;
    }

    public function generateRegistrationAccessToken(): string
    {
        return HttpUtils::base64url_encode(random_bytes(32));
    }

    public function generateRegistrationClientUriPath(): string
    {
        return HttpUtils::base64url_encode(random_bytes(16));
    }

    public function saveSkipEHRLaunchFlow(ClientEntity $client, bool $skipFlow): bool
    {
        // TODO: adunsulag do we want to eventually just have a save() method.. it would be very handy but not sure
        // we want any oauth2 values being overwritten.
        $skipFlowValue = $skipFlow ? 1 : 0;
        $clientId = $client->getIdentifier();
        $params = [$skipFlowValue, $clientId];
        $res = sqlStatement("UPDATE oauth_clients SET skip_ehr_launch_authorization_flow=? WHERE client_id = ?", $params);
        if ($res === false) {
            // TODO: adunsulag is there a better exception to throw here in OpenEMR than runtime?
            throw new \RuntimeException("Failed to save oauth_clients skip_ehr_launch_authorization_flow flag.  Check logs for sql error");
        }
        $this->forgetCachedJwks($client->getJwksUri());
        return true;
    }

    /**
     * @param list<string> $grantTypes
     */
    public function saveGrantTypes(ClientEntity $client, array $grantTypes): void
    {
        QueryUtils::sqlStatementThrowException(
            "UPDATE oauth_clients SET grant_types = ? WHERE client_id = ?",
            [implode('|', $grantTypes), $client->getIdentifier()]
        );
        $client->setGrantTypes($grantTypes);
        $this->forgetCachedJwks($client->getJwksUri());
    }

    /**
     * @param list<string> $grantTypes
     * @throws \DomainException if the client lacks the requirements for client_credentials
     */
    public function saveAdminGrantTypes(ClientEntity $client, string $version, array $grantTypes): bool
    {
        $clientId = $client->getIdentifier();
        $previous = QueryUtils::inTransaction(function () use ($clientId, $version, $grantTypes): ClientEntity|false {
            $stored = QueryUtils::fetchRecords(
                'SELECT * FROM oauth_clients WHERE client_id = ? FOR UPDATE',
                [$clientId],
                noLog: true
            )[0] ?? null;
            if ($stored === null) {
                return false;
            }
            $current = $this->hydrateClientEntityFromArray($stored);
            if (ClientGrantTypePolicy::selectionVersion($current->getGrantTypes()) !== $version) {
                return false;
            }
            if (in_array(ClientGrantTypePolicy::CLIENT_CREDENTIALS, $grantTypes, true)) {
                $scope = $stored['scope'] ?? '';
                if (
                    !$current->isConfidential()
                    || !ClientConnectionSettings::fromClient($current)->hasKeys()
                    || !is_string($scope)
                    || !ScopeEntity::scopeListHasContext($scope, 'system')
                ) {
                    throw new \DomainException('Client credentials grant prerequisites are missing');
                }
            }
            $encoded = (new ClientGrantTypePolicy())->encodeExplicitGrantTypes($grantTypes);
            QueryUtils::sqlStatementThrowException(
                'UPDATE oauth_clients SET grant_types = ? WHERE client_id = ?',
                [$encoded, $clientId]
            );
            return $current;
        });
        if ($previous === false) {
            return false;
        }
        $this->forgetCachedJwks($previous->getJwksUri());
        return true;
    }

    /**
     * Limits a client to an address book entry's Tasks and referrals, or with null lifts that.
     * It holds from the client's next request: the bearer check reads the client each time.
     */
    public function saveAddressBookUuid(ClientEntity $client, ?string $uuid): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE oauth_clients SET address_book_uuid = ? WHERE client_id = ?',
            [$uuid === null ? null : UuidRegistry::uuidToBytes($uuid), $client->getIdentifier()]
        );
        $client->setAddressBookUuid($uuid);
        $this->forgetCachedJwks($client->getJwksUri());
    }

    public function saveConnectionSettings(ClientEntity $client, string $expectedVersion, ClientConnectionSettings $settings): bool
    {
        $clientId = $client->getIdentifier();
        $previous = QueryUtils::inTransaction(function () use ($clientId, $expectedVersion, $settings): ClientEntity|false {
            $stored = QueryUtils::fetchRecords(
                'SELECT * FROM oauth_clients WHERE client_id = ? FOR UPDATE',
                [$clientId],
                noLog: true
            )[0] ?? null;
            if ($stored === null) {
                return false;
            }
            $current = $this->hydrateClientEntityFromArray($stored);
            if (ClientConnectionSettings::fromClient($current)->version() !== $expectedVersion) {
                return false;
            }
            $scope = $stored['scope'] ?? '';
            if (!$settings->hasKeys() && is_string($scope) && ScopeEntity::scopeListHasContext($scope, 'system')) {
                return false;
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE oauth_clients SET redirect_uri = ?, initiate_login_uri = ?, jwks_uri = ?, jwks = ? WHERE client_id = ?',
                [
                    $settings->redirectUri,
                    $settings->launchUri === '' ? null : $settings->launchUri,
                    $settings->jwksUri === '' ? null : $settings->jwksUri,
                    $settings->jwks === '' ? null : $settings->jwks,
                    $clientId,
                ],
                noLog: true
            );
            return $current;
        });
        if ($previous === false) {
            return false;
        }
        $this->forgetCachedJwks($previous->getJwksUri());
        if ($settings->jwksUri !== $previous->getJwksUri()) {
            $this->forgetCachedJwks($settings->jwksUri);
        }
        return true;
    }

    public function getClientSecretVersion(string $clientId): ?string
    {
        $version = QueryUtils::fetchRecords(
            "SELECT SHA2(client_secret, 256) AS secret_version FROM oauth_clients
             WHERE client_id = ? AND is_confidential = 1 AND client_secret <> ''",
            [$clientId],
            noLog: true
        )[0]['secret_version'] ?? null;
        return is_string($version) ? $version : null;
    }

    public function readClientSecret(string $clientId): ?string
    {
        $stored = QueryUtils::fetchRecords(
            'SELECT client_secret FROM oauth_clients WHERE client_id = ? AND is_confidential = 1',
            [$clientId],
            noLog: true
        )[0]['client_secret'] ?? null;
        return is_string($stored) && $stored !== '' ? $this->cryptoGen->decryptFromDatabase($stored) : null;
    }

    public function rotateClientSecret(string $clientId, string $expectedVersion): bool
    {
        return QueryUtils::inTransaction(function () use ($clientId, $expectedVersion): bool {
            $stored = QueryUtils::fetchRecords(
                'SELECT client_secret FROM oauth_clients WHERE client_id = ? AND is_confidential = 1 FOR UPDATE',
                [$clientId],
                noLog: true
            )[0]['client_secret'] ?? null;
            if (!is_string($stored) || $stored === '' || !hash_equals(hash('sha256', $stored), $expectedVersion)) {
                return false;
            }
            $secret = $this->cryptoGen->encryptForDatabase($this->generateClientSecret());
            QueryUtils::sqlStatementThrowException(
                'UPDATE oauth_clients SET client_secret = ? WHERE client_id = ?',
                [$secret, $clientId],
                noLog: true
            );
            self::revokeClientTokens($clientId);
            return true;
        });
    }

    private static function revokeClientTokens(string $clientId): void
    {
        QueryUtils::sqlStatementThrowException(
            'UPDATE api_token SET revoked = 1 WHERE client_id = ? AND revoked = 0',
            [$clientId]
        );
        QueryUtils::sqlStatementThrowException(
            'UPDATE api_refresh_token SET revoked = 1 WHERE client_id = ? AND revoked = 0',
            [$clientId]
        );
    }

    /**
     * Replaces a client's scopes, provided the stored list still equals $previous. With
     * $revokeTokens, every unrevoked access and refresh token the client holds is revoked in the
     * same transaction, so a removed scope can't outlive the edit through a refresh, not even one
     * already in flight (see ClientTokenVersionGuard). Users then authorize the client again.
     *
     * The stored list is read under a row lock, so two edits of one client can't both start from
     * the same list and lose one of their changes.
     *
     * @param list<string> $previous the scopes the edit started from
     * @param list<string> $scopes
     * @return bool false, with nothing saved, when the stored scopes no longer equal $previous
     */
    public function saveScopes(ClientEntity $client, array $previous, array $scopes, bool $revokeTokens): bool
    {
        $clientId = $client->getIdentifier();
        if (!is_string($clientId)) {
            throw new \LogicException('Scopes can only be saved for a client with an identifier');
        }
        $saved = QueryUtils::inTransaction(static function () use ($clientId, $previous, $scopes, $revokeTokens): bool {
            $stored = QueryUtils::fetchRecords(
                'SELECT scope, jwks, jwks_uri FROM oauth_clients WHERE client_id = ? FOR UPDATE',
                [$clientId],
                noLog: true
            )[0] ?? null;
            $storedScope = $stored['scope'] ?? '';
            if ($stored === null || $storedScope !== implode(' ', $previous)) {
                return false;
            }
            if (
                ($stored['jwks'] ?? '') === ''
                && ($stored['jwks_uri'] ?? '') === ''
                && ScopeEntity::scopeListHasContext(implode(' ', array_diff($scopes, $previous)), 'system')
            ) {
                return false;
            }
            QueryUtils::sqlStatementThrowException(
                'UPDATE oauth_clients SET scope = ? WHERE client_id = ?',
                [implode(' ', $scopes), $clientId]
            );
            if ($revokeTokens) {
                ClientTokenVersionGuard::revokeAll($clientId);
            }
            return true;
        });
        if ($saved) {
            $client->setScopes($scopes);
            $this->forgetCachedJwks($client->getJwksUri());
        }
        return $saved;
    }

    public function remove(ClientEntity $clientEntity, bool $noLog = false)
    {
        QueryUtils::sqlStatementThrowException("DELETE FROM oauth_clients WHERE client_id = ?", [$clientEntity->getIdentifier()], $noLog);
        $this->forgetCachedJwks($clientEntity->getJwksUri());
    }

    /**
     * Drop the cached key set of a client this repository just wrote, so the next assertion fetches
     * its keys and the change applies at once rather than when the cached copy expires.
     */
    private function forgetCachedJwks(?string $jwksUri): void
    {
        if ($jwksUri === null || $jwksUri === '') {
            return;
        }
        try {
            JsonWebKeySet::forgetCachedSet($this->jwksCache ?? ServiceContainer::getCache(), $jwksUri);
        } catch (JWKValidatorException $exception) {
            ($this->logger ?? ServiceContainer::getLogger())->warning(
                'Failed to clear the cached JWKS of a changed client',
                ['jwks_uri' => $jwksUri, 'exception' => $exception],
            );
        }
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
