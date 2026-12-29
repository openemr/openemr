<?php

/**
 * ClientAdminController is both the controller and presentation class for the OAUTH2 clients in the OpenEMR system.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2020 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\FHIR\SMART;

use Exception;
use JsonException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\OAuth2KeyConfig;
use OpenEMR\Common\Auth\OAuth2KeyException;
use OpenEMR\Common\Auth\OpenIDConnect\ClientConnectionSettings;
use OpenEMR\Common\Auth\OpenIDConnect\ClientGrantTypePolicy;
use OpenEMR\Common\Auth\OpenIDConnect\ClientScopeEditPolicy;
use OpenEMR\Common\Auth\OpenIDConnect\ClientScopeRejectedException;
use OpenEMR\Common\Auth\OpenIDConnect\ClientScopeRejection;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\JWT\JsonWebKeyParser;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ScopeRepository;
use OpenEMR\Common\Crypto\CryptoGenException;
use OpenEMR\Common\Csrf\CsrfInvalidException;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\Kernel;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Core\TemplatePageEvent;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\FHIR\SMART\ExternalClinicalDecisionSupport\RouteController;
use OpenEMR\Services\DecisionSupportInterventionService;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\ReferralService;
use OpenEMR\Services\TrustedUserService;
use OpenEMR\Services\UserService;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Twig\Environment;

class ClientAdminController
{
    use LoggerAwareTrait;

    const REVOKE_TRUSTED_USER = 'revoke-trusted-user';
    const REVOKE_ACCESS_TOKEN = 'revoke-access-token';
    const REVOKE_REFRESH_TOKEN = 'revoke-refresh-token';
    const TOKEN_TOOLS_ACTION = 'token-tools';
    const PARSE_TOKEN_ACTION = "parse-token";

    const CSRF_TOKEN_NAME = 'ClientAdminController';
    const SCOPE_PREVIEW_DISPLAY = 6;

    private RouteController $externalCDRController;

    private ActionUrlBuilder $actionUrlBuilder;

    private Environment $twig;

    private Kernel $kernel;

    private AccessTokenRepository $accessTokenRepository;

    private ScopeRepository $scopeRepository;

    private string $webroot;

    /**
     * @param ClientRepository $clientRepo The repository object that let's us retrieve OAUTH2 EntityClient objects
     * @param string $actionURL The URL that we will send requests back to
     */
    public function __construct(
        private OEGlobalsBag $globalsBag,
        private SessionInterface $session,
        private ClientRepository $clientRepo,
        private string $actionURL,
        private readonly ClockInterface $clock,
        private EventAuditLogger $eventAuditLogger,
    ) {
        $this->kernel = $this->globalsBag->getKernel();
        $this->actionUrlBuilder = new ActionUrlBuilder($this->session, $this->actionURL, self::CSRF_TOKEN_NAME);
        $this->twig = ServiceContainer::getTwig();
        $this->webroot = $this->globalsBag->getKernel()->getWebRoot();
    }

    public function setTwig(Environment $twig): void
    {
        $this->twig = $twig;
    }

    public function setEventAuditLogger(EventAuditLogger $eventAuditLogger): void
    {
        $this->eventAuditLogger = $eventAuditLogger;
    }

    public function setScopeRepository(ScopeRepository $scopeRepository): void
    {
        $this->scopeRepository = $scopeRepository;
    }

    private function getScopeRepository(): ScopeRepository
    {
        $this->scopeRepository ??= new ScopeRepository($this->session);
        return $this->scopeRepository;
    }

    public function setExternalCDRController(RouteController $controller): void
    {
        $this->externalCDRController = $controller;
    }

    public function getExternalCDRController(): RouteController
    {
        $this->externalCDRController ??= new RouteController(
            $this->session,
            $this->logger ?? ServiceContainer::getLogger(),
            $this->getTwig(),
            $this->actionUrlBuilder,
            new DecisionSupportInterventionService()
        );
        return $this->externalCDRController;
    }

    /**
     * Validates the given request for CSRF attacks as well as ACL permissions.
     *
     * @param Request $request The request, which carries the token to check
     * @param string $action The action that is being requested
     * @throws CsrfInvalidException If the CSRF token is required but invalid for the given action request
     * @throws AccessDeniedException If the user does not have permission to make the requested action
     */
    public function checkSecurity(Request $request, string $action): void
    {
        if ($this->shouldCheckCSRFTokenForRequest($action) && !$this->hasValidCSRFToken($request, $action)) {
            throw new CsrfInvalidException(xlt('Authentication Error'));
        }

        if (!AclMain::aclCheckCore('admin', 'super')) {
            throw new AccessDeniedException('admin', 'super');
        }
    }

    /**
     * Given an action and request array dispatch the action to the different request routes this
     * controller handles.
     *
     * @throws AccessDeniedException
     */
    public function dispatch(Request $request): Response
    {
        $action = $this->normalizeAction($request);
        $this->checkSecurity($request, $action);

        if ($action === '' || $action === 'list/') {
            return $this->listAction();
        } elseif ($this->getExternalCDRController()->supportsRequest($request)) {
            /** @var Response */
            return $this->getExternalCDRController()->dispatch($request);
        }

        $parts = explode("/", $action);

        $mainAction = $parts[0];
        $mainActionChild = $parts[1] ?? '';
        $subAction = $parts[2] ?? '';

        if ($mainAction === 'edit') {
            $mainActionChild = $this->actionUrlBuilder->resolveClientReference($mainActionChild);
            if ($mainActionChild === null) {
                return $this->notFoundAction();
            }
        }

        return match ($mainAction) {
            'list' => $this->listAction(),
            self::TOKEN_TOOLS_ACTION => match ($mainActionChild) {
                '' => $this->tokenToolsAction($request)
                ,self::PARSE_TOKEN_ACTION => $this->parseTokenAction($request)
                ,self::REVOKE_ACCESS_TOKEN => $this->toolsRevokeAccessTokenAction($request)
                ,self::REVOKE_REFRESH_TOKEN => $this->toolsRevokeRefreshToken($request)
                ,default => $this->notFoundAction()
            },
            'edit' => match ($subAction) {
                '' => $this->editAction($mainActionChild, $request)
                ,'enable' => $this->enableAction($mainActionChild)
                ,'disable' => $this->disableAction($mainActionChild)
                ,self::REVOKE_TRUSTED_USER => $this->revokeTrustedUserAction($mainActionChild, $request)
                ,self::REVOKE_ACCESS_TOKEN => $this->revokeAccessToken($mainActionChild, $request)
                ,self::REVOKE_REFRESH_TOKEN => $this->revokeRefreshToken($mainActionChild, $request)
                ,'address-book' => $this->addressBookAction($mainActionChild, $request)
                ,'connection-settings' => $this->connectionSettingsAction($mainActionChild, $request)
                ,'client-id' => $this->clientIdAction($mainActionChild, $request)
                ,'client-secret' => $this->clientSecretAction($mainActionChild, $request)
                ,'rotate-secret' => $this->rotateSecretAction($mainActionChild, $request)
                ,'scopes' => $this->scopesAction($mainActionChild, $request)
                ,'grant-types' => $this->grantTypesAction($mainActionChild, $request)
                ,'enable-authorization-flow-skip' => $this->enableAuthorizationFlowSkipAction($mainActionChild)
                ,'disable-authorization-flow-skip' => $this->disableAuthorizationFlowSkipAction($mainActionChild)
                , default => $this->notFoundAction()
            }
            ,default => $this->notFoundAction()
        };
    }

    /**
     * Renders the list of OAUTH2 clients to the screen.
     */
    public function listAction(): Response
    {
        $clients = $this->clientRepo->listClientEntities();
        $clientListRecords = [];
        foreach ($clients as $client) {
            /** @var string[] $scopeList */
            $scopeList = $client->getScopes();
            $count = count($scopeList);
            if ($count > self::SCOPE_PREVIEW_DISPLAY) {
                $scopeList = array_splice($scopeList, 0, self::SCOPE_PREVIEW_DISPLAY);
            }
            $clientListRecords[] = [
                'link' => $this->actionUrlBuilder->buildUrl(['edit', $client->getIdentifier()])
                ,'client' => $client
                ,'scopes' => $scopeList
                ,'scopeCount' => $count
                ,'hasMoreScopes' => $count > self::SCOPE_PREVIEW_DISPLAY
                ,'moreScopeCount' => $count - self::SCOPE_PREVIEW_DISPLAY
            ];
        }
        $params = [
            'nav' => $this->getDefaultNavData()
            ,'clients' => $clientListRecords
        ];
        return $this->renderTwigPage("interface/smart/admin-client/list", "interface/smart/admin-client/list.html.twig", $params);
    }

    private function getDefaultNavData(): array
    {
        return [
                'title' => xl('Client Registrations'),
                'navs' => [
                    ['title' => xl('Token Tools'), 'url' => $this->actionUrlBuilder->buildUrl([self::TOKEN_TOOLS_ACTION])]
                    ,['title' => xl('Register New App'), 'url' => $this->webroot . '/interface/smart/register-app.php']
                ]
        ];
    }

    public function getTwig(): Environment
    {
        return $this->twig;
    }

    /**
     * @throws Exception
     */
    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->kernel->getEventDispatcher();
    }

    private function renderTwigPage(string $pageName, string $template, array $templateVars, int $statusCode = Response::HTTP_OK): Response
    {
        try {
            $templatePageEvent = new TemplatePageEvent($pageName, [], $template, $templateVars);
            $dispatcher = $this->getEventDispatcher();
            $updatedTemplatePageEvent = $dispatcher->dispatch($templatePageEvent);
            $template = $updatedTemplatePageEvent->getTwigTemplate();
            $vars = $updatedTemplatePageEvent->getTwigVariables();
            $responseBody = $this->twig->render($template, $vars);
        } catch (\Throwable $e) {
            $this->logger?->error("caught exception rendering template", ['exception' => $e]);
            try {
                $responseBody = $this->twig->render("error/general_http_error.html.twig", ['statusCode' => Response::HTTP_INTERNAL_SERVER_ERROR]);
            } catch (\Throwable $e) {
                $this->logger?->error("caught exception rendering error template", ['exception' => $e]);
                $responseBody = "Error rendering template";
            }
        }
        return new Response($responseBody, $statusCode);
    }

    /**
     * Action handler that displays the details/edit view of a client represented by the OAUTH2 $clientId
     *
     * @return Response
     */
    public function editAction(string $clientId, Request $request): Response
    {
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        $trustedUserService = new TrustedUserService();
        $trustedUsers = $trustedUserService->getTrustedUsersForClient($clientId);

        $usersWithAccessTokens = [];
        $userService = new UserService();
        $patientService = new PatientService();
        /** @var array<string, mixed> $user */
        foreach ($trustedUsers as $user) {
            // TODO: we need to open an issue to handle pagination as a client could have thousands / tens of thousands of active tokens
            /** @var string $userId */
            $userId = $user['user_id'] ?? '';
            if (UuidRegistry::isValidStringUUID($userId)) {
                $registryRecord = UuidRegistry::getRegistryRecordForUuid($userId);
                if (($registryRecord['table_name'] ?? '') === 'patient_data') {
                    $user['user_type'] = 'patient';
                    $result = $patientService->getOne($userId);
                    $patient = $result->hasData() ? $result->getData()[0] : null;
                    $user['patient'] = $patient;
                    $user['display_name'] = is_array($patient) ? ($patient['fname'] ?? '') . ' ' . ($patient['lname'] ?? '') : "Patient record not found";
                } else {
                    $user['user_type'] = 'user';
                    $user['user'] = $userService->getUserByUUID($userId);
                    $user['display_name'] = is_array($user['user']) ? ($user['user']['username'] ?? '') : "Record not found";
                }
            }
            $user['accessTokens'] = $this->getAccessTokensForClientUser($clientId, $userId);
            $user['refreshTokens'] = $this->getRefreshTokensForClientUser($clientId, $userId);
            $usersWithAccessTokens[] = $user;
        }
        $client->setTrustedUsers($usersWithAccessTokens);
        return $this->renderEdit($client, $request);
    }

    private function getAccessTokenRepository(): AccessTokenRepository
    {
        $this->accessTokenRepository ??= new AccessTokenRepository(new ServerConfig(), $this->session);
        return $this->accessTokenRepository;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getAccessTokensForClientUser(string $clientId, string $userId): array
    {
        $accessTokenRepository = $this->getAccessTokenRepository();
        $result = [];
        /** @var array<int, array<string, mixed>> $accessTokens */
        $accessTokens = $accessTokenRepository->getActiveTokensForUser($clientId, $userId) ?? [];
        foreach ($accessTokens as $token) {
            try {
                /** @var string $scope */
                $scope = $token['scope'] ?? '';
                $token['scope'] = Json::decode($scope);
                $result[] = $token;
            } catch (JsonException $exception) {
                $this->logger?->error("Failed to json_decode api_token scope column. "
                    . $exception->getMessage(), ['id' => $token['id'] ?? '', 'clientId' => $clientId, 'user_id' => $userId]);
            }
        }
        return $result;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function getRefreshTokensForClientUser(string $clientId, string $userId): array
    {
        $tokenRepository = new RefreshTokenRepository();
        /** @var array<int, array<string, mixed>> $tokens */
        $tokens = $tokenRepository->getActiveTokensForUser($clientId, $userId) ?? [];
        return $tokens;
    }

    /**
     * * Action handler that takes care of disabling an OAUTH2 client represented by the $clientId
     */
    public function disableAction(string $clientId): Response
    {
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }

        // TODO: adunsulag when PR brought in disable app
        // TODO: adunsulag we should also as part of the disabling the app piece revoke every single client token
        // including access tokens and refresh tokens...
        $message = xl('Disabled Client') . " " . $client->getName();
        return $this->handleEnabledAction($client, false, $message);
    }

    /**
     * Action handler that takes care of enabling an OAUTH2 client represented by the $clientId
     */
    public function enableAction(string $clientId): Response
    {
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        $message = xl('Enabled Client') . " " . $client->getName();
        return $this->handleEnabledAction($client, true, $message);
    }

    /**
     * Handles any action that the system doesn't currently know how to address.
     */
    public function notFoundAction(): Response
    {
        $params = [
            'nav' => $this->getDefaultNavData()
        ];
        return $this->renderTwigPage("interface/smart/admin-client/404", "interface/smart/admin-client/404.html.twig", $params, Response::HTTP_NOT_FOUND);
    }

    /**
     * Handles the toggling of the Client isEnabled flag.  Saves the client entity and then redirects back to the
     * edit list displaying the success message passed in.  On error it redirects back to the edit page with the save
     * error.
     */
    private function handleEnabledAction(ClientEntity $client, bool $isEnabled, string $successMessage): Response
    {
        $wasEnabled = $client->isEnabled();
        $client->setIsEnabled($isEnabled);
        try {
            $this->clientRepo->saveIsEnabled($client, $isEnabled);
            $writeScopes = $client->getFhirWriteScopes();
            if ($writeScopes !== []) {
                $this->eventAuditLogger->newEvent(
                    'oauth2',
                    $this->session->get('authUser', ''),
                    $this->session->get('authProvider', ''),
                    1,
                    Json::encode([
                        'action' => $isEnabled ? 'enable_fhir_write_client' : 'disable_fhir_write_client',
                        'client_id' => $client->getIdentifier(),
                        'client_name' => $client->getName(),
                        'admin_user_id' => $this->session->get('authUserID', 0),
                        'previously_enabled' => $wasEnabled,
                        'enabled' => $isEnabled,
                        'fhir_write_scopes' => $writeScopes,
                    ], JSON_INVALID_UTF8_SUBSTITUTE)
                );
            }
            $url = $this->getActionUrl(['edit', $client->getIdentifier()], ["queryParams" => ['message' => $successMessage]]);
            return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
        } catch (\Throwable $ex) {
            return $this->returnFailedToSaveClientResponse($ex, $client);
        }
    }

    /**
     * Displays the passed in client entity as a form to the screen.
     */
    private function renderEdit(ClientEntity $client, Request $request): Response
    {
        $listAction = $this->getActionUrl(['list']);
        $disableClientLink = $this->getActionUrl(['edit', $client->getIdentifier(), 'disable']);
        $enableClientLink = $this->getActionUrl(['edit', $client->getIdentifier(), 'enable']);
        $disableSkipAuthorizationFlowLink = $this->getActionUrl(['edit', $client->getIdentifier(), 'disable-authorization-flow-skip']);
        $enableSkipAuthorizationFlowLink = $this->getActionUrl(['edit', $client->getIdentifier(), 'enable-authorization-flow-skip']);
        $registeredGrantTypes = $client->getGrantTypes();
        $grantTypes = (new ClientGrantTypePolicy())->allowedGrantTypes($registeredGrantTypes);
        $isEnabled = $client->isEnabled();
        $allowSkipAuthSetting = $this->globalsBag->getString('oauth_ehr_launch_authorization_flow_skip') === '1';
        $skipAuthorizationFlow = $client->shouldSkipEHRLaunchAuthorizationFlow();
        if (!$allowSkipAuthSetting) {
            $skipAuthorizationFlow = false; // globals overrides this setting
        }

        $requestMessage = $request->query->get('message', '');

        $formValues = [
            'name' => [
                'type' => 'text'
                ,'label' => xl("Name")
                ,'value' => $client->getName()
            ],
            'contacts' => [
                'type' => 'text'
                ,'label' => xl("Contacts")
                ,'value' => is_array($client->getContacts()) ? implode("|", $client->getContacts()) : ''
            ],
            'registrationDate' => [
                'type' => 'text'
                ,'label' => xl("Date Registered")
                ,'value' => $client->getRegistrationDate()
            ],
            'confidential' => [
                'type' => 'checkbox'
                ,'label' => xl('Is Confidential')
                , 'checked' => $client->isConfidential()
            ],
            'isEnabled' => [
                'type' => 'checkbox'
                ,'label' => xl('Is Enabled')
                , 'checked' => $isEnabled
                , 'value' => 1
            ],
            'skipEHRLaunchAuthorizationFlow' => [
                'type' => 'checkbox'
                ,'label' => xl('Skip EHR Launch Authorization Flow')
                , 'checked' => $skipAuthorizationFlow
                , 'value' => 1
            ],
            'evidenceBasedDSI' => [
                'type' => 'checkbox'
                ,'label' => xl('Evidence Based Decision Support Intervention Service')
                , 'checked' => $client->hasEvidenceDSI()
                , 'value' => 1
            ],
            'predictiveDSI' => [
                'type' => 'checkbox'
                ,'label' => xl('Predictive Decision Support Intervention Service')
                , 'checked' => $client->hasPredictiveDSI()
                , 'value' => 1
            ],
            'role' => [
                'type' => 'text'
                ,'label' => xl("Role")
                ,'value' => $client->getClientRole()
            ],
        ];

        if (!$allowSkipAuthSetting) {
            unset($formValues['skipEHRLaunchAuthorizationFlow']);
        }

        $trustedUsersList = [];
        /** @var array<string, mixed> $user */
        foreach ($client->getTrustedUsers() as $user) {
            $accessTokenList = [];
            /** @var array<string, mixed> $tokenObject */
            foreach (($user['accessTokens'] ?? []) as $tokenObject) {
                $accessTokenList[] = [
                    'link' => $this->getActionUrl(['edit', $client->getIdentifier(), self::REVOKE_ACCESS_TOKEN, $tokenObject['id'] ?? ''])
                    ,'tokenObj' => $tokenObject
                ];
            }
            $refreshTokenList = [];
            /** @var array<string, mixed> $tokenObject */
            foreach (($user['refreshTokens'] ?? []) as $tokenObject) {
                $refreshTokenList[] = [
                    'link' => $this->getActionUrl(['edit', $client->getIdentifier(), self::REVOKE_REFRESH_TOKEN, $tokenObject['id'] ?? ''])
                    ,'tokenObj' => $tokenObject
                ];
            }
            $user['accessTokens'] = $accessTokenList;
            $user['refreshTokens'] = $refreshTokenList;
            $trustedUsersList[] = [
                'link' => $this->getActionUrl(['edit', $client->getIdentifier(), self::REVOKE_TRUSTED_USER, $user['user_id'] ?? ''])
                ,'user' => $user
            ];
        }

        $servicesList =  [];
        if ($client->hasDSI()) {
            $dsiService = new DecisionSupportInterventionService();
            $service = $dsiService->getServiceForClient($client);
            // we want to make sure we can add additional services at some point
            $servicesList[] = [
                'service' => $service
                ,'link' => $this->getActionUrl([RouteController::EXTERNAL_CDR_ACTION, 'edit', $this->actionUrlBuilder->clientReference($client->getIdentifier())])
            ];
        }
        // The entry a client is limited to can drop off the list (made inactive, or given a login) while
        // the limit still holds, so the page has to go on showing the client as limited.
        $addressBookUuid = $client->getAddressBookUuid();
        $addressBookRecipients = $this->addressBookRecipients();
        $data = [
            'listAction' => $listAction
            ,'client' => $client
            ,'allowSkipAuthSetting' => $allowSkipAuthSetting
            ,'skipAuthorizationFlow' => $skipAuthorizationFlow
            ,'disableSkipAuthorizationFlowLink' => $disableSkipAuthorizationFlowLink
            ,'enableSkipAuthorizationFlowLink' => $enableSkipAuthorizationFlowLink
            ,'disableClientLink' => $disableClientLink
            ,'enableClientLink' => $enableClientLink
            ,'allowedGrantTypes' => $grantTypes
            ,'supportedGrantTypes' => ClientGrantTypePolicy::SUPPORTED
            ,'grantTypesVersion' => ClientGrantTypePolicy::selectionVersion($registeredGrantTypes)
            ,'grantTypesLink' => $this->getActionUrl(['edit', $client->getIdentifier(), 'grant-types'])
            ,'requestMessage' => $requestMessage
            ,'isEnabled' => $isEnabled
            ,'formValues' => $formValues
            ,'connectionSettings' => ClientConnectionSettings::fromClient($client)
            ,'connectionSettingsLink' => $this->getActionUrl(['edit', $client->getIdentifier(), 'connection-settings'])
            ,'clientIdLink' => $this->getActionUrl(['edit', $client->getIdentifier(), 'client-id'])
            ,'clientSecretLink' => $this->getActionUrl(['edit', $client->getIdentifier(), 'client-secret'])
            ,'rotateSecretLink' => $this->getActionUrl(['edit', $client->getIdentifier(), 'rotate-secret'])
            ,'secretVersion' => $client->isConfidential() ? $this->clientRepo->getClientSecretVersion($client->getIdentifier()) : null
            ,'scopes' => $client->getScopes()
            ,'scopesLink' => $this->getActionUrl(['edit', $client->getIdentifier(), 'scopes'])
            ,'addableScopes' => (new ClientScopeEditPolicy($this->getScopeRepository()))
                ->addableScopes($client, $this->getScopeRepository()->getCurrentSmartScopes())
            ,'addressBookLink' => $this->getActionUrl(['edit', $client->getIdentifier(), 'address-book'])
            ,'addressBookUuid' => $addressBookUuid
            ,'addressBookRecipients' => $addressBookRecipients
            ,'addressBookLimitUnlisted' => $addressBookUuid !== null && !in_array($addressBookUuid, array_column($addressBookRecipients, 'uuid'), true)
            ,'trustedUsers' => $trustedUsersList
            ,'services' => $servicesList
            ,'nav' => $this->getDefaultNavData()
        ];
        return $this->renderTwigPage("interface/smart/admin-client/edit", "interface/smart/admin-client/edit.html.twig", $data);
    }

    /**
     * Prepares the default request array passed into the class, filling in any missing parameters
     * the class needs in the request.
     */
    private function normalizeAction(Request $request): string
    {
        $action = $request->query->getString('action');
        // if the request is empty with us on a list page we want to populate it
        // anything else we do to the request should be put there
        if ($action === '') {
            $action = 'list/';
        }
        return $action;
    }

    /**
     * Checks to see if the request needs a CSRF check.  Which everything but
     * the list action (default page) does.
     *
     * @return bool True if CSRF is required, false otherwise.
     */
    private function shouldCheckCSRFTokenForRequest(string $action): bool
    {
        // we don't check CSRF for a basic get and list action
        // anything else requires the CSRF token
        return $action !== 'list/';
    }

    /**
     * Whether the request carries this screen's token. The external CDR screens also accept the general
     * token, because the patient chart's SMART launch card opens them holding only that one.
     */
    private function hasValidCSRFToken(Request $request, string $action): bool
    {
        $token = $request->query->getString('csrf_token');
        if (CsrfUtils::verifyCsrfToken($token, $this->session, self::CSRF_TOKEN_NAME)) {
            return true;
        }
        return str_starts_with($action, RouteController::EXTERNAL_CDR_ACTION . '/') && CsrfUtils::verifyCsrfToken($token, $this->session);
    }

    /**
     * Retrieves the CSRF token string to use
     */
    private function getCSRFToken(): string
    {
        return CsrfUtils::collectCsrfToken($this->session, self::CSRF_TOKEN_NAME);
    }

    /**
     * Returns a URL string representing an action request to this controller.  You can pass in a single action
     * or pass in an array with each element representing a segment of the action.  Additional query params to pass
     * to the actions can be specified in the options array.
     *
     * @param string|array<int, mixed> $action
     * @param array<string, mixed> $options
     */
    private function getActionUrl(string|array $action, array $options = []): string
    {
        return $this->actionUrlBuilder->buildUrl($action, $options);
    }

    /**
     * @throws AccessDeniedException
     */
    private function revokeTrustedUserAction(string $clientId, Request $request): Response
    {
        $action = $request->query->getString('action');
        $parts = explode("/", $action);
        $trustedUserId = $parts[3] ?? null;
        if ($trustedUserId === null || $trustedUserId === '') {
            return $this->notFoundAction();
        }
        // need to delete the trusted user action
        $trustedUserService = new TrustedUserService();
        $originalUser = $trustedUserService->getTrustedUser($clientId, $trustedUserId);
        // make sure the client is the same
        if ($originalUser === false || $originalUser === []) {
            throw new AccessDeniedException('admin', 'super', "Attempted to delete trusted user for different client");
        }

        $trustedUserService->deleteTrustedUserById($originalUser['id']);

        $url = $this->getActionUrl(['edit', $clientId], ["queryParams" => ['message' => xlt("Successfully revoked Trusted User")]]);
        return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
    }

    /**
     * @throws AccessDeniedException
     */
    private function revokeRefreshToken(string $clientId, Request $request): Response
    {
        $action = $request->query->getString('action');
        $parts = explode("/", $action);
        $tokenId = $parts[3] ?? null;
        if ($tokenId === null || $tokenId === '') {
            return $this->notFoundAction();
        }
        // need to delete the trusted user action
        $service = new RefreshTokenRepository();
        /** @var array<string, scalar|null>|null $token */
        $token = $service->getTokenById($tokenId);
        // make sure the client is the same
        if ($token === null || ($token['client_id'] ?? '') != $clientId) {
            throw new AccessDeniedException('admin', 'super', "Attempted to refresh access token for different client");
        }
        $service->revokeRefreshToken((string) $token['token']);

        $url = $this->getActionUrl(['edit', $clientId], ["queryParams" => ['message' => xlt("Successfully revoked refresh token")]]);
        return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
    }

    /**
     * @throws AccessDeniedException
     */
    private function toolsRevokeAccessTokenAction(Request $request): Response
    {
        $clientId = $this->actionUrlBuilder->resolveClientReference($request->query->getString('clientId'));
        if ($clientId === null) {
            return $this->notFoundAction();
        }
        $tokenParam = $request->query->getString('token');
        $service = $this->getAccessTokenRepository();
        /** @var array<string, scalar|null>|null $accessToken */
        $accessToken = $service->getTokenById($tokenParam);
        // make sure the client is the same
        if ($accessToken === null || ($accessToken['client_id'] ?? '') != $clientId) {
            throw new AccessDeniedException('admin', 'super', "Attempted to delete access token for different client");
        }
        $service->revokeAccessToken((string) $accessToken['token']);

        $url = $this->getActionUrl([self::TOKEN_TOOLS_ACTION], ["queryParams" => ['message' => xlt("Successfully revoked access token")]]);
        return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
    }

    /**
     * @throws AccessDeniedException
     */
    private function toolsRevokeRefreshToken(Request $request): Response
    {
        $clientId = $this->actionUrlBuilder->resolveClientReference($request->query->getString('clientId'));
        if ($clientId === null) {
            return $this->notFoundAction();
        }
        $tokenParam = $request->query->getString('token');
        $service = new RefreshTokenRepository();
        /** @var array<string, scalar|null>|null $accessToken */
        $accessToken = $service->getTokenById($tokenParam);
        // make sure the client is the same
        if ($accessToken === null || ($accessToken['client_id'] ?? '') != $clientId) {
            throw new AccessDeniedException('admin', 'super', "Attempted to delete refresh token for different client");
        }
        $service->revokeRefreshToken((string) $accessToken['token']);

        $url = $this->getActionUrl([self::TOKEN_TOOLS_ACTION], ["queryParams" => ['message' => xlt("Successfully revoked refresh token")]]);
        return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
    }

    /**
     * @throws AccessDeniedException
     */
    private function revokeAccessToken(string $clientId, Request $request): Response
    {
        $action = $request->query->getString('action');
        $parts = explode("/", $action);
        $tokenId = $parts[3] ?? null;
        if ($tokenId === null || $tokenId === '') {
            return $this->notFoundAction();
        }
        // need to delete the trusted user action
        $service = $this->getAccessTokenRepository();
        /** @var array<string, scalar|null>|null $accessToken */
        $accessToken = $service->getTokenById($tokenId);
        // make sure the client is the same
        if ($accessToken === null || ($accessToken['client_id'] ?? '') != $clientId) {
            throw new AccessDeniedException('admin', 'super', "Attempted to delete access token for different client");
        }
        $service->revokeAccessToken((string) $accessToken['token']);

        $url = $this->getActionUrl(['edit', $clientId], ["queryParams" => ['message' => xlt("Successfully revoked access token")]]);
        return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
    }

    private function tokenToolsAction(Request $request): Response
    {
        $params = [
            'nav' => [
                'title' => xl('Token Tools')
                ,'navs' => [
                    ['title' => xl('Back to Client List'), 'url' => $this->getActionUrl(['list'])]
                ]
            ]
            ,'requestMessage' => $request->query->get('message', '')
            ,'actionUrl' => $this->getActionUrl([self::TOKEN_TOOLS_ACTION, self::PARSE_TOKEN_ACTION])
            ,'tokenSettings' => [
                'value' => ''
                ,'label' => 'Token to parse'
                ,'type' => 'textarea'
                ,'enabled' => true
            ]
        ];
        return $this->renderTwigPage("interface/smart/admin-client/token-tools", "interface/smart/admin-client/token-tools.html.twig", $params);
    }

    private function parseTokenAction(Request $request): Response
    {
        $parts = null;
        $token = $request->request->getString('token');
        $textSetting = [
                'value' => $token
                ,'label' => 'Token to parse'
                ,'type' => 'textarea'
                ,'enabled' => true
        ];
        $databaseRecord = null;
        $message = $request->query->get('message', '');
        try {
            if ($token !== '') {
                $parts = $this->parseTokenIntoParts($token);
                /** @var string $jti */
                $jti = $parts['jti'] ?? '';
                /** @var string $tokenType */
                $tokenType = $parts['token_type'] ?? '';
                $databaseRecord = $this->getDatabaseRecordForToken($jti, $tokenType);
                if ($databaseRecord !== null) {
                    $parts['client_id'] = $databaseRecord['client_id'];
                    $parts['status'] = $databaseRecord['revoked'] != 0 ? 'revoked' : $parts['status'];

                    $queryParams = ['token' => $databaseRecord['id'], 'clientId' => $this->actionUrlBuilder->clientReference($databaseRecord['client_id'])];
                    if ($parts['token_type'] == 'refresh_token') {
                        $parts['revoke_link'] = $this->getActionUrl([self::TOKEN_TOOLS_ACTION, self::REVOKE_REFRESH_TOKEN], ['queryParams' => $queryParams]);
                    } else {
                        $parts['revoke_link'] = $this->getActionUrl([self::TOKEN_TOOLS_ACTION, self::REVOKE_ACCESS_TOKEN], ['queryParams' => $queryParams]);
                    }
                    $parts['user_link'] = $this->getActionUrl(['edit', $databaseRecord['client_id']], ['fragment' => $databaseRecord['user_id']]);
                } else {
                    $message = xl("JWT not found in system");
                    $parts = [];
                }
            }
        } catch (\Throwable $exception) {
            $this->logger?->error("caught exception parsing token", ['exception' => $exception]);
            $message = xl('Failed to parse token. Check system logs');
            $parts = [];
            $databaseRecord = null;
        }
        $params = [
            'nav' => [
                'title' => xl('Token Tools')
                ,'navs' => [
                    ['title' => xl('Back to Client List'), 'url' => $this->getActionUrl(['list'])]
                ]
            ]
            ,'requestMessage' => $message
            ,'actionUrl' => $this->getActionUrl([self::TOKEN_TOOLS_ACTION, self::PARSE_TOKEN_ACTION])
            ,'tokenSettings' => $textSetting
            ,'databaseRecord' => $databaseRecord
            ,'parts' => $parts
            ,'encodedParts' =>  json_encode($parts, JSON_PRETTY_PRINT)
        ];
        return $this->renderTwigPage("interface/smart/admin-client/token-parse", "interface/smart/admin-client/token-parse.html.twig", $params);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getDatabaseRecordForToken(string $tokenId, string $tokenType): ?array
    {
        if ($tokenType === 'refresh_token') {
            $repo = new RefreshTokenRepository();
        } else {
            $repo = $this->getAccessTokenRepository();
        }
        /** @var array<string, mixed>|null */
        return $repo->getTokenByToken($tokenId);
    }

    /**
     * @return array<string, mixed>
     * @throws OAuth2KeyException if the token is not valid or cannot be parsed
     */
    private function parseTokenIntoParts(string $rawToken): array
    {
        $keyConfig = new OAuth2KeyConfig();
        $keyConfig->configKeyPairs();
        $webKeyParser = new JsonWebKeyParser(
            $keyConfig->getEncryptionKey(),
            $keyConfig->getPublicKeyLocation(),
            $this->clock,
        );

        $tokenType = $webKeyParser->getTokenHintFromToken($rawToken);
        if ($tokenType === 'refresh_token') {
            $tokenParts = $webKeyParser->parseRefreshToken($rawToken);
        } else {
            $tokenParts = $webKeyParser->parseAccessToken($rawToken);
        }
        /** @var array<string, mixed> $tokenParts */
        $tokenParts['token_type'] = $tokenType;
        return $tokenParts;
    }

    private function grantTypesAction(string $clientId, Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        $posted = $request->request->all();
        $version = $posted['grantTypesVersion'] ?? null;
        $requested = $posted['grantTypes'] ?? [];
        if (!is_string($version) || !is_array($requested) || !array_is_list($requested)) {
            return $this->redirectToEdit($client, xl('Invalid grant type selection.'));
        }
        $grantTypes = [];
        foreach ($requested as $grantType) {
            if (!is_string($grantType) || !in_array($grantType, ClientGrantTypePolicy::SUPPORTED, true)) {
                return $this->redirectToEdit($client, xl('Invalid grant type selection.'));
            }
            $grantTypes[] = $grantType;
        }
        // The repository checks the same version under lock. Audit only the snapshot it replaces.
        $previous = $client->getGrantTypes();
        try {
            $saved = ClientGrantTypePolicy::selectionVersion($previous) === $version
                && $this->clientRepo->saveAdminGrantTypes($client, $version, $grantTypes);
        } catch (\DomainException) {
            return $this->redirectToEdit($client, xl('The client credentials grant requires a confidential client with a JSON Web Key Set or URI and at least one system scope.'));
        } catch (SqlQueryException $ex) {
            return $this->returnFailedToSaveClientResponse($ex, $client);
        }
        if (!$saved) {
            return $this->redirectToEdit($client, xl('The grant types changed after this page loaded. Review them and save again.'));
        }
        $this->auditClientAction($clientId, 'update_client_grant_types', [
            'previous_grant_types' => (new ClientGrantTypePolicy())->allowedGrantTypes($previous),
            'grant_types' => array_values(array_intersect(ClientGrantTypePolicy::SUPPORTED, $grantTypes)),
        ]);
        return $this->redirectToEdit($client, xl('Saved the allowed grant types.'));
    }

    /**
     * The address book entries a client can be limited to. Only `users` gets missing uuids filled in,
     * since an entry without one can't be listed. A plain ReferralService would also backfill
     * transactions and patient_data, which this screen has no use for.
     *
     * @return list<array{uuid: string, name: string, type: string}>
     */
    private function addressBookRecipients(): array
    {
        UuidRegistry::createMissingUuidsForTables(['users']);
        return (new ReferralService(createMissingUuids: false))->addressBookRecipients();
    }

    /**
     * Limits a client to an address book entry's Tasks and referrals, or lifts that when the empty
     * choice is posted. It only ever changes on a POST, and anything else posted leaves it as it was:
     * it decides what patient data an outside party's client can reach.
     */
    private function addressBookAction(string $clientId, Request $request): Response
    {
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        $posted = $request->request->all()['address_book_uuid'] ?? null;
        $before = $client->getAddressBookUuid();
        $known = array_column($this->addressBookRecipients(), 'uuid');
        if (is_string($posted) && $posted !== '' && $posted === $before) {
            // The page offers the current limit even after its entry drops off the list.
            $message = xl('The address book limit is unchanged for') . ' ' . $client->getName();
        } elseif (!is_string($posted) || ($posted !== '' && !in_array($posted, $known, true))) {
            $message = xl('That address book entry cannot be used for a client.');
        } else {
            $uuid = $posted === '' ? null : $posted;
            try {
                $this->clientRepo->saveAddressBookUuid($client, $uuid);
            } catch (SqlQueryException $ex) {
                return $this->returnFailedToSaveClientResponse($ex, $client);
            }
            $this->eventAuditLogger->newEvent(
                'oauth2',
                $this->session->get('authUser', ''),
                $this->session->get('authProvider', ''),
                1,
                Json::encode([
                    'action' => 'limit_client_to_address_book_entry',
                    'client_id' => $client->getIdentifier(),
                    'client_name' => $client->getName(),
                    'admin_user_id' => $this->session->get('authUserID', 0),
                    'previous_address_book_uuid' => $before,
                    'address_book_uuid' => $uuid,
                ], JSON_INVALID_UTF8_SUBSTITUTE)
            );
            $message = ($uuid === null ? xl('Removed the address book limit from') : xl('Limited to an address book entry:')) . ' ' . $client->getName();
        }
        $url = $this->getActionUrl(['edit', $client->getIdentifier()], ['queryParams' => ['message' => $message]]);
        return new Response(null, Response::HTTP_SEE_OTHER, ['Location' => $url]);
    }

    private function connectionSettingsAction(string $clientId, Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        $posted = $request->request->all();
        $redirect = $posted['redirectUri'] ?? null;
        $launch = $posted['launchUri'] ?? null;
        $jwksUri = $posted['jwksUri'] ?? null;
        $jwks = $posted['jwks'] ?? null;
        $version = $posted['connectionVersion'] ?? null;
        if (!is_string($redirect) || !is_string($launch) || !is_string($jwksUri) || !is_string($jwks) || !is_string($version)) {
            return $this->redirectToEdit($client, xl('Invalid client connection settings.'));
        }

        $current = ClientConnectionSettings::fromClient($client);
        $settings = new ClientConnectionSettings(
            implode('|', array_map(trim(...), explode('|', $redirect))),
            trim($launch),
            trim($jwksUri),
            trim($jwks),
        );
        $message = match (true) {
            $version !== $current->version() => xl('The connection settings changed after this page loaded. Review them and save again.'),
            $settings->redirectUri !== $current->redirectUri && !$settings->hasValidRedirects() => xl('Separate redirect URIs with a vertical bar. Use HTTPS for remote callbacks. HTTP is allowed for loopback callbacks.'),
            $settings->launchUri !== $current->launchUri && !$settings->hasValidLaunchUri() => xl('Enter a valid HTTP or HTTPS launch URI.'),
            $settings->jwksUri !== $current->jwksUri && !$settings->hasValidJwksUri() => xl('Enter a publicly reachable HTTPS JSON Web Key Set URI.'),
            $settings->jwks !== $current->jwks && !$settings->hasValidJwks() => xl('Enter a JSON Web Key Set containing only public keys and at least one RSA key usable for RS384 verification.'),
            default => null,
        };
        if ($message !== null) {
            return $this->redirectToEdit($client, $message);
        }
        if ($settings->version() === $version) {
            return $this->redirectToEdit($client, xl('The connection settings are unchanged.'));
        }
        try {
            $saved = $this->clientRepo->saveConnectionSettings($client, $version, $settings);
        } catch (SqlQueryException $ex) {
            return $this->returnFailedToSaveClientResponse($ex, $client);
        }
        if (!$saved) {
            return $this->redirectToEdit($client, xl('The connection settings could not be saved. System scopes require a JSON Web Key Set URI or a JSON Web Key Set. Review the current settings and try again.'));
        }
        $this->auditClientAction($clientId, 'update_client_connection_settings', [
            'previous_connection_settings' => self::connectionAuditValues($current),
            'connection_settings' => self::connectionAuditValues($settings),
        ]);
        return $this->redirectToEdit($client, xl('Saved the client connection settings.'));
    }

    private function clientIdAction(string $clientId, Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        $client = $this->clientRepo->getClientEntity($clientId);
        $headers = ['Cache-Control' => 'no-store, private'];
        if ($client === false) {
            return new JsonResponse(null, Response::HTTP_NOT_FOUND, $headers);
        }
        $this->auditClientAction($clientId, 'read_client_id');
        return new JsonResponse(['value' => $client->getIdentifier()], Response::HTTP_OK, $headers);
    }

    private function clientSecretAction(string $clientId, Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        $headers = ['Cache-Control' => 'no-store, private'];
        try {
            $secret = $this->clientRepo->readClientSecret($clientId);
        } catch (SqlQueryException | CryptoGenException) {
            $this->logger?->error('Failed to read OAuth client secret', ['client' => $clientId]);
            return new JsonResponse(null, Response::HTTP_INTERNAL_SERVER_ERROR, $headers);
        }
        if ($secret === null || $secret === '') {
            return new JsonResponse(null, Response::HTTP_NOT_FOUND, $headers);
        }
        $this->auditClientAction($clientId, 'read_client_secret');
        return new JsonResponse(['value' => $secret], Response::HTTP_OK, $headers);
    }

    private function rotateSecretAction(string $clientId, Request $request): Response
    {
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        $version = $request->request->all()['secretVersion'] ?? null;
        try {
            $rotated = is_string($version) && $this->clientRepo->rotateClientSecret($clientId, $version);
        } catch (SqlQueryException | CryptoGenException) {
            $this->logger?->error('Failed to rotate OAuth client secret', ['client' => $clientId]);
            return $this->redirectToEdit($client, xl('The client secret could not be rotated. Check system logs.'));
        }
        if (!$rotated) {
            return $this->redirectToEdit($client, xl('The client secret has changed or is unavailable. Review the current credentials.'));
        }
        $this->auditClientAction($clientId, 'rotate_client_secret');
        return $this->redirectToEdit($client, xl('Rotated the client secret and revoked existing access and refresh tokens. Copy the new secret to the client application.'));
    }

    /** @return array<string, string|null> */
    private static function connectionAuditValues(ClientConnectionSettings $settings): array
    {
        return [
            'redirect_uri' => implode('|', array_map(self::auditUri(...), explode('|', $settings->redirectUri))),
            'initiate_login_uri' => self::auditUri($settings->launchUri),
            'jwks_uri' => self::auditUri($settings->jwksUri),
            // Legacy inline key sets may contain private material.
            'jwks_sha256' => $settings->jwks === '' ? null : hash('sha256', $settings->jwks),
        ];
    }

    private static function auditUri(string $uri): string
    {
        // Older registrations may have embedded credentials in the URL.
        if (parse_url($uri, PHP_URL_USER) !== null) {
            return '[redacted]';
        }
        return preg_replace_callback(
            '/([?&;])([^?&;=]+)=([^&;]*)/',
            static function (array $match): string {
                $name = strtolower(urldecode($match[2]));
                return in_array($name, ['client_secret', 'password', 'access_token', 'refresh_token', 'token', 'api_key'], true)
                    ? $match[1] . $match[2] . '=[redacted]'
                    : $match[0];
            },
            $uri
        ) ?? '[redacted]';
    }

    /** @param array<string, list<string>|array<string, string|null>> $changes */
    private function auditClientAction(string $clientId, string $action, array $changes = []): void
    {
        $this->eventAuditLogger->newEvent(
            'oauth2',
            $this->session->get('authUser', ''),
            $this->session->get('authProvider', ''),
            1,
            Json::encode([
                'action' => $action,
                'client_id' => $clientId,
                'admin_user_id' => $this->session->get('authUserID', 0),
                ...$changes,
            ], JSON_INVALID_UTF8_SUBSTITUTE)
        );
    }

    /**
     * Replaces a client's scopes with the ones posted. Removing any scope revokes the client's
     * tokens, because a refresh would otherwise keep issuing it. Only ever changes on a POST, and
     * only when the scopes the page showed (expected_scopes) are still the stored ones.
     */
    private function scopesAction(string $clientId, Request $request): Response
    {
        $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        if (!$request->isMethod('POST')) {
            return new Response('', Response::HTTP_METHOD_NOT_ALLOWED, ['Allow' => 'POST']);
        }
        $posted = $request->request->all();
        try {
            $change = (new ClientScopeEditPolicy($this->getScopeRepository()))
                ->change($client, self::postedList($posted, 'scopes'), self::postedList($posted, 'expected_scopes'));
        } catch (ClientScopeRejectedException $ex) {
            return $this->redirectToEdit($client, self::scopeRejectionMessage($ex, $client));
        }
        if (!$change->hasChanges()) {
            return $this->redirectToEdit($client, xl('The scopes are unchanged for') . ' ' . $client->getName());
        }
        try {
            $saved = $this->clientRepo->saveScopes($client, $change->previous, $change->scopes, $change->requiresTokenRevocation());
        } catch (SqlQueryException $ex) {
            return $this->returnFailedToSaveClientResponse($ex, $client);
        }
        if (!$saved) {
            return $this->redirectToEdit($client, self::scopesChangedMessage($client));
        }
        $this->eventAuditLogger->newEvent(
            'oauth2',
            $this->session->get('authUser', ''),
            $this->session->get('authProvider', ''),
            1,
            Json::encode([
                'action' => 'update_client_scopes',
                'client_id' => $client->getIdentifier(),
                'client_name' => $client->getName(),
                'admin_user_id' => $this->session->get('authUserID', 0),
                'previous_scopes' => $change->previous,
                'scopes' => $change->scopes,
                'added_scopes' => $change->added,
                'removed_scopes' => $change->removed,
                'tokens_revoked' => $change->requiresTokenRevocation(),
            ], JSON_INVALID_UTF8_SUBSTITUTE)
        );
        $message = $change->requiresTokenRevocation()
            ? xl('Saved the scopes and revoked the tokens of') . ' ' . $client->getName() . '. ' . xl('Its users must authorize it again.')
            : xl('Saved the scopes of') . ' ' . $client->getName() . '. ' . xl('Added scopes take effect when a user next authorizes it.');
        return $this->redirectToEdit($client, $message);
    }

    /**
     * @param array<array-key, mixed> $posted
     * @return list<string>
     */
    private static function postedList(array $posted, string $field): array
    {
        $values = $posted[$field] ?? [];
        return is_array($values) ? array_values(array_filter($values, is_string(...))) : [];
    }

    private static function scopesChangedMessage(ClientEntity $client): string
    {
        return xl('Someone changed the scopes of') . ' ' . $client->getName() . ' ' . xl('after this page loaded. Review them and save again.');
    }

    private static function scopeRejectionMessage(ClientScopeRejectedException $ex, ClientEntity $client): string
    {
        return match ($ex->rejection) {
            ClientScopeRejection::ChangedSinceLoaded => self::scopesChangedMessage($client),
            ClientScopeRejection::NoScopes => xl('A client needs at least one scope.'),
            ClientScopeRejection::UnknownScope => xl('This server does not offer the scope') . ' ' . $ex->scope,
            ClientScopeRejection::ConfidentialClientOnly => xl('Only a confidential client can hold the scope') . ' ' . $ex->scope,
            ClientScopeRejection::SystemScopeNeedsJwks => xl('A system scope needs the client to have a JSON Web Key Set:') . ' ' . $ex->scope,
        };
    }

    private function redirectToEdit(ClientEntity $client, string $message): Response
    {
        $url = $this->getActionUrl(['edit', $client->getIdentifier()], ['queryParams' => ['message' => $message]]);
        return new Response(null, Response::HTTP_SEE_OTHER, ['Location' => $url]);
    }

    private function enableAuthorizationFlowSkipAction(string $clientId): Response
    {
         $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        $message = xl('Enabled Authorization Flow Skip') . " " . $client->getName();
        return $this->handleAuthorizationFlowSkipAction($client, true, $message);
    }
    private function disableAuthorizationFlowSkipAction(string $clientId): Response
    {
         $client = $this->clientRepo->getClientEntity($clientId);
        if ($client === false) {
            return $this->notFoundAction();
        }
        $message = xl('Disabled Authorization Flow Skip') . " " . $client->getName();
        return $this->handleAuthorizationFlowSkipAction($client, false, $message);
    }
    private function handleAuthorizationFlowSkipAction(ClientEntity $client, bool $skipFlow, string $successMessage): Response
    {
        $client->setSkipEHRLaunchAuthorizationFlow($skipFlow);
        try {
            $this->clientRepo->saveSkipEHRLaunchFlow($client, $skipFlow);
            $url = $this->getActionUrl(['edit', $client->getIdentifier()], ["queryParams" => ['message' => $successMessage]]);
            return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
        } catch (\Throwable $ex) {
            return $this->returnFailedToSaveClientResponse($ex, $client);
        }
    }

    /**
     * @param Exception $ex
     */
    private function returnFailedToSaveClientResponse(\Throwable $ex, ClientEntity $client): Response
    {
        $this->logger?->error(
            "Failed to save client",
            [
                "exception" => $ex->getMessage(), "trace" => $ex->getTraceAsString()
                , 'client' => $client->getIdentifier()
            ]
        );

        $message = xl('Client failed to save. Check system logs');
        $url = $this->getActionUrl(['edit', $client->getIdentifier()], ["queryParams" => ['message' => $message]]);
        return new Response(null, Response::HTTP_TEMPORARY_REDIRECT, ['Location' => $url]);
    }
}
