<?php

/**
 * Authorization Server Member
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020-2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2020 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\RestControllers;

use DateInterval;
use DateTimeImmutable;
use Exception;
use JsonException;
use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256 as RsaSha256Signer;
use Lcobucci\JWT\Token\Parser as JwtParser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\IssuedBy;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\RequiredConstraintsViolated;
use Lcobucci\JWT\Validation\Validator as JwtValidator;
use League\OAuth2\Server\AuthorizationServer;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\CryptTrait;
use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7Server\ServerRequestCreator;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthEvent;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\ForcedPasswordChange;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
use OpenEMR\Common\Auth\MfaUtils;
use OpenEMR\Common\Auth\OAuth2KeyConfig;
use OpenEMR\Common\Auth\OAuth2KeyException;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionGuard;
use OpenEMR\Common\Auth\OpenIDConnect\ClaimExtractor;
use OpenEMR\Common\Auth\OpenIDConnect\ClientGrantTypePolicy;
use OpenEMR\Common\Auth\OpenIDConnect\ClientRegistrationJwks;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClaimSetEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomAuthCodeGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomPasswordGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomRefreshTokenGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Logging\OAuthLogContext;
use OpenEMR\Common\Auth\OpenIDConnect\OEIdTokenResponse;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AuthCodeRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClaimRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientTokenVersionGuard;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ScopeRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Auth\OpenIDConnect\SMARTSessionTokenContextBuilder;
use OpenEMR\Common\Auth\PasswordChangeGate;
use OpenEMR\Common\Auth\UuidUserAccount;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Crypto\CryptoInterface;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Http\HttpRestRequest;
use OpenEMR\Common\Http\HttpSessionFactory;
use OpenEMR\Common\Http\Psr17Factory;
use OpenEMR\Common\Http\SsrfSafeUrlValidator;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionUtil;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Twig\TwigContainer;
use OpenEMR\Common\Utils\HttpUtils;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Core\OEHttpKernel;
use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\FHIR\SMART\SMARTLaunchToken;
use OpenEMR\RestControllers\SMART\ScopeConsentResolver;
use OpenEMR\RestControllers\SMART\ScopePermissionParser;
use OpenEMR\RestControllers\SMART\SMARTAuthorizationController;
use OpenEMR\Services\DecisionSupportInterventionService;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Services\TrustedUserService;
use OpenEMR\Services\UserService;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;
use Twig\Environment;

use function sqlQuery;

class AuthorizationController implements LoggerAwareInterface
{
    use CryptTrait;

    public const ENDPOINT_SCOPE_AUTHORIZE_CONFIRM = "/scope-authorize-confirm";

    public const GRANT_TYPE_PASSWORD = 'password';
    public const GRANT_TYPE_CLIENT_CREDENTIALS = 'client_credentials';
    public const OFFLINE_ACCESS_SCOPE = 'offline_access';

    // https://hl7.org/fhir/uv/bulkdata/authorization/index.html#issuing-access-tokens Spec states 5 min max
    public const GRANT_TYPE_ACCESS_CODE_TTL = "PT300S"; // 5 minutes

    /**
     * The endpoint for device code authorization (authorization_grant final step)
     */
    const DEVICE_CODE_ENDPOINT = "/device/code";
    const GRANT_TYPE_ACCESS_TOKEN_TTL = 'PT1H';
    const GRANT_TYPE_REFRESH_TOKEN_TTL = 'P3M';

    public string $authBaseUrl;
    /** @var non-empty-string */
    public string $authBaseFullUrl;
    public string $siteId;
    private string $privateKey;
    private string $passphrase;
    private string $publicKey;
    private string $oaEncryptionKey;
    private string $grantType;
    private string $authRequestSerial;
    private CryptoInterface $cryptoGen;
    private int|string|null $userId = null;

    /**
     * @var SMARTAuthorizationController
     */
    private SMARTAuthorizationController $smartAuthController;

    /**
     * Handles CRUD operations for OAUTH2 Trusted Users
     *
     * @var TrustedUserService
     */
    private TrustedUserService $trustedUserService;

    /**
     * @var Environment
     */
    private Environment $twig;


    /**
     * @var DecisionSupportInterventionService
     */
    private DecisionSupportInterventionService $dsiService;

    private ScopeRepository $scopeRepository;

    private ClientRepository $clientRepository;

    /**
     * @var ?callable
     */
    private $uuidUserFactory;

    private OEGlobalsBag $globalsBag;

    private string $webroot;

    private ServerConfig $serverConfig;

    private LoggerInterface $logger;

    private readonly ClockInterface $clock;

    /**
     * @param ClockInterface|null $clock Defaults to the service container's clock
     * @throws OAuthServerException
     */
    public function __construct(
        private SessionInterface $session,
        private OEHttpKernel $kernel,
        private bool $providerForm = true,
        ?LoggerInterface $logger = null,
        ?ClockInterface $clock = null,
    ) {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->clock = $clock ?? ServiceContainer::getClock();
        $globalsBag = $this->kernel->getGlobalsBag();
        $this->webroot = $globalsBag->getWebRoot();
        $this->globalsBag = $globalsBag;
        if (empty($this->session->get('site_id'))) {
            // should never reach this but just in case
            throw OAuthServerException::serverError("OpenEMR error - unable to collect site id, so forced exit");
        }
        $this->siteId = $this->session->get('site_id');
        $this->authBaseUrl = $this->webroot . '/oauth2/' . $this->siteId;
        $this->authBaseFullUrl = self::getAuthBaseFullURL($globalsBag, $this->session);
        // used for session stash
        $this->authRequestSerial = $this->session->get('authRequestSerial', '');
        // Create a crypto object that will be used for for encryption/decryption
        $this->cryptoGen = ServiceContainer::getCrypto();
        // verify and/or setup our key pairs.
        $this->configKeyPairs($this->session);
        $this->trustedUserService = new TrustedUserService();
    }

    public function setLogger(LoggerInterface $logger): void
    {
        $this->logger = $logger;
    }

    private function getSmartAuthController(): SMARTAuthorizationController
    {
        $this->smartAuthController ??= new SMARTAuthorizationController(
            $this->session,
            $this->kernel,
            $this->authBaseFullUrl,
            $this->authBaseFullUrl . self::ENDPOINT_SCOPE_AUTHORIZE_CONFIRM,
            $this->getTwig()
        );
        return $this->smartAuthController;
    }

    private function getTwig(): Environment
    {
        if (!isset($this->twig)) {
            // TODO: @adunsulag look at refactoring this.  I don't like how this kernel has ended up and is incompatible
            // with our current kernel.
            $oeKernel = $this->globalsBag->getKernel();
            $twigContainer = new TwigContainer(__DIR__ . "/../../oauth2/", $oeKernel);
            $this->twig = $twigContainer->getTwig();
        }
        return $this->twig;
    }

    /**
     * @throws OAuthServerException
     */
    private function configKeyPairs(SessionInterface $session): void
    {
        try {
            $oauth2KeyConfig = new OAuth2KeyConfig($this->globalsBag->get('OE_SITE_DIR'));
            $oauth2KeyConfig->configKeyPairs();
            $this->privateKey = $oauth2KeyConfig->getPrivateKeyLocation();
            $this->publicKey = $oauth2KeyConfig->getPublicKeyLocation();
            $this->oaEncryptionKey = $oauth2KeyConfig->getEncryptionKey();
            $this->passphrase = $oauth2KeyConfig->getPassPhrase();
        } catch (OAuth2KeyException $exception) {
            $this->logger->error("OpenEMR error - " . $exception->getMessage() . ", so forced exit");
            $serverException = OAuthServerException::serverError(
                "Security error - problem with authorization server keys.",
                $exception
            );
            $session->invalidate();
            throw $serverException;
        }
    }

    public function getPublicKeyLocation(): string
    {
        return $this->publicKey;
    }

    public function clientRegistration(HttpRestRequest $request): ResponseInterface
    {
        $response = $this->createServerResponse();
        $headers = [];
        try {
            $this->logger->debug("AuthorizationController::clientRegistration start");
            $request_headers = $request->getHeaders();
            foreach ($request_headers as $header => $value) {
                $headers[strtolower((string) $header)] = $value[0];
            }
            if (!$headers['content-type'] || !str_starts_with($headers['content-type'], 'application/json')) {
                throw new OAuthServerException('Unexpected content type', 0, 'invalid_client_metadata');
            }
            $data = $request->getPayload();
            if (!$data) {
                throw new OAuthServerException('Invalid JSON', 0, 'invalid_client_metadata');
            }
            $this->logger->debug("AuthorizationController::clientRegistration passed client_metadata checks");
            // many of these are optional and are here if we want to implement
            $keys = ['contacts' => null,
                'application_type' => null,
                'client_name' => null,
                'logo_uri' => null,
                'redirect_uris' => null,
                'post_logout_redirect_uris' => null,
                'token_endpoint_auth_method' => ['client_secret_basic', 'client_secret_post', 'private_key_jwt'],
                'policy_uri' => null,
                'tos_uri' => null,
                'jwks_uri' => null,
                'jwks' => null,
                'sector_identifier_uri' => null,
                'subject_type' => ['pairwise', 'public'],
                'default_max_age' => null,
                'require_auth_time' => null,
                'default_acr_values' => null,
                'initiate_login_uri' => null, // for anything with a SMART 'launch/ehr' context we need to know how to initiate the login
                'request_uris' => null,
                'response_types' => null,
                // grant_types is resolved separately below (ClientGrantTypePolicy)
                // info on scope can be seen at
                // OAUTH2 Dynamic Client Registration RFC 7591 Section 2 Page 9
                // @see https://tools.ietf.org/html/rfc7591#section-2
                'scope' => null,
                // additional meta attributes can be added here
                'dsi_type' => DecisionSupportInterventionService::DSI_TYPES,
                'dsi_source_attributes' => [] // do we care to report errors on source attributes for the values we support? they won't save if we don't have it in the system
            ];
            $this->logger->debug("Initial validation passed");
            $clientRepository = $this->getClientRepository();
            $client_id = $clientRepository->generateClientId();
            $reg_token = $clientRepository->generateRegistrationAccessToken();
            $reg_client_uri_path = $clientRepository->generateRegistrationClientUriPath();
            $params = [
                'client_id' => $client_id,
                'client_id_issued_at' => time(),
                'registration_access_token' => $reg_token,
                'registration_client_uri_path' => $reg_client_uri_path
            ];

            $params['client_role'] = 'patient';
            // only include secret if a confidential app else force PKCE for native and web apps.
            $client_secret = '';
            $scope = $data->getString('scope');
            if ($data->get('application_type') === 'private') {
                $client_secret = $clientRepository->generateClientSecret();
                $params['client_secret'] = $client_secret;
                $params['client_role'] = 'user';

                // don't allow system scopes without a jwk or jwks_uri value.
                // Compare on the parsed SMART context so alternate spellings of the
                // delimiter (e.g. "system:Patient.read") cannot bypass this check.
                if (
                    ScopeEntity::scopeListHasContext($scope, 'system')
                    && !$data->has('jwks') && !$data->has('jwks_uri')
                ) {
                    throw new OAuthServerException('jwks is invalid', 0, 'invalid_client_metadata');
                }
                // don't allow user, system scopes, and offline_access for public apps.
                // Parse-and-compare on context so colon-form scopes cannot bypass this gate.
            } elseif (
                ScopeEntity::scopeListHasContext($scope, 'system')
                || ScopeEntity::scopeListHasContext($scope, 'user')
            ) {
                throw new OAuthServerException("system and user scopes are only allowed for confidential clients", 0, 'invalid_client_metadata');
            }
            $this->validateScopesAgainstServerApprovedScopes($request, $scope);

            foreach ($keys as $key => $supported_values) {
                if ($data->has($key)) {
                    if (in_array($key, ['contacts', 'redirect_uris', 'request_uris', 'post_logout_redirect_uris', 'response_types', 'default_acr_values'], true)) {
                        $params[$key] = implode('|', $data->all($key));
                    } elseif ($key === 'dsi_source_attributes') {
                        $params[$key] = $data->all($key);
                    } elseif ($key === 'jwks') {
                        $payload = $data->all();
                        $params[$key] = Json::encode(ClientRegistrationJwks::parse($payload['jwks'] ?? null));
                    } elseif ($key === 'jwks_uri') {
                        // Reject jwks_uri values that point at loopback /
                        // private / cloud-metadata endpoints. The value is
                        // fetched later by JWTClientAuthenticationService
                        // during introspect and token-endpoint flows, so it
                        // MUST be validated before it is persisted.
                        $rawJwksUri = $data->get($key);
                        if (!is_string($rawJwksUri)) {
                            throw new OAuthServerException(
                                'jwks_uri must be a string',
                                0,
                                'invalid_client_metadata'
                            );
                        }
                        // Https-only allowlist for jwks_uri; matches the
                        // fetch-path validator (JWTClientAuthenticationService::getJwksUriValidator).
                        $rejectionReason = (new SsrfSafeUrlValidator(['https']))->validate($rawJwksUri);
                        if ($rejectionReason !== null) {
                            // Audit-log the rejection with the specific reason
                            // (host, scheme, DNS) so an operator can spot
                            // registration-time probes. The client-facing
                            // error stays deliberately generic to avoid
                            // exposing internal network topology.
                            EventAuditLogger::getInstance()->newEvent(
                                'oauth-jwks-uri-rejected',
                                '',
                                '',
                                0,
                                'jwks_uri rejected at client registration: ' . $rejectionReason
                            );
                            throw new OAuthServerException(
                                'jwks_uri is not an acceptable URL',
                                0,
                                'invalid_client_metadata'
                            );
                        }
                        $params[$key] = $rawJwksUri;
                    } else {
                        $params[$key] = $data->get($key);
                    }
                    if (!empty($supported_values)) {
                        if (!in_array($params[$key], $supported_values, true)) {
                            throw new OAuthServerException("Unsupported $key value : $params[$key]", 0, 'invalid_client_metadata');
                        }
                    }
                }
            }
            // The grant types this client may use, enforced at the token endpoint by
            // ClientGrantTypeGuardTrait. Validated when sent; derived when omitted.
            $payload = $data->all();
            $params['grant_types'] = implode('|', (new ClientGrantTypePolicy())->resolveRegistrationGrantTypes(
                $payload['grant_types'] ?? null,
                $data->get('application_type') === 'private',
                ScopeEntity::scopeListHasContext($scope, 'system'),
                $data->has('jwks') || $data->has('jwks_uri')
            ));
            if (!$data->has('redirect_uris')) {
                throw new OAuthServerException('redirect_uris is invalid', 0, 'invalid_redirect_uri');
            }
            // Validate each redirect_uri: must be a non-empty string
            // parseable as an absolute URL with a scheme. RFC 7591 §2
            // requires each entry be a valid URI, and the auth-code flow
            // later issues a 302 to the value, so an unvalidated input
            // like `/relative/path` or `"not-a-url"` would be stored
            // and attempted at redirect time.
            $redirectUris = $data->all('redirect_uris');
            if ($redirectUris === []) {
                throw new OAuthServerException(
                    'redirect_uris must be a non-empty array',
                    0,
                    'invalid_redirect_uri'
                );
            }
            foreach ($redirectUris as $redirectUri) {
                if (!is_string($redirectUri) || trim($redirectUri) === '') {
                    throw new OAuthServerException(
                        'redirect_uri must be a non-empty string',
                        0,
                        'invalid_redirect_uri'
                    );
                }
                $parsed = parse_url($redirectUri);
                if (!is_array($parsed) || !isset($parsed['scheme']) || $parsed['scheme'] === '') {
                    throw new OAuthServerException(
                        'redirect_uri must be an absolute URL with a scheme',
                        0,
                        'invalid_redirect_uri'
                    );
                }
                $scheme = strtolower($parsed['scheme']);
                if ($scheme === 'http' || $scheme === 'https') {
                    // Web redirect URIs must have a host; without it a form
                    // like `https:relative-path` would be stored and
                    // attempted at redirect time.
                    if (!isset($parsed['host']) || $parsed['host'] === '') {
                        throw new OAuthServerException(
                            'web redirect_uri must have a non-empty host',
                            0,
                            'invalid_redirect_uri'
                        );
                    }
                } elseif (!str_contains($scheme, '.')) {
                    // RFC 8252 §7.1 private-use URI schemes for native apps
                    // should be a reverse domain name under the client's
                    // control (e.g. `com.example.app`) and therefore contain
                    // at least one period. A non-web scheme with no period
                    // is not a valid private-use URI either; reject.
                    throw new OAuthServerException(
                        'redirect_uri scheme must be http, https, or a reverse-domain private-use scheme (RFC 8252 §7.1)',
                        0,
                        'invalid_redirect_uri'
                    );
                }
            }
            if ($data->has('post_logout_redirect_uris') && !$data->has('post_logout_redirect_uris')) {
                throw new OAuthServerException('post_logout_redirect_uris is invalid', 0, 'invalid_client_metadata');
            }
            // save to oauth client table
            $clientSaved = false;
            try {
                $this->startTransaction();
                $dsiService = $this->getDecisionSupportInterventionService();
                // default is none
                $dsiTypeName = $params['dsi_type'] ?? DecisionSupportInterventionService::DSI_TYPES[ClientEntity::DSI_TYPE_NONE];
                $params['dsi_type'] = $dsiService->getDsiTypeForStringName($dsiTypeName);
                $dsiSourceAttributes = $data->all('dsi_source_attributes');
                $clientRepository->insertNewClient($client_id, $params, $this->siteId);
                if ($params['dsi_type'] !== ClientEntity::DSI_TYPE_NONE) {
                    $clientName = $params['client_name'] ?? '';
                    $this->createDecisionSupportInterventionServiceForType(
                        $client_id,
                        is_string($clientName) ? $clientName : '',
                        $params['dsi_type'],
                        $dsiSourceAttributes
                    );
                }
                // set it back to the string name for the response
                $params['dsi_type'] = $dsiTypeName;

                $clientSaved = true;
            } catch (\Throwable $exception) {
                $this->logger->error("Failed to create account Exception: " . $exception->getMessage(), ['exception' => $exception]);
                throw OAuthServerException::serverError("Try again. Unable to create account", $exception);
            } finally {
                if ($clientSaved) {
                    $this->commitTransaction();
                } else {
                    try {
                        $this->rollbackTransaction();
                    } catch (\Throwable $exception) {
                        $this->logger->error("Error rolling back transaction", ['exception' => $exception]);
                    }
                }
            }
            $reg_uri = $this->authBaseFullUrl . '/client/' . $reg_client_uri_path;
            unset($params['registration_client_uri_path']);
            $client_json = [
                'client_id' => $client_id,
                'client_secret' => $client_secret,
                'registration_access_token' => $reg_token,
                'registration_client_uri' => $reg_uri,
                'client_id_issued_at' => time(),
                'client_secret_expires_at' => 0
            ];
            $array_params = ['contacts', 'redirect_uris', 'request_uris', 'post_logout_redirect_uris', 'response_types', 'grant_types', 'default_acr_values'];
            foreach ($array_params as $aparam) {
                if (isset($params[$aparam])) {
                    $params[$aparam] = explode('|', $params[$aparam]);
                }
            }
            if (!empty($params['jwks'])) {
                $params['jwks'] = json_decode($params['jwks'], true);
            }
            if (isset($params['require_auth_time'])) {
                $params['require_auth_time'] = ($params['require_auth_time'] === 1);
            }
            // RFC 7591 §3.2.1 — client registration returns 201 Created.
            $jsonBody = json_encode(array_merge($client_json, $params));
            $response = $response->withHeader("Cache-Control", "no-store")
                ->withHeader("Pragma", "no-cache")
                ->withHeader('Content-Type', 'application/json')
                ->withStatus(Response::HTTP_CREATED)
                ->withBody(Stream::create($jsonBody));
            $this->session->invalidate();
            return $response;
        } catch (JsonException $exception) {
            $this->logger->error("Exception occurred " . $exception->getMessage(), ['trace' => $exception->getTraceAsString()]);
            $this->session->invalidate();
            return (new OAuthServerException('No JSON body', 0, 'invalid_client_metadata'))->generateHttpResponse($response);
        } catch (OAuthServerException $exception) {
            $this->logger->error("Exception occurred " . $exception->getMessage(), ['trace' => $exception->getTraceAsString()]);
            $this->session->invalidate();
            return $exception->generateHttpResponse($response);
        }
    }

    /**
     * Verifies that the scope string only has approved scopes for the system.
     *
     * @param $scopeString string the space separated scope string
     * @throws OAuthServerException
     */
    private function validateScopesAgainstServerApprovedScopes(HttpRestRequest $request, string $scopeString): void
    {
        $this->logger->debug(
            "AuthorizationController->validateScopesAgainstServerApprovedScopes() - Validating scopes",
            ['scopeString' => $scopeString]
        );

        $scopeRepo = $this->getScopeRepository($this->session);
        $scopes = explode(" ", $scopeString);
        foreach ($scopes as $scope) {
            $validScope = $scopeRepo->getScopeEntityByIdentifier($scope);
            if (empty($validScope)) {
                throw OAuthServerException::invalidScope($scope);
            }
        }
    }

    private function createServerResponse(): ResponseInterface
    {
        return (new Psr17Factory())->createResponse();
    }

    private function createServerRequest(): ServerRequestInterface
    {
        $psr17Factory = new Psr17Factory();

        return (new ServerRequestCreator(
            $psr17Factory, // ServerRequestFactory
            $psr17Factory, // UriFactory
            $psr17Factory, // UploadedFileFactory
            $psr17Factory  // StreamFactory
        ))->fromGlobals();
    }

    public function clientRegisteredDetails(HttpRestRequest $request): ResponseInterface
    {
        $response = $this->createServerResponse();

        // Only the RFC 7592 §2.1 read operation is implemented. Reject every
        // other method up front, before the registration token is checked or
        // rotated, so an update (§2.2) or delete (§2.3) request is not
        // answered as if it had been carried out.
        if ($request->getMethod() !== 'GET') {
            $this->session->invalidate();
            $response->getBody()->write((string) json_encode([
                'error' => 'invalid_request',
                'error_description' => 'Only GET is supported on the client configuration endpoint',
            ]));
            return $response
                ->withStatus(Response::HTTP_METHOD_NOT_ALLOWED)
                ->withHeader('Allow', 'GET')
                ->withHeader('Cache-Control', 'no-store')
                ->withHeader('Pragma', 'no-cache')
                ->withHeader('Content-Type', 'application/json');
        }

        try {
            $token = $request->request->get('access_token');
            if (!$token) {
                $token = $this->getBearerToken();
                if (!$token) {
                    throw new OAuthServerException('No Access Code', 0, 'invalid_request', Response::HTTP_FORBIDDEN);
                }
            }
            // Use Symfony's getPathInfo() rather than the raw $_SERVER['PATH_INFO']
            // superglobal: the latter is only populated by apache/nginx's own
            // rewriters, while a front-controller setup (e.g. public/index.php
            // under `php -S`) does not set it. getPathInfo() returns the same
            // value apache would produce and works consistently across servers.
            $pathInfo = $request->getPathInfo();
            $pos = strpos($pathInfo, '/client/');
            if ($pos === false) {
                throw new OAuthServerException('Invalid path', 0, 'invalid_request', Response::HTTP_FORBIDDEN);
            }
            $uri_path = substr($pathInfo, $pos + 8);
            $client = sqlQuery("SELECT * FROM `oauth_clients` WHERE `registration_uri_path` = ?", [$uri_path]);
            if (!$client) {
                throw new OAuthServerException('Invalid client', 0, 'invalid_request', Response::HTTP_FORBIDDEN);
            }
            // Constant-time compare so the response time doesn't vary with
            // the position of the first differing byte of the stored token.
            // The DB column is `registration_token` (not `registration_access_token`,
            // which is the DCR response-body field name).
            $storedToken = $client['registration_token'] ?? null;
            if (!is_string($storedToken) || !is_string($token) || !hash_equals($storedToken, $token)) {
                throw new OAuthServerException('Invalid registration token', 0, 'invalid_request', Response::HTTP_FORBIDDEN);
            }
            // Mirror the enabled-flag check performed by the grant classes:
            // a disabled client should not be able to retrieve its own
            // credentials through this read endpoint any more than it
            // can mint tokens through /token.
            $isEnabled = $client['is_enabled'] ?? 0;
            $enabled = is_int($isEnabled)
                ? $isEnabled
                : (is_string($isEnabled) && ctype_digit($isEnabled) ? (int) $isEnabled : 0);
            if ($enabled !== 1) {
                throw new OAuthServerException('Invalid client', 0, 'invalid_request', Response::HTTP_FORBIDDEN);
            }
            $params['client_id'] = $client['client_id'];
            try {
                $params['client_secret'] = $this->cryptoGen->decryptFromDatabase(is_string($client['client_secret']) ? $client['client_secret'] : null);
            } catch (CryptoGenException) {
                throw new OAuthServerException('Client secret decryption failed', 0, 'server_error', Response::HTTP_INTERNAL_SERVER_ERROR);
            }
            $contacts = is_string($client['contacts'] ?? null) ? $client['contacts'] : '';
            $redirectUri = is_string($client['redirect_uri'] ?? null) ? $client['redirect_uri'] : '';
            $params['contacts'] = $contacts === '' ? [] : explode('|', $contacts);
            $params['application_type'] = $client['client_role'];
            $params['client_name'] = $client['client_name'];
            $params['redirect_uris'] = $redirectUri === '' ? [] : explode('|', $redirectUri);

            // Build the response payload (including addDSIInformation which
            // can throw) BEFORE rotating the stored registration_token.
            // Otherwise an exception from payload assembly would invalidate
            // the caller's current token on the server side with no new
            // token delivered in the response.
            $newRegToken = $this->getClientRepository()->generateRegistrationAccessToken();
            $params['registration_access_token'] = $newRegToken;
            $params['registration_client_uri'] = $this->authBaseFullUrl . '/client/' . $uri_path;
            $this->addDSIInformation($params, $client);
            $responseJson = json_encode($params);

            // Rotate the registration_access_token on every successful read.
            // RFC 7592 §3 says the client treats the response as the new
            // current configuration, so returning a freshly minted RAT in
            // the response body makes a one-time disclosure of the stored
            // RAT self-healing on next use. The UPDATE's WHERE clause
            // includes the current token value so two concurrent reads
            // using the same stored token cannot both succeed — the second
            // update affects zero rows and the request is rejected.
            QueryUtils::sqlStatementThrowException(
                "UPDATE `oauth_clients` SET `registration_token` = ? WHERE `client_id` = ? AND `registration_token` = ?",
                [$newRegToken, $client['client_id'], $storedToken]
            );
            if (QueryUtils::affectedRows() !== 1) {
                throw new OAuthServerException('Invalid registration token', 0, 'invalid_request', Response::HTTP_FORBIDDEN);
            }

            // PSR-7 messages are immutable; withHeader() returns a new
            // instance. The DCR client-read response body carries the
            // client_secret and the freshly rotated registration_access_token,
            // so the no-store + Content-Type headers must actually be
            // installed on the response that gets returned.
            $body = $response->getBody();
            $body->write($responseJson);

            $this->session->invalidate();
            return $response
                ->withStatus(Response::HTTP_OK)
                ->withHeader("Cache-Control", "no-store")
                ->withHeader("Pragma", "no-cache")
                ->withHeader('Content-Type', 'application/json')
                ->withBody($body);
        } catch (OAuthServerException $exception) {
            $this->session->invalidate();
            return $exception->generateHttpResponse($response);
        }
    }

    public function getBearerToken(): string
    {
        $request = $this->createServerRequest();
        $request_headers = $request->getHeaders();
        $headers = [];
        foreach ($request_headers as $header => $value) {
            $headers[strtolower((string) $header)] = $value[0];
        }
        $authorization = $headers['authorization'];
        if ($authorization) {
            $pieces = explode(' ', $authorization);
            if (strcasecmp($pieces[0], 'bearer') !== 0) {
                return "";
            }

            return rtrim($pieces[1]);
        }
        return "";
    }

    private function convertHttpRestRequestToServerRequest(HttpRestRequest $httpRequest): ServerRequestInterface
    {
        $psr17Factory = new PsrHttpFactory();
        return $psr17Factory->createRequest($httpRequest);
    }

    public function oauthAuthorizationFlow(HttpRestRequest $httpRequest): ResponseInterface
    {
        // in order to support our POST based auth requests we need to convert any POST params to GET so the rest of the code
        // flow will work properly
        $httpRequest = $this->convertPostParamsToGet($httpRequest);
        $logger = $this->logger;
        $logger->debug("AuthorizationController->oauthAuthorizationFlow() starting authorization flow");
        $response = $this->createServerResponse();
        $request = $this->convertHttpRestRequestToServerRequest($httpRequest);
        $session = $this->session;
        if (!empty($httpRequest->getQueryParam('nonce'))) {
            $session->set('nonce', $httpRequest->getQueryParam('nonce'));
        }

        $logger->debug(
            'AuthorizationController->oauthAuthorizationFlow() request query params',
            OAuthLogContext::forAuthorizeQueryParams($request->getQueryParams()),
        );

        $this->grantType = 'authorization_code';
        $server = $this->getAuthorizationServer($this->getScopeRepository($this->session));
        try {
            // RFC 6749 §4.1.2.1 — a missing or empty response_type is
            // `invalid_request` (REQUIRED parameter), not
            // `unsupported_response_type` (which is reserved for
            // present-but-unsupported values). Short-circuit here
            // because league's validateAuthorizationRequest routes
            // the empty/missing/unknown cases through a shared
            // no-grant-matches path that emits the same error code
            // for all three — without this guard the three cases
            // collapse to `unsupported_response_type` after the
            // remap in the catch arm below.
            $responseType = $request->getQueryParams()['response_type'] ?? null;
            if (!is_string($responseType) || $responseType === '') {
                throw OAuthServerException::invalidRequest('response_type');
            }
            // Validate the HTTP request and return an AuthorizationRequest object.
            $logger->debug("AuthorizationController->oauthAuthorizationFlow() attempting to validate auth request");
            $authRequest = $server->validateAuthorizationRequest($request);
            $logger->debug("AuthorizationController->oauthAuthorizationFlow() auth request validated, csrf,scopes,client_id setup");

            $session->set('csrf', $authRequest->getState());
            $session->set('scopes', $request->getQueryParams()['scope']);
            $session->set('client_id', $request->getQueryParams()['client_id']);
            if ($authRequest->getClient() instanceof ClientEntity) {
                $session->set('client_role', $authRequest->getClient()->getClientRole());
            } else {
                $this->logger->error(
                    "AuthorizationController->oauthAuthorizationFlow() authRequest client is not a ClientEntity and could not set client role",
                    ['client' => $authRequest->getClient()->getIdentifier()]
                );
            }
            $session->set('launch', $request->getQueryParams()['launch'] ?? null);
            $session->set('redirect_uri', $authRequest->getRedirectUri() ?? null);
            $logger->debug(
                'AuthorizationController->oauthAuthorizationFlow() session updated',
                OAuthLogContext::forSession($this->session),
            );
            if (!empty($session->get('launch')) && $this->shouldSkipAuthorizationFlow($authRequest)) {
                $userUuid = $this->getLoggedInCoreUserUuid($httpRequest, $authRequest);
                if (!empty($userUuid)) {
                    return $this->processAuthorizeFlowForLaunch($authRequest, $httpRequest, $response, $userUuid);
                }
                // Otherwise the user signs in. The check above switched sessions, so continue
                // in the restored OAuth session, which holds the client and launch the login needs.
                $session = $this->session;
            }

            // If needed, serialize into a users session
            if ($this->providerForm) {
                // used to keep track of the auth flow and avoid the session from being destroyed on login / patient selection
                $session->set("oauth2_in_progress", true);
                $this->serializeUserSession($authRequest, $session);
                $logger->debug("AuthorizationController->oauthAuthorizationFlow() redirecting to provider form");
                $psrFactory = new Psr17Factory();
                return $psrFactory->createResponse(Response::HTTP_TEMPORARY_REDIRECT)->withHeader("Location", $this->authBaseUrl . "/provider/login");
            }

            throw OAuthServerException::serverError(
                "OpenEMR error - unable to process authorization request, provider form is not enabled"
            );
        } catch (OAuthServerException $exception) {
            $exception = $this->remapAuthorizeEndpointErrorCode($exception);
            $logger->error(
                "AuthorizationController->oauthAuthorizationFlow() OAuthServerException",
                ["hint" => $exception->getHint(), "message" => $exception->getMessage()
                    , 'payload' => $exception->getPayload()
                    , 'trace' => $exception->getTraceAsString()
                    , 'redirectUri' => $exception->getRedirectUri()
                    , 'errorType' => $exception->getErrorType()]
            );
            $httpRequest->getSession()->invalidate();
            return $exception->generateHttpResponse($response);
        } catch (\Throwable $exception) {
            $logger->error('AuthorizationController->oauthAuthorizationFlow() unexpected exception', ['exception' => $exception]);
            $httpRequest->getSession()->invalidate();
            return $this->createUnexpectedServerErrorResponse($response);
        }
    }

    /**
     * Remap token-endpoint-shaped error codes that league/oauth2-server
     * emits from the authorize endpoint path onto their authorize-endpoint
     * equivalents per RFC 6749 §4.1.2.1.
     *
     * league's AuthorizationServer::validateAuthorizationRequest() throws
     * OAuthServerException::unsupportedGrantType() when no enabled grant
     * matches the request's response_type (see AuthorizationServer.php:167).
     * That factory tags the exception as `unsupported_grant_type`, which is
     * the token-endpoint error code per §5.2. The authorize endpoint's own
     * error code for the same condition is `unsupported_response_type`.
     *
     * Any other OAuthServerException types pass through unchanged — the
     * remap is only for the specific authorize/token error-code aliasing.
     */
    private function remapAuthorizeEndpointErrorCode(OAuthServerException $exception): OAuthServerException
    {
        if ($exception->getErrorType() !== 'unsupported_grant_type') {
            return $exception;
        }
        return new OAuthServerException(
            $exception->getMessage(),
            $exception->getCode(),
            'unsupported_response_type',
            $exception->getHttpStatusCode(),
            $exception->getHint(),
            $exception->getRedirectUri(),
            $exception->getPrevious()
        );
    }

    /**
     * Retrieve the authorization server with all of the grants configured
     * TODO: @adunsulag is there a better way to handle skipping the refresh token on the authorization grant?
     * Due to the way the server is created and the fact we have to skip the refresh token when an offline_scope is passed
     * for authorization_grant/password_grant.  We ignore offline_scope for custom_credentials
     *
     * @param bool $includeAuthGrantRefreshToken Whether the authorization server should issue a refresh token for an authorization grant.
     * @throws Exception
     */
    public function getAuthorizationServer(ScopeRepository $scopeRepository, bool $includeAuthGrantRefreshToken = true): AuthorizationServer
    {
        $claimRepository = new ClaimRepository();
        $claims = $claimRepository->getSupportedClaims();
        $customClaim = [];
        foreach ($claims as $claim) {
            $claimSet = $claimRepository->getClaimSetByScopeIdentifier($claim);
            if (!empty($claimSet)) {
                $customClaim[] = $claimSet;
            }
        }
        if (!empty($this->session->get('nonce'))) {
            $customClaim[] = new ClaimSetEntity('nonce', ['nonce']);
        }

        // OpenID Connect Response Type
        $this->logger->debug("AuthorizationController->getAuthorizationServer() creating server");
        $responseType = new OEIdTokenResponse(
            $this->authBaseFullUrl,
            $this->session,
            $this->getUserRepository(),
            new ClaimExtractor($customClaim),
            new SMARTSessionTokenContextBuilder($this->getServerConfig(), $this->session),
            $this->logger,
            $this->clock,
        );
        if (empty($this->grantType)) {
            $this->grantType = 'authorization_code';
        }

        $authServer = new AuthorizationServer(
            $this->getClientRepository(),
            $this->getTokenRepository(),
            $scopeRepository,
            new CryptKey($this->privateKey, $this->passphrase),
            $this->oaEncryptionKey,
            $responseType
        );

        // Create JWT authentication service for use by grants
        $jwtAuthService = new JWTClientAuthenticationService(
            $this->getServerConfig()->getTokenUrl(), // Use token URL as audience
            $this->getClientRepository(),
            new JWTRepository(),
            $this->clock,
            $this->logger,
            jwksCache: ServiceContainer::getCache(),
            jwksRefreshClaims: ServiceContainer::getClaimStore(),
        );

        $this->logger->debug("AuthorizationController->getAuthorizationServer() grantType is " . $this->grantType);
        if ($this->grantType === 'authorization_code') {
            $this->logger->debug(
                "logging global params",
                ['site_addr_oath' => $this->globalsBag->get('site_addr_oath'), 'web_root' => $this->webroot, 'site_id' => $this->session->get('site_id')]
            );
            $fhirServiceConfig = new ServerConfig();
            $apiBase = $this->globalsBag->get('site_addr_oath') . $this->webroot . '/apis/' . $this->session->get('site_id', 'default');
            $expectedAudience = [
                $fhirServiceConfig->getFhirUrl(),
                $apiBase . "/api",
                $apiBase . "/portal",
            ];
            $grant = new CustomAuthCodeGrant(
                new AuthCodeRepository(),
                $this->getRefreshTokenRepository($includeAuthGrantRefreshToken),
                new DateInterval('PT1M'), // auth code. should be short turn around.
                $expectedAudience
            );
            // Set the JWT authentication service on the grant
            $grant->setJWTAuthenticationService($jwtAuthService);
            $grant->setLogger($this->logger);

            $grant->setRefreshTokenTTL(new DateInterval(self::GRANT_TYPE_REFRESH_TOKEN_TTL)); // minimum per ONC
            $authServer->enableGrantType(
                $grant,
                new DateInterval(self::GRANT_TYPE_ACCESS_TOKEN_TTL) // access token
            );
        }
        if ($this->grantType === 'refresh_token') {
            $grant = new CustomRefreshTokenGrant($this->getRefreshTokenRepository());
            $grant->setRefreshTokenTTL(new DateInterval(self::GRANT_TYPE_REFRESH_TOKEN_TTL));
            // Set the JWT authentication service on the grant
            $grant->setJWTAuthenticationService($jwtAuthService);
            $grant->setLogger($this->logger);
            $authServer->enableGrantType(
                $grant,
                new DateInterval(self::GRANT_TYPE_ACCESS_TOKEN_TTL) // The new access token will expire after 1 hour
            );
        }
        // TODO: break this up - throw exception for not turned on.
        if (!empty($this->globalsBag->get('oauth_password_grant')) && ($this->grantType === self::GRANT_TYPE_PASSWORD)) {
            $grant = new CustomPasswordGrant(
                $this->session,
                $this->getUserRepository(),
                $this->getRefreshTokenRepository($includeAuthGrantRefreshToken)
            );
            $grant->setRefreshTokenTTL(new DateInterval(self::GRANT_TYPE_REFRESH_TOKEN_TTL));
            $authServer->enableGrantType(
                $grant,
                new DateInterval(self::GRANT_TYPE_ACCESS_TOKEN_TTL) // access token
            );
        }
        if ($this->grantType === self::GRANT_TYPE_CLIENT_CREDENTIALS) {
            // Enable the client credentials grant on the server
            $client_credentials = new CustomClientCredentialsGrant($this->session);
            $client_credentials->setLogger($this->logger);
            // Set the JWT authentication service on the grant
            $client_credentials->setJWTAuthenticationService($jwtAuthService);
            $authServer->enableGrantType(
                $client_credentials,
                new DateInterval(self::GRANT_TYPE_ACCESS_CODE_TTL)
            );
        }

        $this->logger->debug("AuthorizationController->getAuthorizationServer() authServer created");
        return $authServer;
    }

    private function serializeUserSession($authRequest, SessionInterface $session): void
    {
        $scopes = $authRequest->getScopes();
        $scoped = [];
        foreach ($scopes as $scope) {
            $scoped[] = $scope->getIdentifier();
        }
        $client['name'] = $authRequest->getClient()->getName();
        $client['redirectUri'] = $authRequest->getClient()->getRedirectUri();
        $client['identifier'] = $authRequest->getClient()->getIdentifier();
        $client['isConfidential'] = $authRequest->getClient()->isConfidential();
        $outer = [
            'grantTypeId' => $authRequest->getGrantTypeId(),
            'authorizationApproved' => false,
            'redirectUri' => $authRequest->getRedirectUri(),
            'state' => $authRequest->getState(),
            'codeChallenge' => $authRequest->getCodeChallenge(),
            'codeChallengeMethod' => $authRequest->getCodeChallengeMethod(),
        ];
        $result = ['outer' => $outer, 'scopes' => $scoped, 'client' => $client];
        $this->authRequestSerial = Json::encode($result);
        $session->set('authRequestSerial', $this->authRequestSerial);
    }

    public function userLogin(HttpRestRequest $request): ResponseInterface
    {
        $session = $this->session;
        $clientId = $session->get('client_id');
        if (empty($clientId)) {
            // why are we logging in... we need to terminate
            $this->logger->error("Application client_id was missing when it shouldn't have been");
            return $this->renderTwigPage(
                'oauth2/authorize/login',
                "error/general_http_error.html.twig",
                ['statusCode' => Response::HTTP_INTERNAL_SERVER_ERROR]
            );
        }

        $clientService = $this->getClientRepository();
        $client = $clientService->getClientEntity($clientId);

        $patientRoleSupport = (!empty($this->globalsBag->get('rest_portal_api')) || !empty($this->globalsBag->get('rest_fhir_api')));
        $loginTwigVars = [
            'authorize' => null
            ,'mfaRequired' => false
            ,'redirect' => $this->authBaseUrl . "/login"
            ,'isTOTP' => false
            ,'isU2F' => false
            ,'u2fRequests' => ''
            ,'appId' => ''
            ,'enforce_signin_email' => $this->globalsBag->getBoolean('enforce_signin_email')
            ,'user' => [
                'email' => $request->request->get('email', '')
                ,'username' => $request->request->get('username', '')
                ,'password' => $request->request->get('password', '')
            ]
            ,'patientRoleSupport' => $patientRoleSupport
            ,'invalid' => ''
            ,'client' => $client
            ,'csrfToken' => CsrfUtils::collectCsrfToken($session, 'oauth2')
        ];
        if (empty($request->request->get('username')) && empty($request->request->get('password'))) {
            $this->logger->debug("AuthorizationController->userLogin() presenting blank login form");
            return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
        }
        $continueLogin = false;
        if ($request->request->has('user_role')) {
            // The login form is rendered server-side with user_role set to
            // 'api' (staff) or 'portal-api' (patient). Only those two
            // values reach a legitimate MFA-aware branch downstream; any
            // other value falls through AuthUtils' otherAuth path with no
            // MFA gate applied. Reject anything outside the allowlist up
            // front so the downstream flow can keep its user_role === 'api'
            // MFA check without having to re-validate at every step.
            if (!in_array($request->request->get('user_role'), ['api', 'portal-api'], true)) {
                $this->logger->error("AuthorizationController->userLogin() user_role outside allowlist", [
                    'user_role' => $request->request->get('user_role'),
                ]);
                $request->request->replace();
                $request->overrideGlobals();
                $loginTwigVars['invalid'] = xl("Sorry, verify the information you have entered is correct");
                return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
            }
            if (!CsrfUtils::verifyCsrfToken($request->request->get("csrf_token_form"), $session, 'oauth2')) {
                $this->logger->error("AuthorizationController->userLogin() Invalid CSRF token");
                CsrfUtils::csrfViolation(toScreen: false);
                $request->request->replace(); // clear out username/password
                $request->overrideGlobals(); // override the globals with the cleared out request so we don't have the username/password in the request sequence
                $invalid = "Sorry. Invalid CSRF!"; // todo: display error
                $loginTwigVars['invalid'] = $invalid;
                return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
            }

            $this->logger->debug("AuthorizationController->userLogin() verifying login information");
            $continueLogin = $this->verifyLogin(
                $request->request->get('username'),
                $request->request->get('password'),
                $request->request->get('email', ''),
                $request->request->get('user_role')
            );
            $this->logger->debug("AuthorizationController->userLogin() verifyLogin result", ["continueLogin" => $continueLogin]);
        }

        if (!$continueLogin) {
            $this->logger->debug("AuthorizationController->userLogin() login invalid, presenting login form");
            $invalid = xl("Sorry, verify the information you have entered is correct"); // todo: display error
            $loginTwigVars['invalid'] = $invalid;
            return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
        }

        $this->logger->debug("AuthorizationController->userLogin() login valid, continuing oauth process");

        // Require MFA if turned on
        try {
            $mfa = new MfaUtils($this->userId);
            $mfaToken = $mfa->tokenFromRequest($request->request->get('mfa_type'));
            $mfaType = $mfa->getType();
            $TOTP = MfaUtils::TOTP;
            $loginTwigVars['isTOTP'] = in_array($TOTP, $mfaType);
            if ($request->request->get('user_role') === 'api' && $mfa->isMfaRequired() && is_null($mfaToken)) {
                $loginTwigVars['mfaRequired'] = true;
                if (in_array(MfaUtils::U2F, $mfaType)) {
                    $loginTwigVars['appId'] = $mfa->getAppId() ?? '';
                    $loginTwigVars['u2fRequests'] = $mfa->getU2fRequests() !== false ? $mfa->getU2fRequests() : '';
                }
                return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
            }
            // Check the validity of the authentication token
            if ($request->request->get('user_role') === 'api'  && $mfa->isMfaRequired() && !is_null($mfaToken)) {
                if (!$mfaToken || !$mfa->check($mfaToken, $request->request->get('mfa_type'))) {
                    // Log failed MFA authentication attempt
                    $rawMfaType = $request->request->getString('mfa_type');
                    $mfaType = in_array($rawMfaType, [MfaUtils::TOTP, MfaUtils::U2F], true) ? $rawMfaType : 'unknown';
                    $userService = new UserService();
                    $userRow = $this->userId !== null ? $userService->getUser($this->userId) : false;
                    $mfaUsername = ($userRow !== false && isset($userRow['username'])) ? $userRow['username'] : null;
                    $mfaAuthGroup = '';
                    if ($mfaUsername !== null) {
                        $resolvedGroup = $userService->getAuthGroupForUser($mfaUsername);
                        if (is_string($resolvedGroup)) {
                            $mfaAuthGroup = $resolvedGroup;
                        }
                    }
                    EventAuditLogger::getInstance()->logAuthFailure(AuthEvent::mfa(), $mfaUsername, $mfaAuthGroup, "OAuth2 MFA ($mfaType) code incorrect");
                    // MfaUtils::checkTOTP / checkU2F both bump the
                    // mfa_fail_counter / mfa_login_fail_counter and
                    // enforce the block gate on the wrong-code path.
                    // But !$mfaToken (validateToken rejected a
                    // malformed submission) short-circuits the ||
                    // before check ever runs — attribute that
                    // failure explicitly so malformed spam can't
                    // sidestep the throttle.
                    if (!$mfaToken) {
                        (new AuthUtils())->recordFailedMfaChallenge(is_string($mfaUsername) ? $mfaUsername : null);
                    }
                    $invalid = xl("Sorry, Invalid code!");
                    $loginTwigVars['mfaRequired'] = true;
                    $loginTwigVars['invalid'] = $invalid;
                    return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
                }
                // Full auth (password + MFA) succeeded — zero the
                // MFA-specific counters so this user / IP starts
                // fresh for the next authentication session.
                $userService = new UserService();
                $userRow = $this->userId !== null ? $userService->getUser($this->userId) : false;
                $mfaUsername = ($userRow !== false && isset($userRow['username'])) ? $userRow['username'] : null;
                $ip = collectIpAddresses();
                AuthUtils::resetMfaChallengeCounters(
                    is_string($mfaUsername) ? $mfaUsername : null,
                    $ip['ip']
                );
            }
        } catch (Throwable $error) {
            $loginTwigVars['mfaRequired'] = true;
            $loginTwigVars['invalid'] = xl("Sorry, an error occurred while processing your request. Please try again later.");
            $this->logger->error("failed to process MFA Error:" . $error->getMessage(), ['exception' => $error]);
            // NOTE: if twig throws an exception, we have a problem here.
            return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
        }

        // Password and (if enrolled) MFA are both validated at this point.
        // Bind the OAuth session to the authenticated user now — deferred
        // from verifyLogin() so the identity is only established once the
        // full authentication sequence has completed.
        if ($request->request->get('user_role') === 'api' && $this->userId !== null) {
            $session->set('user_id', $this->getUserUuid($this->userId, 'users'));
        }
        $request->request->remove('username');
        $request->request->remove('password');
        $request->overrideGlobals(); // override the globals with the cleared out request so we don't have the username/password in the request sequence
        $session->set('persist_login', $request->request->has('persist_login') ? 1 : 0);
        $sessionUserId = $session->get('user_id');
        if (!is_string($sessionUserId) || $sessionUserId === '') {
            $this->logger->error(
                'AuthorizationController->userLogin() session user_id missing or invalid after successful login',
                ['type' => get_debug_type($sessionUserId)],
            );
            $loginTwigVars['invalid'] = xl('Sorry, an error occurred while processing your request. Please try again later.');
            return $this->renderTwigPage('oauth2/authorize/login', 'oauth2/oauth2-login.html.twig', $loginTwigVars);
        }
        $user = $this->getUserRepository()->getUserEntityByIdentifier($sessionUserId);
        $session->set('claims', $user->getClaims());
        // need to redirect to patient select if we have a launch context && this isn't a patient login

        // if we need to authorize any smart context as part of our OAUTH handler we do that here
        // otherwise we send on to our scope authorization confirm.
        if ($this->getSmartAuthController()->needSmartAuthorization()) {
            $redirect = $this->authBaseFullUrl . $this->smartAuthController->getSmartAuthorizationPath();
        } else {
            $redirect = $this->authBaseFullUrl . self::ENDPOINT_SCOPE_AUTHORIZE_CONFIRM;
        }
        $this->logger->debug(
            "AuthorizationController->userLogin() complete redirecting",
            ["scopes" => $session->get('scopes', '')
            ,
            'claims' => $session->get(
                'claims',
                []
            ),
            'redirect' => $redirect]
        );

        return $this->createServerResponse()->withStatus(Response::HTTP_TEMPORARY_REDIRECT)->withHeader("Location", $redirect);
    }

    /**
     * @param array<string, mixed> $templateVars
     */
    private function renderTwigPage(string $pageName, string $template, array $templateVars): ResponseInterface
    {
        $twig = $this->getTwig();
        $templatePageEvent = new TemplatePageEvent($pageName, [], $template, $templateVars);
        $dispatcher = $this->kernel->getEventDispatcher();
        $updatedTemplatePageEvent = $dispatcher->dispatch($templatePageEvent);
        $template = $updatedTemplatePageEvent->getTwigTemplate();
        $vars = $updatedTemplatePageEvent->getTwigVariables();
        // TODO: @adunsulag do we want to catch exceptions here?
        try {
            $responseBody = $twig->render($template, $vars);
        } catch (\Throwable $e) {
            $this->logger->error("caught exception rendering template", ['exception' => $e]);
            $responseBody = $twig->render("error/general_http_error.html.twig", ['statusCode' => Response::HTTP_INTERNAL_SERVER_ERROR]);
        }
        $factory = new Psr17Factory();
        return $factory->createResponse(Response::HTTP_OK)
            ->withHeader('Content-Type', 'text/html; charset=UTF-8')
            ->withBody($factory->createStream($responseBody));
    }

    public function setUuidUserAccountFactory(callable $uuidUserFactory): void
    {
        $this->uuidUserFactory = $uuidUserFactory;
    }

    public function setClientRepository(ClientRepository $clientRepository): void
    {
        $this->clientRepository = $clientRepository;
    }

    public function getClientRepository(): ClientRepository
    {
        if (!isset($this->clientRepository)) {
            $clientRepository = new ClientRepository();
            $clientRepository->setLogger($this->logger);
            $this->clientRepository = $clientRepository;
        }
        return $this->clientRepository;
    }

    public function getScopeRepository(SessionInterface $session): ScopeRepository
    {
        if (isset($this->scopeRepository)) {
            return $this->scopeRepository;
        }

        $scopeRepository = new ScopeRepository($session);
        $scopeRepository->setServerConfig($this->getServerConfig());
        $scopeRepository->setLogger($this->logger);
        return $scopeRepository;
    }

    public function getServerConfig(): ServerConfig
    {
        $this->serverConfig ??= new ServerConfig();
        return $this->serverConfig;
    }

    public function setScopeRepository(ScopeRepository $scopeRepository): void
    {
        $this->scopeRepository = $scopeRepository;
    }

    public function getUuidUserAccount($userId): UuidUserAccount
    {
        return is_callable($this->uuidUserFactory)
            ? ($this->uuidUserFactory)($userId)
            : new UuidUserAccount($userId);
    }

// ============================================================================
// AI-GENERATED CODE START
// Generated using Claude (Anthropic) on 2025-11-14
// This code implements an improved scope authorization UI with granular
// permission controls for FHIR resources with restricted scopes
// ============================================================================

    /**
     * Improved scope authorization confirmation method with granular permission controls
     * This replaces the existing scopeAuthorizeConfirm method in AuthorizationController
     */
    public function scopeAuthorizeConfirm(HttpRestRequest $request): ResponseInterface
    {
        $redirect = $this->authBaseUrl . self::DEVICE_CODE_ENDPOINT;
        $session = $this->session;
        $scopeString = $session->get('scopes', '');

        $scopesList = explode(' ', (string) $scopeString);
        $offline_requested = false;
        $scopes = [];

        foreach ($scopesList as $scope) {
            if ($scope !== self::OFFLINE_ACCESS_SCOPE) {
                $scopes[] = $scope;
            } else {
                $offline_requested = true;
            }
        }

        $offline_access_date = (new DateTimeImmutable())->add(new DateInterval(self::GRANT_TYPE_REFRESH_TOKEN_TTL))->format("Y-m-d");
        $claims = $session->get('claims', []);

        $clientId = $session->get('client_id', '');
        if (!is_string($clientId) || $clientId === '') {
            $this->logger->error('scopeAuthorizeConfirm() session client_id was missing when it should not have been');
            return $this->renderTwigPage(
                'oauth2/authorize/scopes-authorize',
                'error/general_http_error.html.twig',
                ['statusCode' => Response::HTTP_BAD_REQUEST]
            );
        }

        $client = $this->getClientRepository()->getClientEntity($clientId);
        if ($client === false) {
            $this->logger->error(
                'scopeAuthorizeConfirm() session client_id was not found in oauth_clients',
                ['client_id' => $clientId]
            );
            return $this->renderTwigPage(
                'oauth2/authorize/scopes-authorize',
                'error/general_http_error.html.twig',
                ['statusCode' => Response::HTTP_BAD_REQUEST]
            );
        }

        $uuidToUser = $this->getUuidUserAccount($session->get('user_id', ''));
        $userRole = $uuidToUser->getUserRole();
        $userAccount = $uuidToUser->getUserAccount();
        $scopeString ??= "";
        $userRole ??= UuidUserAccount::USER_ROLE_PATIENT;

        // Only offer what the client is registered for. finalizeScopes() would drop anything else
        // after the user approved it, so showing it here only misleads the user.
        $scopes = $this->filterScopesToClientRegistration($scopes, $client);

        // Parse and structure scopes with granular permissions
        $scopeRepository = $this->getScopeRepository($session);
        $structuredScopes = $this->buildConsentCards($scopes);

        $otherScopes = [];
        $hiddenScopes = [];
        // OpenID Connect identity scopes (profile, email, phone, ...) are presented in the
        // "Identity Information Requested" column rather than as scope checkboxes, and are
        // posted back as hidden scopes so the grant matches what the user was shown.
        $requiredSmartScopes = $scopeRepository->fhirRequiredSmartScopes();
        $identityClaimScopes = array_values(array_filter(
            $scopeRepository->getServerScopeList()->getOpenIDConnectScopes(),
            static fn(mixed $identityScope): bool => is_string($identityScope) && !in_array($identityScope, $requiredSmartScopes, true)
        ));

        foreach ($scopes as $scope) {
            if ($scope === '' || $this->isConsentCardScope($scope, $structuredScopes)) {
                continue; // rendered as a resource card
            }
            if (in_array($scope, $identityClaimScopes, true)) {
                $hiddenScopes[] = $scope;
                continue;
            }
            if (!ScopeConsentResolver::hasSupportedConstraint($scope)) {
                // a constraint the user cannot see or toggle is not offered (and never granted)
                $this->logger->debug('scopeAuthorizeConfirm() scope with unsupported constraint not offered', ['scope' => $scope]);
                continue;
            }
            if ($scope == 'openid') {
                $hiddenScopes[] = $scope;
                continue;
            }
            // Everything else -- fhirUser, launch, api:*, and operation scopes such as
            // patient/DocumentReference.$docref or system/*.$export -- is an individual checkbox.
            try {
                $description = $scopeRepository->lookupDescriptionForScope($scope);
            } catch (\InvalidArgumentException $exception) {
                $this->logger->debug('scopeAuthorizeConfirm() no description for scope', ['scope' => $scope, 'exception' => $exception]);
                $description = '';
            }
            $otherScopes[$scope] = $description !== '' ? $description : $scope;
        }

        // Process claims
        $updatedClaims = [];
        foreach ($claims as $key => $value) {
            $key_n = explode('_', (string) $key);
            if (stripos((string) $scopeString, $key_n[0]) === false) {
                continue;
            }
            if (in_array($value, [1, '1', true], true)) {
                $value = 'True';
            }
            $updatedKey = $key;
            if ($key != 'fhirUser') {
                $updatedKey = ucwords(str_replace("_", " ", $key));
            }
            $updatedClaims[$updatedKey] = $value;
        }

        $twigVars = [
            'redirect' => $redirect
            ,'client' => $client
            ,'otherScopes' => $otherScopes
            ,'structuredScopes' => $structuredScopes  // New structured data
            ,'hiddenScopes' => $hiddenScopes
            ,'claims' => $updatedClaims
            ,'userAccount' => $userAccount
            ,'offlineRequested' => $offline_requested
            ,'offline_access_date' => $offline_access_date
            ,'csrfToken' => CsrfUtils::collectCsrfToken($session, 'oauth2')
        ];

        return $this->renderTwigPage('oauth2/authorize/scopes-authorize', "oauth2/scope-authorize.html.twig", $twigVars);
    }

// ============================================================================
// AI-GENERATED CODE END
// ============================================================================


    /**
     * Checks if we are in a SMART authorization endpoint
     */
    public function isSMARTAuthorizationEndPoint($end_point): bool
    {
        return $this->getSmartAuthController()->isValidRoute($end_point);
    }

    /**
     * Route handler for any SMART authorization contexts that we need for OpenEMR
     */
    public function dispatchSMARTAuthorizationEndpoint($end_point, HttpRestRequest $request): ResponseInterface
    {
        return $this->getSmartAuthController()->dispatchRoute($end_point, $request);
    }

    private function verifyLogin(string|int|float|bool|null $username, #[\SensitiveParameter] string|int|float|bool|null $password, string|int|float|bool|null $email = '', string $type = 'api'): bool
    {
        $session = $this->session;

        // Clear any captured values from a previous attempt.
        $session->remove('user_uuid');
        $session->remove('user_identity_type');
        $session->remove('user_token_version');

        // Capture user_token_version before password verification,
        // so any revocation during this request invalidates token issuance.
        // Staff users are looked up in the users table; patient users via
        // patient_access_onsite.portal_login_username → patient_data.
        $isPatient = ($type === 'portal-api');
        $authType = $isPatient ? 'portal-api' : 'api';

        $userUuid = null;
        $identityType = $isPatient ? 'patient' : 'staff';
        $userTokenVersion = null;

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
                'SELECT id, uuid, user_token_version FROM users WHERE BINARY username = ?',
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
                        'SELECT uuid, user_token_version FROM ' . $table . ' WHERE BINARY username = ?',
                        [$username],
                        false
                    );
                    $uuid = $uuidRow['uuid'] ?? null;
                }
            }
            if ($uuid !== null && $uuid !== '') {
                $userUuid = UuidRegistry::uuidToString($uuid);
                if (!$isPatient) {
                    $userTokenVersion = ClientTokenVersionGuard::fromColumn($uuidRow['user_token_version'] ?? null);
                }
            }
            // If no row or uuid still NULL after creation, fall through -
            // password check below will handle it.
        }

        $auth = new AuthUtils($authType);
        $is_true = $auth->confirmPassword($username, $password, $email);
        if (!$is_true) {
            $this->logger->debug("AuthorizationController->verifyLogin() login attempt failed", ['username' => $username, 'email' => $email, 'type' => $type]);
            return false;
        }

        // Password verified — store captured values in the session for use at token-save time.
        if ($userUuid !== null) {
            $session->set('user_uuid', $userUuid);
            $session->set('user_identity_type', $identityType);
            if (!$isPatient) {
                $session->set('user_token_version', $userTokenVersion);
            }
        }

        $this->logger->debug("AuthorizationController->verifyLogin() login attempt passed", ['username' => $username, 'email' => $email, 'type' => $type]);
        $userId = $auth->getUserId();
        $this->logger->debug("AuthorizationController->verifyLogin() getUserId", ['username' => $username, 'userId' => $userId, 'email' => $email, 'type' => $type]);
        if ($type === 'api' && $auth->oauthSignInNeedsPasswordChange(is_string($username) ? $username : null)) {
            // The temporary password from an administrator's reset grants
            // nothing until the user picks a new one in OpenEMR.
            $this->logger->info('AuthorizationController->verifyLogin() refused: the user must change their password first', ['userId' => $userId]);
            return false;
        }
        if (isset($userId) && $this->userId = $userId) {
            // Hold the identity in the controller only. The OAuth session's
            // user_id is set later in userLogin(), after any required MFA
            // step has completed, so that an intermediate return (MFA form
            // render, wrong MFA code, MFA exception) does not leave an
            // authenticated identity on the session.
            $this->logger->debug("AuthorizationController->verifyLogin() user login", [
                'user_id_pending' => $this->userId,
                'username' => $username, 'email' => $email, 'type' => $type,
            ]);
            return true;
        }
        if ($id = $auth->getPatientId()) {
            $puuid = $this->getUserUuid($id, 'patient');
            // TODO: @adunsulag check with @sjpadgett on where this user_id is even used as we are assigning it to be a uuid
            $this->session->set('user_id', $puuid);
            $this->logger->debug("AuthorizationController->verifyLogin() patient login", ['pid' => $session->get('user_id')
                , 'username' => $username, 'email' => $email, 'type' => $type]);
            $this->session->set('pid', $id);
            $this->session->set('puuid', $puuid);
            return true;
        }

        return false;
    }

    protected function getUserUuid($userId, $userRole): string
    {
        if (!is_int($userId) && !is_string($userId)) {
            return '';
        }
        switch ($userRole) {
            case 'users':
                UuidRegistry::createMissingUuidForRow('users', 'id', $userId);
                $account_sql = "SELECT `uuid` FROM `users` WHERE `id` = ?";
                break;
            case 'patient':
                UuidRegistry::createMissingUuidForRow('patient_data', 'pid', $userId);
                $account_sql = "SELECT `uuid` FROM `patient_data` WHERE `pid` = ?";
                break;
            default:
                return '';
        }
        $id = sqlQueryNoLog($account_sql, [$userId])['uuid'];

        return UuidRegistry::uuidToString($id);
    }

    /**
     * Note this corresponds with the /auth/code endpoint
     */
    public function authorizeUser(HttpRestRequest $request): ResponseInterface
    {
        $response = $this->createServerResponse();
        $requestData = $this->session->get('authRequestSerial', $this->authRequestSerial);
        if (!is_string($requestData) || trim($requestData) === '') {
            $this->logger->warning('authorizeUser() ignored a consent submission without an authorization request');
            return $response->withStatus(Response::HTTP_NO_CONTENT);
        }

        $authRequest = $this->deserializeUserSession();
        // The client restored by deserializeUserSession() carries no registration, so look it up.
        // It can have been deleted or disabled since the consent page was shown; say so plainly
        // rather than issuing a code no token request could redeem.
        $clientId = $authRequest->getClient()->getIdentifier();
        $registeredClient = $this->getClientRepository()->getClientEntity($clientId);
        if ($registeredClient === false || !$registeredClient->isEnabled()) {
            $this->logger->error(
                'authorizeUser() client is no longer registered or enabled',
                ['client_id' => $clientId]
            );
            $this->session->invalidate();
            return $this->renderTwigPage(
                'oauth2/authorize/scopes-authorize',
                'error/general_http_error.html.twig',
                ['statusCode' => Response::HTTP_BAD_REQUEST]
            );
        }
        // Both consent-form controls carry the form's CSRF token; check it before acting on either.
        // Read through all() so an array value is rejected here instead of InputBag::get() throwing.
        $csrfToken = $request->request->all()['csrf_token_form'] ?? null;
        if (!is_string($csrfToken) || !CsrfUtils::verifyCsrfToken($csrfToken, $this->session, 'oauth2')) {
            CsrfUtils::csrfViolation(toScreen: false);
            return $this->rejectConsentSubmission();
        }
        // A deny submission wins over proceed, so a form carrying both never issues a code.
        if ($request->request->has('deny')) {
            return $this->denyAuthorizationRequest($authRequest, $response);
        }
        // Only the Authorize control (proceed) issues a code.
        if (!$request->request->has('proceed')) {
            $this->logger->warning('authorizeUser() consent submission carried neither proceed nor deny', ['client_id' => $clientId]);
            return $this->rejectConsentSubmission();
        }
        try {
            $authRequest = $this->updateAuthRequestWithUserApprovedScopes(
                $authRequest,
                $this->resolveUserApprovedScopes($authRequest, $request, $registeredClient)
            );
            $include_refresh_token = $this->shouldIncludeRefreshTokenForScopes($authRequest->getScopes());
            $server = $this->getAuthorizationServer($this->getScopeRepository($this->session), $include_refresh_token);

            $sessionUserId = $this->session->get('user_id');
            if (!is_string($sessionUserId) || $sessionUserId === '') {
                $this->logger->error(
                    'AuthorizationController->authorizeUser() session user_id missing or invalid',
                    ['type' => get_debug_type($sessionUserId)],
                );
                throw OAuthServerException::serverError('Failed authorization due to missing session state.');
            }
            $user = $this->getUserRepository()->getUserEntityByIdentifier($sessionUserId);
            $authRequest->setUser($user);
            $authRequest->setAuthorizationApproved(true);
            $result = $server->completeAuthorizationRequest($authRequest, $response);
            $redirect = $result->getHeader('Location')[0];
            $authorization = parse_url($redirect, PHP_URL_QUERY);
            // stash appropriate session for token endpoint.
            $this->session->remove('authRequestSerial');
            $this->authRequestSerial = '';
            $this->session->remove('claims');
            $csrf_private_key = $this->session->get('csrf_private_key'); // switcheroo so this does not end up in the session cache
            $this->session->remove('csrf_private_key');
            $session_cache = Json::encode($this->session->all());
            $this->session->set('csrf_private_key', $csrf_private_key);
            unset($csrf_private_key);
            $code = [];
            // parse scope as also a query param if needed
            parse_str($authorization, $code);
            $code = $code["code"];
            if (!is_string($code) || $code === '') {
                throw OAuthServerException::serverError("Failed authorization due to missing data.");
            }
            if (
                !$this->saveTrustedUser(
                    $this->session->get('client_id'),
                    $this->session->get('user_id'),
                    $this->session->get('scopes'),
                    $this->session->get('persist_login'),
                    $code,
                    $session_cache
                )
            ) {
                $this->logger->error("AuthorizationController::authorizeUser() failed to save trusted user session");
                throw OAuthServerException::serverError("Failed authorization due to internal server error.");
            }
            // Return the HTTP redirect response. Redirect is to client callback.
            $this->logger->debug("AuthorizationController->authorizeUser() sending server response");
            $this->session->invalidate();
            return $result;
        } catch (OAuthServerException $exception) {
            $this->logger->error('AuthorizationController->authorizeUser() OAuthServerException', ['exception' => $exception]);
            $this->session->invalidate();
            return $exception->generateHttpResponse($response);
        } catch (\Throwable $exception) {
            $this->logger->error('AuthorizationController->authorizeUser() unexpected exception', ['exception' => $exception]);
            $this->session->invalidate();
            return $this->createUnexpectedServerErrorResponse($response);
        }
    }

    /**
     * The user declined on the consent page. RFC 6749 §4.1.2.1: send the user agent back to the
     * client's redirect_uri with error=access_denied and the original state, and issue no code.
     */
    private function denyAuthorizationRequest(
        AuthorizationRequest $authRequest,
        ResponseInterface $response
    ): ResponseInterface {
        $clientId = $authRequest->getClient()->getIdentifier();
        $this->session->invalidate();
        $this->logger->info('authorizeUser() user denied the authorization request', ['client_id' => $clientId]);

        $deniedRedirectUri = $authRequest->getRedirectUri() ?? $authRequest->getClient()->getRedirectUri();
        if (is_array($deniedRedirectUri)) {
            $deniedRedirectUri = $deniedRedirectUri[0] ?? null;
        }
        if (!is_string($deniedRedirectUri) || $deniedRedirectUri === '') {
            $this->logger->error('authorizeUser() denied request has no redirect_uri', ['client_id' => $clientId]);
            return $this->rejectConsentSubmission();
        }

        $query = ['state' => $authRequest->getState()];
        $exception = OAuthServerException::accessDenied(
            'The user denied the request',
            $deniedRedirectUri . (str_contains($deniedRedirectUri, '?') ? '&' : '?') . http_build_query($query)
        );
        return $exception->generateHttpResponse($response);
    }

    /**
     * End the authorization request and answer a consent submission that cannot be acted on
     * with a 400 error page. No code is issued and the user agent is not redirected.
     */
    private function rejectConsentSubmission(): ResponseInterface
    {
        $this->session->invalidate();
        return $this->renderTwigPage(
            'oauth2/authorize/scopes-authorize',
            'error/general_http_error.html.twig',
            ['statusCode' => Response::HTTP_BAD_REQUEST]
        )->withStatus(Response::HTTP_BAD_REQUEST);
    }

    /**
     * @param ScopeEntityInterface[] $scopes
     */
    private function shouldIncludeRefreshTokenForScopes(array $scopes): bool
    {
        foreach ($scopes as $scope) {
            if ($scope->getIdentifier() == self::OFFLINE_ACCESS_SCOPE) {
                return true;
            }
        }
        return false;
    }

    /**
     * Rebuild the consent cards from the validated auth request exactly as scopeAuthorizeConfirm()
     * rendered them, then intersect each requested scope with the user's checkbox choices.
     *
     * @return list<string>
     */
    private function resolveUserApprovedScopes(AuthorizationRequest $authRequest, HttpRestRequest $request, ClientEntity $registeredClient): array
    {
        $requested = array_values(array_map(
            static fn(ScopeEntityInterface $scope): string => $scope->getIdentifier(),
            $authRequest->getScopes()
        ));
        // Filter against the registered client, exactly as the consent page did; the client on
        // the restored auth request carries no registered scopes (they are not serialized).
        $requested = $this->filterScopesToClientRegistration($requested, $registeredClient);

        return (new ScopeConsentResolver())->resolve(
            $requested,
            $this->buildConsentCards($requested),
            $request->request->all('scope'),
            $request->request->all('grant')
        );
    }

    /**
     * @param list<string> $scopes
     * @return array<array-key, mixed>
     */
    private function buildConsentCards(array $scopes): array
    {
        return (new ScopePermissionParser())->parseScopes($scopes);
    }

    /**
     * @param array<array-key, mixed> $structuredScopes
     */
    private function isConsentCardScope(string $scope, array $structuredScopes): bool
    {
        try {
            $entity = ScopeEntity::createFromString($scope);
        } catch (\InvalidArgumentException) {
            return false;
        }
        return $entity->isResourcePermissionScope()
            && array_key_exists(($entity->getContext() ?? '') . '-' . ($entity->getResource() ?? ''), $structuredScopes);
    }

    /**
     * Drop resource permission scopes the client is not registered for (fails closed when the
     * client or its registration is missing). See ScopeConsentResolver::filterToClientRegistration().
     *
     * @param list<string> $scopes
     * @return list<string>
     */
    private function filterScopesToClientRegistration(array $scopes, ?ClientEntity $client): array
    {
        $registeredScopes = $client?->getScopes();
        $registered = is_array($registeredScopes) ? array_values(array_filter($registeredScopes, is_string(...))) : [];
        $filtered = (new ScopeConsentResolver())->filterToClientRegistration($scopes, $registered);
        $dropped = array_values(array_diff($scopes, $filtered));
        if ($dropped !== []) {
            $this->logger->debug('Requested scopes are not in the client registration and were not offered', ['scopes' => $dropped]);
        }
        return $filtered;
    }

    /**
     * @param array<mixed> $approvedScopes
     */
    private function updateAuthRequestWithUserApprovedScopes(AuthorizationRequest $request, array $approvedScopes): AuthorizationRequest
    {
        $this->logger->debug(
            "AuthorizationController->updateAuthRequestWithUserApprovedScopes() attempting to update auth request with user approved scopes",
            ['userApprovedScopes' => $approvedScopes ]
        );
        // the request scopes are just the straight up identifier and not our more complex ScopeEntity so we can't use
        // them directly for validation.
        $requestScopeIdentifiers = array_map(fn(ScopeEntityInterface $scope) => $scope->getIdentifier(), $request->getScopes());
        $scopeUpdates = [];
        $scopeValidatorArray = $this->getScopeRepository($this->session)->buildScopeValidatorArray($requestScopeIdentifiers);
        foreach ($approvedScopes as $scope) {
            try {
                $approvedScopeEntity = ScopeEntity::createFromString($scope);
                $lookupKey = $approvedScopeEntity->getScopeLookupKey();
                if (
                    isset($scopeValidatorArray[$lookupKey])
                    && $scopeValidatorArray[$lookupKey]->grantsScope($approvedScopeEntity)
                ) {
                    $scopeUpdates[] = $approvedScopeEntity;
                }
            } catch (\Throwable $e) {
                $this->logger->error(
                    "AuthorizationController->updateAuthRequestWithUserApprovedScopes() Exception occurred while processing approved scopes",
                    ["message" => $e->getMessage(), 'trace' => $e->getTraceAsString()]
                );
            }
        }
        $this->logger->debug(
            "AuthorizationController->updateAuthRequestWithUserApprovedScopes() replaced request scopes with user approved scopes",
            ['updatedScopes' => $scopeUpdates]
        );
        // set the approved scopes back onto the request
        $request->setScopes($scopeUpdates);
        return $request;
    }

    private function deserializeUserSession(): AuthorizationRequest
    {
        $authRequest = new AuthorizationRequest();
        try {
            $requestData = $this->session->get('authRequestSerial', $this->authRequestSerial);
            $restore = json_decode(is_string($requestData) ? $requestData : '', true);
            $outer = $restore['outer'];
            $client = $restore['client'];
            $scoped = $restore['scopes'];
            $authRequest->setGrantTypeId($outer['grantTypeId']);
            $e = new ClientEntity();
            $e->setName($client['name']);
            $e->setRedirectUri($client['redirectUri']);
            $e->setIdentifier($client['identifier']);
            $e->setIsConfidential($client['isConfidential']);
            $authRequest->setClient($e);
            $scopes = [];
            foreach ($scoped as $scope) {
                $s = new ScopeEntity();
                $s->setIdentifier($scope);
                $scopes[] = $s;
            }
            $authRequest->setScopes($scopes);
            $authRequest->setAuthorizationApproved($outer['authorizationApproved']);
            $authRequest->setRedirectUri($outer['redirectUri']);
            $authRequest->setState($outer['state']);
            $authRequest->setCodeChallenge($outer['codeChallenge']);
            $authRequest->setCodeChallengeMethod($outer['codeChallengeMethod']);
        } catch (\Throwable $e) {
            $this->logger->error(
                "AuthorizationController->deserializeUserSession() failed to restore authorization request from session",
                ['exception' => $e]
            );
            // Preserve the existing empty AuthorizationRequest error flow without exposing exception details to the client.
        }

        return $authRequest;
    }

    /**
     * Note this corresponds with the /token endpoint
     */
    public function oauthAuthorizeToken(HttpRestRequest $request): ResponseInterface
    {
        $this->logger->debug("AuthorizationController->oauthAuthorizeToken() starting request");
        $response = $this->createServerResponse();

        if ($request->getMethod() === 'OPTIONS') {
            // nothing to do here, just return
            return $response->withStatus(Response::HTTP_OK);
        }

        // authorization code which is normally only sent for new tokens
        // by the authorization grant flow.
        $code = $request->getParsedBody()['code'] ?? null;
        // RFC 6749 §4: grant_type is REQUIRED on the token endpoint. Without
        // it, assigning to the typed string $grantType property below throws
        // TypeError and bubbles out as an HTTP 500, which both leaks a
        // framework-level failure to the client and bypasses the standard
        // OAuth2 error-response contract. Convert the missing-input case
        // into the RFC-mandated invalid_request response here.
        $grantTypeInput = $request->getParsedBody()['grant_type'] ?? null;
        if (!is_string($grantTypeInput) || $grantTypeInput === '') {
            return (new OAuthServerException(
                'The grant_type parameter is required',
                3,
                'invalid_request',
                Response::HTTP_BAD_REQUEST
            ))->generateHttpResponse($response);
        }
        // grantType could be authorization_code, password or refresh_token.
        $this->grantType = $grantTypeInput;
        $this->logger->debug("AuthorizationController->oauthAuthorizeToken() grant type received", ['grant_type' => $this->grantType]);
        if ($this->grantType === 'authorization_code') {
            // re-populate from saved session cache populated in authorizeUser().
            $ssbc = $this->sessionUserByCode($code);
            if (!empty($ssbc)) {
                $cacheData = $ssbc['session_cache'] ?? null;
                $sessionCache = json_decode(is_string($cacheData) ? $cacheData : '{}', true);
                $this->session->replace(is_array($sessionCache) ? $sessionCache : []);
            } else {
                // TODO: @adunsulag should we throw an exception here?
            }

            $this->logger->debug(
                'AuthorizationController->oauthAuthorizeToken() restored session user from code',
                OAuthLogContext::forSession($this->session),
            );

            // Capture the user_token_version that was read at sign-in (before password
            // confirmation) and stored in the OAuth session. This is checked at token
            // save time to reject tokens issued after a user-wide revocation.
            // Note: capture() is called inside the try block below so a missing or
            // null identity produces invalid_grant (HTTP 400) instead of a TypeError
            // escaping as HTTP 500.
        }
        $leagueRequest = $this->convertHttpRestRequestToServerRequest($request);
        // TODO: explore why we create the request again...
        if ($this->grantType === 'refresh_token') {
            $leagueRequest = $this->createServerRequest();
        }
        // Finally time to init the server.
        $server = $this->getAuthorizationServer($this->getScopeRepository($this->session));
        try {
            if (($this->grantType === 'authorization_code') && empty($this->session->get('csrf'))) {
                // the saved session was not populated as expected
                $this->logger->error("AuthorizationController->oauthAuthorizeToken() CSRF check failed");
                throw new OAuthServerException('Bad request', 0, 'invalid_request', Response::HTTP_BAD_REQUEST);
            }
            // For authorization_code grants, the capture was set above from the session.
            // If capture is missing (e.g. session restored without identity), fail closed
            // with invalid_grant (HTTP 400) rather than letting runUnlessRevoked() throw
            // an unhandled LogicException that would surface as HTTP 500.
            if ($this->grantType === 'authorization_code') {
                $userUuid = $this->session->get('user_uuid');
                $identityType = $this->session->get('user_identity_type');
                $userTokenVersion = $this->session->get('user_token_version');
                if (!is_string($userUuid) || !is_string($identityType)) {
                    throw OAuthServerException::invalidGrant('No user capture in session; authentication required');
                }
                UserTokenVersionGuard::capture($userUuid, $identityType, is_numeric($userTokenVersion) ? (int) $userTokenVersion : null);
            }
            $result = $server->respondToAccessTokenRequest($leagueRequest, $response);
            // save a password trusted user
            if ($this->grantType === self::GRANT_TYPE_PASSWORD) {
                $this->saveTrustedUserForPasswordGrant($request, $result);
            }
            $this->logger->debug("AuthorizationController->oauthAuthorizeToken() responded to access token request");
            $this->session->invalidate();
            return $result;
        } catch (OAuthServerException $exception) {
            $this->logger->debug(
                "AuthorizationController->oauthAuthorizeToken() OAuthServerException occurred",
                ["hint" => $exception->getHint(), "message" => $exception->getMessage(), "stack" => $exception->getTraceAsString()]
            );
            $this->session->invalidate();
            return $exception->generateHttpResponse($response);
        } catch (\Throwable $exception) {
            $this->logger->error('AuthorizationController->oauthAuthorizeToken() unexpected exception', ['exception' => $exception]);
            $this->session->invalidate();
            return $this->createUnexpectedServerErrorResponse($response);
        }
    }

    /**
     * Respond to an unexpected failure with the OAuth2 `server_error` shape.
     * Exception messages can carry SQL fragments, file paths, or other internal detail,
     * so they go to the log and never to the client.
     */
    private function createUnexpectedServerErrorResponse(ResponseInterface $response): ResponseInterface
    {
        $body = $response->getBody();
        $body->write(Json::encode([
            'error' => 'server_error',
            'error_description' => 'An unexpected server error occurred processing the request.',
        ]));
        return $response
            ->withStatus(Response::HTTP_INTERNAL_SERVER_ERROR)
            ->withHeader('Content-Type', 'application/json')
            ->withBody($body);
    }

    public function trustedUser($clientId, $userId): array|false
    {
        return $this->trustedUserService->getTrustedUser($clientId, $userId);
    }

    public function sessionUserByCode($code): array|false
    {
        return $this->trustedUserService->getTrustedUserByCode($code);
    }

    public function saveTrustedUser($clientId, $userId, $scope, $persist, $code = '', $session = '', $grant = 'authorization_code'): bool
    {
        try {
            $id = $this->trustedUserService->saveTrustedUser($clientId, $userId, $scope, $persist, $code, $session, $grant);
            if (empty($id)) {
                $this->logger->error("AuthorizationController::saveTrustedUser() failed to save trusted user");
                return false;
            }
            return true;
        } catch (\Throwable $e) {
            $this->logger->error("AuthorizationController->saveTrustedUser() Exception occurred while saving trusted user", ['exception' => $e]);
            return false;
        }
    }

    public function decodeToken($token)
    {
        return json_decode(HttpUtils::base64url_decode($token), true);
    }

    /**
     * Parses an OIDC id_token_hint, verifies its signature against the
     * server's OAuth2 public key, verifies the issuer matches this
     * server's auth-base URL, and returns the full claims array.
     *
     * @param non-empty-string $idToken
     * @return array<string, mixed>
     * @throws OAuthServerException
     */
    private function parseAndVerifyIdTokenHint(string $idToken): array
    {
        try {
            $token = (new JwtParser(new JoseEncoder()))->parse($idToken);
        } catch (\Throwable $e) {
            $this->logger->debug(
                'AuthorizationController->parseAndVerifyIdTokenHint() parse failure',
                ['error' => $e->getMessage()]
            );
            throw new OAuthServerException(
                'Id token hint could not be parsed',
                0,
                'invalid_request',
                Response::HTTP_BAD_REQUEST
            );
        }
        if (!$token instanceof UnencryptedToken) {
            throw new OAuthServerException(
                'Id token hint has an unsupported shape',
                0,
                'invalid_request',
                Response::HTTP_BAD_REQUEST
            );
        }
        $publicKeyContents = file_get_contents($this->publicKey);
        if (!is_string($publicKeyContents) || $publicKeyContents === '') {
            $this->logger->error(
                'AuthorizationController->parseAndVerifyIdTokenHint() OAuth2 public key not readable',
                ['path' => $this->publicKey]
            );
            throw new OAuthServerException(
                'Id token hint cannot be verified',
                0,
                'invalid_request',
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
        try {
            (new JwtValidator())->assert(
                $token,
                new SignedWith(new RsaSha256Signer(), InMemory::plainText($publicKeyContents)),
                new IssuedBy($this->authBaseFullUrl),
            );
        } catch (RequiredConstraintsViolated $e) {
            $this->logger->debug(
                'AuthorizationController->parseAndVerifyIdTokenHint() constraint violation',
                ['violations' => array_map(static fn ($v): string => (string) $v, $e->violations())]
            );
            throw new OAuthServerException(
                'Id token hint failed verification',
                0,
                'invalid_request',
                Response::HTTP_BAD_REQUEST
            );
        }
        return $token->claims()->all();
    }

    public function userSessionLogout(HttpRestRequest $request): ResponseInterface
    {
        $message = '';
        $response = $this->createServerResponse();
        $client_id = '';
        try {
            $id_token = $request->query->get('id_token_hint', '');
            if (empty($id_token)) {
                throw new OAuthServerException('Id token missing from request', 0, 'invalid_request', Response::HTTP_BAD_REQUEST);
            }
            $post_logout_url = $request->query->get('post_logout_redirect_uri', '');
            $state = $request->query->get('state', '');

            // Parse the id_token_hint via the same JWT library the issuing path
            // uses (OEIdTokenResponse signs with Rsa\Sha256). Reject the
            // hint if the signature doesn't match the server's OAuth2 public
            // key or if the issuer does not match this server's auth-base URL.
            // Expiration is deliberately not enforced: OIDC RP-Initiated
            // Logout §4 permits a hint whose id_token has already expired.
            $id_payload = $this->parseAndVerifyIdTokenHint($id_token);

            // The verified parser may deliver `aud` as either a string or
            // a single-element array per JWT serialization choices; the
            // raw json_decode call this replaced produced a string. Normalize.
            $aud = $id_payload['aud'] ?? null;
            if (is_string($aud)) {
                $client_id = $aud;
            } elseif (is_array($aud) && isset($aud[0]) && is_string($aud[0])) {
                $client_id = $aud[0];
            } else {
                $client_id = '';
            }
            $user = $id_payload['sub'];
            $id_nonce = $id_payload['nonce'] ?? '';
            $trustedUser = $this->trustedUser($client_id, $user);
            if (empty($trustedUser['id'])) {
                $message = xlt("You are currently not signed in.");
                $redirectResponse = $this->buildLogoutRedirectIfAllowlisted($client_id, $post_logout_url, $state);
                if ($redirectResponse !== null) {
                    $this->session->invalidate();
                    return $redirectResponse;
                }
                $this->session->invalidate();
                throw new HttpException(Response::HTTP_UNAUTHORIZED, $message);
            }
            $cacheData = $trustedUser['session_cache'] ?? null;
            $session_nonce = (json_decode(is_string($cacheData) ? $cacheData : '{}', true)['nonce']) ?? '';
            // this should be enough to confirm valid id
            if ($session_nonce !== $id_nonce) {
                throw new OAuthServerException('Id token not issued from this server', 0, 'invalid_request', Response::HTTP_BAD_REQUEST);
            }
            // clear the users session
            $this->trustedUserService->deleteTrustedUserById($trustedUser['id']);
            $redirectResponse = $this->buildLogoutRedirectIfAllowlisted($client_id, $post_logout_url, $state);
            if ($redirectResponse !== null) {
                $this->session->invalidate();
                return $redirectResponse;
            }
            $message = xlt("You have been signed out. Thank you.");
            $this->session->invalidate();
            $factory = new Psr17Factory();
            return $factory->createResponse(Response::HTTP_OK)
                ->withHeader("Content-Type", "text/plain; charset=UTF-8")
                ->withBody($factory->createStream($message));
        } catch (OAuthServerException $exception) {
            $this->logger->error("OAuth error for client {client_id}: " . $exception->getMessage(), ['client_id' => $client_id]);
            $this->session->invalidate();
            return $exception->generateHttpResponse($response);
        }
    }

    private function buildLogoutRedirectIfAllowlisted(string $client_id, string $post_logout_url, string $state): ?ResponseInterface
    {
        if ($post_logout_url === '') {
            return null;
        }
        $client = QueryUtils::querySingleRow(
            "SELECT logout_redirect_uris FROM `oauth_clients` WHERE `client_id` = ?",
            [$client_id],
            false
        );
        $stored = is_array($client) ? ($client['logout_redirect_uris'] ?? '') : '';
        $registeredUris = is_string($stored) ? explode('|', $stored) : [];
        if (!in_array($post_logout_url, $registeredUris, true)) {
            return null;
        }
        $location = $post_logout_url;
        if ($state !== '') {
            $stateQuery = http_build_query(['state' => $state], '', '&', PHP_QUERY_RFC3986);
            $separator = str_contains($post_logout_url, '?') ? '&' : '?';
            $location .= $separator . $stateQuery;
        }
        return (new Psr17Factory())->createResponse(Response::HTTP_TEMPORARY_REDIRECT)
            ->withHeader('Location', $location);
    }

    public function tokenIntrospection(HttpRestRequest $request): ResponseInterface
    {
        $tokenRestController = new TokenIntrospectionRestController($this->globalsBag, $this->clock);
        $tokenRestController->setServerConfig($this->getServerConfig());
        $tokenRestController->setRefreshTokenRepository($this->getRefreshTokenRepository());
        $tokenRestController->setCryptoGen($this->cryptoGen);
        $tokenRestController->setClientRepository($this->getClientRepository());
        $tokenRestController->setLogger($this->logger);
        $tokenRestController->setAccessTokenRepository($this->getTokenRepository());
        return $tokenRestController->postAction($request);
    }

    /**
     * Returns the path prefix that the token authorization endpoint is on.
     */
    public static function getTokenPath(): string
    {
        return "/token";
    }

    /**
     * Returns the authentication server manage url
     */
    public function getManageUrl(): string
    {
        return $this->authBaseFullUrl . self::getManagePath();
    }

    /**
     * Returns the path prefix that the manage token authorization endpoint is on.
     */
    public static function getManagePath(): string
    {
        return "/manage";
    }

    /**
     * Returns the path prefix that the authorization endpoint is on.
     */
    public static function getAuthorizePath(): string
    {
        return "/authorize";
    }

    /**
     * Returns the path prefix that the registration endpoint is on.
     */
    public static function getRegistrationPath(): string
    {
        return "/registration";
    }

    /**
     * Returns the path prefix that the introspection endpoint is on.
     */
    public static function getIntrospectionPath(): string
    {
        return "/introspect";
    }

    /**
     * @return non-empty-string
     */
    public static function getAuthBaseFullURL(OEGlobalsBag $globalsBag, SessionInterface $session): string
    {
        $baseUrl = $globalsBag->getWebRoot() . '/oauth2/' . $session->get('site_id', 'default');
        // collect full url and issuing url by using 'site_addr_oath' global
        return $globalsBag->get('site_addr_oath', '') . $baseUrl;
    }

    /**
     * Given a password grant response, save the trusted user information to the database so password grant users
     * can proceed.
     *
     * @throws \JsonException
     */
    private function saveTrustedUserForPasswordGrant(HttpRestRequest $request, ResponseInterface $result): void
    {
        $body = $result->getBody();
        $body->rewind();
        // yep, even password grant gets one. could be useful.
        $code = Json::decode($body->getContents())['id_token'];
        $this->session->remove("csrf_private_key");
        $session_cache = Json::encode($this->session->all());
        $requestBody = $request->getParsedBody();
        $this->saveTrustedUser(
            $requestBody['client_id'] ?? '',
            $this->session->get('pass_user_id'),
            $requestBody['scope'] ?? '',
            0,
            $code,
            $session_cache,
            self::GRANT_TYPE_PASSWORD
        );
    }

    private function shouldSkipAuthorizationFlow(AuthorizationRequest $authRequest): bool
    {
        $skip = false;
        $client = $authRequest->getClient();
        // if don't allow our globals settings to allow skipping the authorization flow when inside an ehr launch
        // we just return false
        if ($this->globalsBag->getInt('oauth_ehr_launch_authorization_flow_skip', 0) !== 1) {
            $this->logger->debug("AuthorizationController->shouldSkipAuthorizationFlow() - oauth_ehr_launch_authorization_flow_skip not set, not skipping even though launch is present.");
            return false;
        }
        if ($client instanceof ClientEntity) {
            if ($client->shouldSkipEHRLaunchAuthorizationFlow()) {
                $this->logger->debug("AuthorizationController->shouldSkipAuthorizationFlow() - client is configured to skip authorization flow.");
                return true;
            }
        }
        return false;
    }

    /**
     * @return ResponseInterface
     * @throws \JsonException
     */
    private function processAuthorizeFlowForLaunch(AuthorizationRequest $authRequest, HttpRestRequest $request, ResponseInterface $response, string $userUuid)
    {
        $queryParams = $request->getQueryParams();
        $session = $request->getSession();
        if (empty($queryParams['autosubmit']) || $queryParams['autosubmit'] !== '1') {
            $this->logger->debug("AuthorizationController->processAuthorizeFlowForLaunch() - autosubmit not set, redirecting to autosubmit page.");
            // we are going to display a form here with a javascript to autosubmit this page so we can make our session
            // cookies on a first party domain to verify the user is logged in.  It requires a whole page load and it's
            // a slower approach but we can then rely on the session cookie as a first party domain.
            //  We can't rely on the session cookie from the launch endpoint because of third party browser blocking
            // we don't want to deal with storing the user information in the launch token as we don't want to have to
            // deal with the security implications of the launch token being hijacked/MITM.
            return $this->getSmartAuthController()->dispatchRoute(SMARTAuthorizationController::EHR_SMART_LAUNCH_AUTOSUBMIT, $request);
        }
        $this->logger->debug("AuthorizationController->processAuthorizeFlowForLaunch() - autosubmit set, processing authorization flow.");
        // if we have come back from an autosubmit we are going to check to see if we are logged in

        $launch = $request->getQueryParams()['launch'];
        $launchToken = SMARTLaunchToken::deserializeToken($launch);

        $client = $authRequest->getClient();
        // only authorize scopes specifically allowed by the client regardless of what is sent in the request
        $scopes = $client instanceof ClientEntity ? $client->getScopes() : [];
        $scopesById = array_combine($scopes, $scopes);
        $authRequest = $this->updateAuthRequestWithUserApprovedScopes($authRequest, $scopesById);
        $include_refresh_token = $this->shouldIncludeRefreshTokenForScopes($authRequest->getScopes());
        $server = $this->getAuthorizationServer($this->getScopeRepository($this->session), $include_refresh_token);

        // make sure we get our serialized session data
        $this->serializeUserSession($authRequest, $session);

        // Preserve the authorized staff identity and token version in the session
        // BEFORE taking the session snapshot, so the saved session cache includes
        // the capture values for code-exchange validation. Write to $this->session
        // (the same object whose snapshot is taken below), not $request->getSession().
        $this->session->set('user_uuid', $userUuid);
        $this->session->set('user_identity_type', 'staff');
        $versionRow = QueryUtils::querySingleRow(
            'SELECT user_token_version FROM users WHERE uuid = ?',
            [UuidRegistry::uuidToBytes($userUuid)],
            false
        );
        if (!is_array($versionRow)) {
            throw OAuthServerException::invalidGrant('EHR skip-login: user row not found for uuid ' . $userUuid);
        }
        $this->session->set('user_token_version', ClientTokenVersionGuard::fromColumn($versionRow['user_token_version'] ?? null));

        // EHR skip-login must not proceed without a capture. If the staff row or
        // its token version cannot be read, fail closed rather than issuing tokens
        // with no revocation baseline.
        if ($userUuid === '') {
            throw OAuthServerException::invalidGrant('EHR skip-login: no user identity captured');
        }

        $apiSession = $this->session->all();
        $user = $this->getUserRepository()->getUserEntityByIdentifier($userUuid);
        $authRequest->setUser($user);
        $authRequest->setAuthorizationApproved(true);
        $result = $server->completeAuthorizationRequest($authRequest, $response);
        $redirect = $result->getHeader('Location')[0];
        $authorization = parse_url($redirect, PHP_URL_QUERY);
        $code = [];
        // parse scope as also a query param if needed
        parse_str($authorization, $code);
        $code = $code["code"];
        $apiSession['launch'] = $launch;
        // Preserve patient context from the launch token in the skip-auth flow
        $patientUuid = $launchToken->getPatient();
        if ($patientUuid) {
            $apiSession['puuid'] = $patientUuid;
        }
        $apiSession['client_id'] = $client->getIdentifier();
        $apiSession['user_id'] = $userUuid;
        // scopes in the session are a single string.
        $apiSession['scopes'] = implode(" ", $scopes);
        $apiSession['persist_login'] = 0;
        unset($apiSession['csrf_private_key']);
        $session_cache = Json::encode($apiSession);
        // now we need to get our session user_id
        $this->saveTrustedUser($apiSession['client_id'], $apiSession['user_id'], $apiSession['scopes'], $apiSession['persist_login'], $code, $session_cache);

        $this->logger->debug("AuthorizationController->processAuthorizeFlowForLaunch() sending server response");
        $session->invalidate(); // invalidate the session so we don't have to worry about it
        return $result;
    }

    private function startTransaction(): void
    {
        QueryUtils::startTransaction();
        // we want to be able to commit this transaction separately from the main transaction
        // so we'll set this to true and then reset it after we commit
        $this->getDecisionSupportInterventionService()->setInNestedTransaction(true);
    }
    private function getDecisionSupportInterventionService(): DecisionSupportInterventionService
    {
        if (empty($this->dsiService)) {
            $dsiService = new DecisionSupportInterventionService();
            $this->dsiService = $dsiService;
        }
        return $this->dsiService;
    }

    private function commitTransaction(): void
    {
        QueryUtils::commitTransaction();
        $this->getDecisionSupportInterventionService()->setInNestedTransaction(false);
    }

    private function rollbackTransaction(): void
    {
        QueryUtils::rollbackTransaction();
        $this->getDecisionSupportInterventionService()->setInNestedTransaction(false);
    }

    private function createDecisionSupportInterventionServiceForType(string $clientId, string $clientName, int $dsiType, array $dsiSourceAttributes): void
    {
        $clientEntity = new ClientEntity();
        $clientEntity->setIdentifier($clientId);
        $clientEntity->setName($clientName);

        $dsiService = $this->getDecisionSupportInterventionService();
        $service = $dsiService->getEmptyService($dsiType);
        $service->setClient($clientEntity);
        // would be nice to do key => value but it limits the structure of the attributes
        // so we'll go with an array of objects here
        foreach ($dsiSourceAttributes as $attribute) {
            $fieldName = $attribute['name'] ?? "";
            $value = $attribute['value'] ?? "";
            if ($service->hasField($fieldName)) {
                $service->setFieldValue($fieldName, $value);
            }
        }
        // if user is logged in we want to track who the creator was
        // if not logged in, user id will be null as we don't have anything to track.
        $userId = $this->session->get('authUserID', null);
        $dsiService->updateService($service, $userId);
    }

    private function addDSIInformation(array &$params, array $client): void
    {
        $dsiService = $this->getDecisionSupportInterventionService();
        $dsiType = $client['dsi_type'] ?? ClientEntity::DSI_TYPE_NONE;
        $params['dsi_type'] = $dsiService->getDsiTypeStringName($dsiType);
        if ($dsiType !== ClientEntity::DSI_TYPE_NONE) {
            $clientEntity = new ClientEntity();
            $clientEntity->setIdentifier($client['client_id']);
            $clientEntity->setName($client['client_name']);
            $clientEntity->setDSIType($dsiType);
            $service = $dsiService->getServiceForClient($clientEntity, false);
            $fields = $service->getFields();
            $dsiSourceAttributes = [];
            foreach ($fields as $field) {
                $dsiSourceAttributes[] = ['name' => $field['name'], 'value' => $field['value']];
            }
            $params['dsi_source_attributes'] = $dsiSourceAttributes;
        }
    }

    /**
     * @throws OAuthServerException access_denied when the signed-in user must enroll in MFA or change their password first
     */
    private function getLoggedInCoreUserUuid(HttpRestRequest $request, AuthorizationRequest $authRequest): ?string
    {
        // Get the OAuth session ID before we do anything. The request has no cookie for it on an app's first launch.
        $oauthSessionId = $this->session->getId();
        $coreSessionId = $request->cookies->get(SessionUtil::CORE_SESSION_ID, '');
        // can't do much without a core session id
        if (empty($coreSessionId)) {
            return null;
        }
        // Close the current session completely so we can switch to core session - this writes and releases the lock
        if ($this->session->isStarted()) {
            $this->session->save();
            // Force close the native PHP session, shouldn't get here, but just in case
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
        }

        // we have to change the session id to the core session as creating a new session instance will reuse the existing session id
        // which doesn't have the core session data.
        $this->session->setId($coreSessionId);
        // TODO: do we need to have a setter here so we can unit test this functionality for the session factory?
        $sessionFactory = new HttpSessionFactory($request, $this->webroot, HttpSessionFactory::SESSION_TYPE_CORE, true);
        $coreSession = $sessionFactory->createSession();
        $userId = $coreSession->get('authUserID');
        // Read the browser's sign-in holds before closing the session. A
        // session still held at Change Password, such as one left open while the
        // user changed the password in another, is not cleared for use.
        $signInUnfinished = MfaEnrollmentGate::isUndecided($coreSession);
        $heldAtMfaEnrollment = MfaEnrollmentGate::isHeld($coreSession);
        $heldAtPasswordChange = PasswordChangeGate::isHeld($coreSession);
        $passwordSignIn = PasswordChangeGate::isPasswordSignIn($coreSession);
        try {
            $tokenLapse = (new OidcSessionGuard())->endReason($coreSession);
        } catch (\RuntimeException $e) {
            // Leave the core session first, so handling the error cannot end it.
            $coreSession->save();
            $this->restoreOAuthSession($request, $oauthSessionId);
            throw $e;
        }
        // Close the core session before switching back
        $coreSession->save();

        // if we can deserialize let's now check to see if the user is logged in
        // note this switching of sessions can slow things down a bit depending on how the php session storage is setup.
        // for now we only handle in-ehr launch for providers not patients.  We can add this later if needed.
        if (empty($userId) || $signInUnfinished || $tokenLapse !== null) {
            $this->logger->debug("AuthorizationController->processAuthorizeFlowForLaunch() no user logged in, redirecting to login page");
            $this->restoreOAuthSession($request, $oauthSessionId);
            return null;
        }

        $userService = new UserService();
        $user = $userService->getUser($userId);
        if (empty($user)) {
            $this->logger->debug("AuthorizationController->processAuthorizeFlowForLaunch() no user found for logged in authUserID, redirecting to login page");
            $this->restoreOAuthSession($request, $oauthSessionId);
            return null;
        }
        // Switch back to the OAuth session before the requirement read below, so
        // a failed read can't leave this request in the core session.
        $this->restoreOAuthSession($request, $oauthSessionId);
        if ($heldAtMfaEnrollment) {
            $this->logger->info('AuthorizationController->getLoggedInCoreUserUuid() refused: the user must enroll in MFA first', ['userId' => $userId]);
            throw $this->launchRefused($authRequest, 'MFA enrollment required');
        }
        // A user held at a required password change gets no tokens from the
        // in-EHR launch either. The launch ends with access_denied at the app,
        // which can launch again once the change is made. As in the browser, a
        // Google sign-in is refused only when its session is held.
        $userName = $user['username'] ?? null;
        $changeRequired = $passwordSignIn
            && (is_int($userId) || is_string($userId))
            && ForcedPasswordChange::blocksOAuthSignIn($userId, is_string($userName) ? $userName : null);
        if ($heldAtPasswordChange || $changeRequired) {
            $this->logger->info('AuthorizationController->getLoggedInCoreUserUuid() refused: the user must change their password first', ['userId' => $userId]);
            throw $this->launchRefused($authRequest, 'Password change required');
        }
        $uuid = $user['uuid'] ?? null;
        return is_string($uuid) ? $uuid : null;
    }

    private function launchRefused(AuthorizationRequest $authRequest, string $hint): OAuthServerException
    {
        $redirectUri = $authRequest->getRedirectUri() ?? $authRequest->getClient()->getRedirectUri();
        if (is_array($redirectUri)) {
            $redirectUri = $redirectUri[0] ?? null;
        }
        if (!is_string($redirectUri) || $redirectUri === '') {
            return OAuthServerException::accessDenied($hint);
        }
        $query = ['state' => $authRequest->getState()];
        return OAuthServerException::accessDenied(
            $hint,
            $redirectUri . (str_contains($redirectUri, '?') ? '&' : '?') . http_build_query($query)
        );
    }

    private function restoreOAuthSession(HttpRestRequest $request, string $oauthSessionId): void
    {
        // Ensure any active session is closed
        if ($this->session->isStarted()) {
            $this->session->save();
        }

        // Set the OAuth session ID and restart
        $this->session->setId($oauthSessionId);
        $sessionFactory = new HttpSessionFactory($request, $this->webroot, HttpSessionFactory::SESSION_TYPE_OAUTH);
        $this->session = $sessionFactory->createSession(); // create and start a new session
        SessionWrapperFactory::getInstance()->setActiveSession($this->session); // set active session to be in use in standalone/shared files
    }

    protected function getUserRepository(): UserRepository
    {
        $userIdentityRepository = new UserRepository($this->getServerConfig()->getFhirUrl());
        $userIdentityRepository->setLogger($this->logger);
        return $userIdentityRepository;
    }
    private function getTokenRepository(): AccessTokenRepository
    {
        $tokenRepository = new AccessTokenRepository($this->serverConfig, $this->session);
        $tokenRepository->setLogger($this->logger);
        return $tokenRepository;
    }

    private function getRefreshTokenRepository(bool $includeAuthGrantRefreshToken = true): RefreshTokenRepository
    {
        $repo = new RefreshTokenRepository($includeAuthGrantRefreshToken);
        $repo->setLogger($this->logger);
        return $repo;
    }

    protected function convertPostParamsToGet(HttpRestRequest $request): HttpRestRequest
    {
        /** @var array<string, array<mixed>|bool|float|int|string|null> $parsedBody */
        $parsedBody = $request->getParsedBody();
        foreach ($parsedBody as $key => $value) {
            $request->query->set($key, $value);
        }
        return $request;
    }
}
