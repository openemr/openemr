<?php

/**
 * GenerateAccessTokenTestCommand is a command that generates an access token for a test client
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2023 Discover and Change, Inc. <snielson@discoverandchange.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Common\Command;

use DateInterval;
use DateTimeImmutable;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Entities\RefreshTokenEntityInterface;
use League\OAuth2\Server\Exception\UniqueTokenIdentifierConstraintViolationException;
use League\OAuth2\Server\ResponseTypes\BearerTokenResponse;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\OAuth2KeyConfig;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\AccessTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\RefreshTokenEntity;
// use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ServerScopeListEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\AccessTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\RefreshTokenRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\UserTokenVersionGuard;
use OpenEMR\Common\Http\Psr17Factory;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\FHIR\SMART\SmartLaunchController;
use OpenEMR\Services\IGlobalsAware;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Trait\GlobalInterfaceTrait;
use OpenEMR\Services\TrustedUserService;
use OpenEMR\Services\UserService;
use Random\RandomException;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\HttpFoundation\Session\Storage\MockFileSessionStorage;

class GenerateAccessTokenCommand extends Command implements IGlobalsAware
{
    use GlobalInterfaceTrait;

    const MAX_GENERATION_ATTEMPTS = 5;

    const ACCESS_TOKEN_IDENTIFIER_RANDOM_BYTES_LENGTH = 40;

    protected function configure(): void
    {
        $this
            ->setName('openemr-dev:api-generate-access-token')
            ->setDescription("Utility class to help test api clients by generating an access token for a test client")
            ->addUsage('--site=default')
            ->setDefinition(
                new InputDefinition([
                    new InputOption('site', 's', InputOption::VALUE_REQUIRED, 'Name of site', 'default'),
                    new InputOption('client-id', 'c', InputOption::VALUE_REQUIRED, 'The client identifier to generate an access token using the password grant'),
                    new InputOption('resources', 'r', InputOption::VALUE_REQUIRED, 'Fhir resources to allow access to (comma separated list)', ''),
                    new InputOption('contexts', 'x', InputOption::VALUE_REQUIRED, 'Fhir contexts to use (comma separated list)', 'user'),
                    new InputOption('operations', 'o', InputOption::VALUE_REQUIRED, 'Fhir operations to grant', ''),
                    new InputOption('force-system-user', 'su', InputOption::VALUE_NONE, 'Force the system user to be used for system scopes'),
                    new InputOption('scopes', 'sc', InputOption::VALUE_REQUIRED, 'Scopes to use for access token (overrides all other scope options)', ''),
                    new InputOption('patient', 'p', InputOption::VALUE_REQUIRED, 'Patient uuid to use for bound launch/patient or launch context', ''),
                ])
            );
    }
    /**
     * Execute the command and spit any output to STDOUT and errors to STDERR
     */
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        // going to hit the github api endpoint for the milestone given in the api
        $clientId = $input->getOption('client-id');
        $symfonyStyler = new SymfonyStyle($input, $output);

        try {
            if (empty($clientId)) {
                $symfonyStyler->error("Client ID is required to generate an access token.");
                return Command::FAILURE;
            }

            $usernameInput = $symfonyStyler->ask("Enter username to use for access token generation (leave blank for default):", 'admin');
            $username = is_string($usernameInput) ? $usernameInput : '';
            $password = $symfonyStyler->askHidden("Enter password to use for access token generation:");
            if (empty($username) || empty($password)) {
                $symfonyStyler->error("Username and password are required to generate an access token.");
                return Command::FAILURE;
            }
            // REMOTE_ADDR is required for AuthUtils::confirmPassword
            $_SERVER['REMOTE_ADDR'] = '127.0.0.1'; // Set a default IP address for the session
            $auth = new AuthUtils();
            if (!$auth->confirmPassword($username, $password)) {
                $symfonyStyler->error("Invalid username or password.");
                unset($password);
                unset($username);
                return Command::FAILURE;
            }

            unset($password);

            if ($input->getOption('force-system-user')) {
                $username = UserService::SYSTEM_USER_USERNAME;
                if (AclMain::aclCheckCore("super", "admin", $username) === false) {
                    $symfonyStyler->error("User $username does not have admin/super privileges required to generate access token.");
                    return Command::FAILURE;
                }
            }

            $userService = new UserService();
            $user = $userService->getUserByUsername($username);
            if ($user === false) {
                $symfonyStyler->error("User $username not found.");
                return Command::FAILURE;
            }

            // Capture the user_token_version before saving any token, so a
            // user-wide revocation invalidates in-flight issuance. The user
            // authenticated via password is a staff user with a users row.
            UserTokenVersionGuard::capture($user['uuid'], 'staff');

            $clientRepository = new ClientRepository();
            $client = $clientRepository->getClientEntity((string) $clientId);
            if (empty($client)) {
                $symfonyStyler->error("Client with ID $clientId not found.");
                return Command::FAILURE;
            }
            if (!$client->isEnabled()) {
                $symfonyStyler->error("Client with ID $clientId is not enabled.");
                return Command::FAILURE;
            }

            $scopes = $this->getScopesFromInput($input, $client);
            $hasOfflineScope = !empty(array_filter($scopes, static fn($scope): bool => $scope->getIdentifier() === 'offline_access'));
//            $scopes = array_map(function($scope): ScopeEntity { $entity = new ScopeEntity(); $entity->setIdentifier($scope); return $entity; }
//            , $scopeIdentifiers);
            $session = new Session(new MockFileSessionStorage());
            $session->set('trusted', 1); // just to have something in the cache
            $accessTokenRepository = new AccessTokenRepository(new ServerConfig(), $session);
//            $accessTokenRepository = new AccessTokenRepository();
            $token = $accessTokenRepository->getNewToken($client, $scopes);
            if ($input->getOption('patient')) {
                $patientService = new PatientService();
                $result = $patientService->search(['uuid' => new TokenSearchField('uuid', [$input->getOption('patient')], true)]);
                if ($result->hasData()) {
                    $accessTokenRepository->setContextForNewTokens([
                        'patient' => $input->getOption('patient')
                    ]);
                } else {
                    $symfonyStyler->error("Patient identifier " . $input->getOption('patient') . " not found.");
                    return Command::FAILURE;
                }
            }

            // we could allow the cli to determine the access token expiration time, but for now we will set it to 1 hour
            $token->setExpiryDateTime((new DateTimeImmutable())->add(new DateInterval("PT1H"))); // 1 hour expiration
            $oauth2KeyConfig = new OAuth2KeyConfig($this->globalsBag->get('OE_SITE_DIR'));
//            $oauth2KeyConfig = new OAuth2KeyConfig();
            $oauth2KeyConfig->configKeyPairs();
            $keyLocation = $oauth2KeyConfig->getPrivateKeyLocation();
            $privateKey = new CryptKey($keyLocation, $oauth2KeyConfig->getPassPhrase());
            $token->setPrivateKey($privateKey);
            $token->setUserIdentifier($user['uuid']);
            $psrResponse = (new Psr17Factory())->createResponse();
            $bearerTokenResponse = new  BearerTokenResponse();
            $bearerTokenResponse->setEncryptionKey($oauth2KeyConfig->getEncryptionKey());
            $maxGenerationAttempts = self::MAX_GENERATION_ATTEMPTS;

            while ($maxGenerationAttempts-- > 0) {
                $token->setIdentifier($this->generateUniqueIdentifier());
                try {
                    $accessTokenRepository->persistNewAccessToken($token);
                    break;
                } catch (UniqueTokenIdentifierConstraintViolationException $e) {
                    if ($maxGenerationAttempts === 0) {
                        throw $e;
                    }
                }
            }
            $symfonyStyler->success("Access token successfully generated.");
            $symfonyStyler->table([
                'Access Token ID',
                'Expires At',
                'Client ID'
            ], [
                [
                    $token->getIdentifier(),
                    $token->getExpiryDateTime()->format('Y-m-d H:i:s'),
                    $clientId,
                ]
            ]);
            $bearerTokenResponse->setAccessToken($token);
            $scopeIdentifiers = array_map(fn($scope): string => $scope->getIdentifier(), $scopes);
            if ($hasOfflineScope) {
                $refreshToken = $this->generateRefreshToken($token, $client, $scopeIdentifiers, $session);
                $symfonyStyler->success("Refresh token successfully generated.");
                $bearerTokenResponse->setRefreshToken($refreshToken);
            }
            $this->saveTrustedUser($session, $token, $client, $scopeIdentifiers);
            $bearerTokenResponse->setPrivateKey($privateKey);
            $response = $bearerTokenResponse->generateHttpResponse($psrResponse);
            $response->getBody()->rewind();
            $jsonResponse = $response->getBody()->getContents();
            $symfonyStyler->info("scopes");
            $symfonyStyler->info($scopeIdentifiers);
            $symfonyStyler->info("Bearer Token Response");
            $symfonyStyler->text($jsonResponse);
            return Command::SUCCESS;
        } catch (\Throwable $e) {
            $symfonyStyler->error("Error creating access token : " . $e->getMessage());
            $symfonyStyler->error($e->getTraceAsString());
            return Command::FAILURE;
        }
    }

    /**
     * @throws UniqueTokenIdentifierConstraintViolationException
     * @throws RandomException
     */
    private function generateRefreshToken(AccessTokenEntity $token, ClientEntity $client, array $scopeIdentifiers, SessionInterface $session): RefreshTokenEntity|RefreshTokenEntityInterface
    {
        $refreshRepository = new RefreshTokenRepository(true);

        $refreshToken = $refreshRepository->getNewRefreshToken();
        $refreshToken->setAccessToken($token);
        $refreshToken->setExpiryDateTime((new DateTimeImmutable())->add(new DateInterval("P3M"))); // 3 months expiration for refresh token
        $maxGenerationAttempts = self::MAX_GENERATION_ATTEMPTS;
        while ($maxGenerationAttempts-- > 0) {
            $refreshToken->setIdentifier($this->generateUniqueIdentifier());
            try {
                $refreshRepository->persistNewRefreshToken($refreshToken);
                return $refreshToken;
            } catch (UniqueTokenIdentifierConstraintViolationException $e) {
                if ($maxGenerationAttempts === 0) {
                    throw $e;
                }
            }
        }
        throw new RuntimeException("Failed to generate unique refresh token after " . self::MAX_GENERATION_ATTEMPTS . " attempts");
    }

    /**
     * @throws RandomException
     */
    private function generateUniqueIdentifier(): string
    {
        return bin2hex(random_bytes(self::ACCESS_TOKEN_IDENTIFIER_RANDOM_BYTES_LENGTH));
    }

    /**
     * @return ScopeEntity[]
     */
    protected function getScopesFromInput(InputInterface $input, ClientEntity $client): array
    {
        $scopeIdentifiers = $client->getScopes();
        // if we have been given specific resources then we will limit the scopes to those resources
        if (!empty($input->getOption('scopes'))) {
            $requestedScopes = array_map(trim(...), explode(',', (string) $input->getOption('scopes')));
            $scopeIdentifiers = array_unique($requestedScopes);
        } elseif (!empty($input->getOption('resources'))) {
            $contextsOpt = $input->getOption('contexts');
            if (!empty($contextsOpt)) {
                $contexts = is_string($contextsOpt) ? $contextsOpt : '';
                $requestedContexts = array_map(trim(...), explode(',', $contexts));
            }
            if (empty($requestedContexts)) {
                $requestedContexts = ['user'];
            }
            // if we have been given specific resources then we will limit the scopes to those resources
            if (!empty($input->getOption('resources'))) {
                $requestedResources = array_map(trim(...), explode(',', (string) $input->getOption('resources')));
                foreach ($requestedContexts as $context) {
                    $fhirScopes = array_map(fn($resource): string => "{$context}/{$resource}.rs", $requestedResources);
                }
                $scopeList = new ServerScopeListEntity();

                $scopeIdentifiers = array_unique(array_merge($fhirScopes, $scopeList->requiredSmartOnFhirScopes()));
            }

            // add any operations requested
            $operationsOpt = $input->getOption('operations');
            if (!empty($operationsOpt)) {
                $operations = is_string($operationsOpt) ? $operationsOpt : '';
                $requestedOperations = array_map(trim(...), explode(',', $operations));
                $scopeIdentifiers = array_unique(array_merge($scopeIdentifiers, $requestedOperations));
            }
        }

        if (
            in_array(SmartLaunchController::CLIENT_APP_STANDALONE_LAUNCH_SCOPE, $scopeIdentifiers)
            || in_array(SmartLaunchController::CLIENT_APP_REQUIRED_LAUNCH_SCOPE, $scopeIdentifiers)
        ) {
            // verify our input has a patient specified in our context
            if (!$input->getOption('patient')) {
                throw new \InvalidArgumentException("Cannot use launch/patient or launch scope without specifying a patient context via the --patient argument");
            }
        }
        return array_map(ScopeEntity::createFromString(...), $scopeIdentifiers);
    }

    private function saveTrustedUser(SessionInterface $session, AccessTokenEntity $token, ClientEntity $client, array $scopeIdentifiers): void
    {
        // we will save our trusted user
        $trustedUserService = new TrustedUserService();
        $sessionCache = json_encode($session->all());
        $trustedUserService->saveTrustedUser($client->getIdentifier(), $token->getUserIdentifier(), $scopeIdentifiers, 1, '', $sessionCache, 'password_grant');
    }
}
