<?php

/**
 * Handles the API communication with the Comlink telehealth provisioning service.  Activation, suspension, updating,
 * creation of telehealth services for patients and users are handled here.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2022 Comlink Inc <https://comlinkinc.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Comlink\OpenEMR\Modules\TeleHealthModule\Services;

use Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser;
use Comlink\OpenEMR\Modules\TeleHealthModule\Models\UserVideoRegistrationRequest;
use Comlink\OpenEMR\Modules\TeleHealthModule\Repository\TeleHealthUserRepository;
use Comlink\OpenEMR\Modules\TeleHealthModule\TelehealthGlobalConfig;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\GuzzleException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Database\SqlQueryException;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Rfc4122\UuidV4;

class TeleHealthRemoteRegistrationService
{
    /**
     * API url endpoint to send registration requests to.
     */
    private readonly string $apiURL;

    /**
     * UserID for api authentication needed for comlink video service
     */
    private readonly string $apiId;

    /**
     * Password for api authentication needed for comlink video service
     */
    private readonly string $apiPassword;

    /**
     * CMSID for api authentication needed for comlink video service
     */
    private readonly string $apiCMSID;

    /**
     * HTTP client for API requests
     */
    private Client $httpClient;

    /**
     * Unique installation id of the OpenEMR Institution
     */
    private readonly string $institutionId;

    /**
     * Name of the OpenEMR institution
     */
    private readonly string $institutionName;

    /**
     * System logger instance
     */
    private readonly LoggerInterface $logger;

    /**
     * User repository for managing telehealth users
     */
    private TeleHealthUserRepository $userRepository;

    public function __construct(TelehealthGlobalConfig $config, private readonly TelehealthRegistrationCodeService $codeService, ?LoggerInterface $logger = null, ?TeleHealthUserRepository $userRepository = null)
    {
        $this->apiURL = $config->getRegistrationAPIURI();
        $this->apiId = $config->getRegistrationAPIUserId();
        $this->apiPassword = $config->getRegistrationAPIPassword();
        $this->apiCMSID = $config->getRegistrationAPICmsId();
        $this->institutionId = $config->getInstitutionId();
        $this->institutionName = $config->getInstitutionName();
        $this->userRepository = $userRepository ?? new TeleHealthUserRepository();
        // Every call is a JSON POST carrying the API credentials in headers. A redirect would turn it
        // into a GET without the body anyway, so none is followed.
        $this->httpClient = new Client(['allow_redirects' => false]);
        $this->logger = $logger ?? ServiceContainer::getLogger();
    }

    public function createPatientRegistration($patient): bool
    {
        $registrationRequest = new UserVideoRegistrationRequest();
        $registrationRequest->setDbRecordId($patient['id']);
        $registrationRequest->setIsPatient(true);
        $registrationRequest->setUsername($patient['uuid']);
        $registrationRequest->setPassword($this->userRepository->createUniquePassword());
        $registrationRequest->setInstituationId($this->institutionId);
        $registrationRequest->setInstitutionName($this->institutionName);
        $registrationRequest->setFirstName($patient['fname'] ?? null);
        $registrationRequest->setLastName($patient['lname'] ?? null);
        $registrationRequest->setRegistrationCode($this->codeService->generateRegistrationCode());
        $this->logger->debug("createPatientRegistration called");
        $userId = $this->addNewUser($registrationRequest);
        return !empty($userId);
    }

    public function createUserRegistration($user): bool
    {
        $registrationRequest = new UserVideoRegistrationRequest();
        $registrationRequest->setDbRecordId($user['id']);
        $registrationRequest->setIsPatient(false);
        $registrationRequest->setUsername($user['uuid']);
        $registrationRequest->setPassword($this->userRepository->createUniquePassword());
        $registrationRequest->setInstituationId($this->institutionId);
        $registrationRequest->setInstitutionName($this->institutionName);
        $registrationRequest->setFirstName($user['fname'] ?? null);
        $registrationRequest->setLastName($user['lname'] ?? null);
        $registrationRequest->setRegistrationCode($this->codeService->generateRegistrationCode());
        $this->logger->debug("createUserRegistration called");
        $userId = $this->addNewUser($registrationRequest);
        return !empty($userId);
    }

    public function getUserRepository(): TeleHealthUserRepository
    {
        return $this->userRepository;
    }

    /**
     * @return Client
     */
    public function getHttpClient()
    {
        return $this->httpClient;
    }


    /**
     * Allows the http client used for api requests to be set for testing or extension purposes
     */
    public function setHttpClient(Client $client)
    {
        $this->httpClient = $client;
    }

    /**
     * Allows the user repository to be set for testing or extension purposes
     */
    public function setTelehealthUserRepository(TeleHealthUserRepository $userRepository)
    {
        $this->userRepository = $userRepository;
    }

    /**
     * Provisions a new user with the Comlink video api system
     *
     * @return false|int returns false if the user fails to add, otherwise returns the integer id of the provisioned user
     */
    public function addNewUser(UserVideoRegistrationRequest $request)
    {
        if (!$request->isValid()) {
            throw new \InvalidArgumentException("request is missing username, password, or institutionId");
        }

        $securePassword = $request->getPassword();
        $request->setPassword($this->userRepository->decryptPassword($securePassword));
        $httpDataRequest = $request->toArray();

        $response = $this->sendAPIRequest($this->getEndpointUrl("userprovision"), $httpDataRequest);

        if ($response['status'] != 200) {
            $this->logger->error(
                "TeleHealthRemoteRegistrationService: Failed to provision user {username}",
                ['username' => $request->getUsername(), ...$this->responseLogContext($response, 'userprovision')]
            );
            return false;
        }

        $userSaveRecord = new TeleHealthUser();
        try {
            $userSaveRecord->setIsPatient($request->isPatient());
            $userSaveRecord->setDbRecordId($request->getDbRecordId());
            $userSaveRecord->setUsername($request->getUsername());
            $userSaveRecord->setAuthToken($securePassword);
            $userSaveRecord->setDateRegistered(new \DateTime());
            $userSaveRecord->setIsActive(true);
            $userSaveRecord->setRegistrationCode($request->getRegistrationCode());
            $userId = $this->userRepository->saveUser($userSaveRecord);
            $this->logger->debug("Registered user on comlink api ", ['username' => $request->getUsername(), 'id' => $userId]);
        } catch (SqlQueryException $exception) {
            $this->logger->error(
                "User registered on comlink api but did not save to database",
                [
                    'exceptionClass' => $exception::class,
                    'username' => $request->getUsername(),
                    'isPatient' => $request->isPatient(),
                ]
            );
            throw $exception;
        }
        return $userId;
    }

    private function getEndpointUrl(string $endpoint): string
    {
        return $this->apiURL . $endpoint;
    }

    public function populateRequestFromUser(TeleHealthUser $user): UserVideoRegistrationRequest
    {
        $request = new UserVideoRegistrationRequest();
        $request->setRegistrationCode($user->getRegistrationCode())
            ->setUsername($user->getUsername())
            ->setPassword($user->getAuthToken())
            ->setDbRecordId($user->getId())
            ->setIsPatient($user->getIsPatient())
            ->setInstitutionName($this->institutionName)
            ->setInstituationId($this->institutionId);
        return $request;
    }

    /**
     * Updates an existing provisioned user with the Comlink video api system.  Everything but username can be changed
     *
     * @return false|int returns false if the user fails to update, otherwise returns the integer id of the updated user
     */
    public function updateUserFromRequest(UserVideoRegistrationRequest $request)
    {
        if (!$request->isValid()) {
            throw new \InvalidArgumentException("request is missing username, password, or institutionId");
        }

        // first make sure we can do the api request
        $dbUserRecord = $this->userRepository->getUser($request->getUsername());
        if (empty($dbUserRecord)) {
            throw new \BadMethodCallException("user does not exist for username " . $request->getUsername());
        }

        $securePassword = $request->getPassword();
        $request->setPassword($this->userRepository->decryptPassword($securePassword));
        $httpDataRequest = $request->toArray();

        $response = $this->sendAPIRequest($this->getEndpointUrl("userupdate"), $httpDataRequest);

        if ($response['status'] != 200) {
            $this->logger->error(
                "TeleHealthRemoteRegistrationService: Failed to update provisioned user {username}",
                ['username' => $request->getUsername(), ...$this->responseLogContext($response, 'userupdate')]
            );
            return false;
        }

        $dbUserRecord->setAuthToken($securePassword);
        $dbUserRecord->setIsActive(true);
        $dbUserRecord->setRegistrationCode($request->getRegistrationCode());
        $userId = $this->userRepository->saveUser($dbUserRecord);
        $this->logger->debug("Updated user on comlink api ", ['username' => $request->getUsername(), 'id' => $userId]);
        return $userId;
    }

    public function suspendUser(string $username, string $password): bool
    {
        // first make sure we can do the api request
        $dbUserRecord = $this->userRepository->getUser($username);
        if (empty($dbUserRecord)) {
            throw new \BadMethodCallException("user does not exist for username " . $username);
        }

        $decryptedPassword = $this->userRepository->decryptPassword($password);
        $httpDataRequest = ['userName' => $username, 'passwordString' => $decryptedPassword];
        $decryptedPassword = null;

        $response = $this->sendAPIRequest($this->getEndpointUrl("usersuspend"), $httpDataRequest);
        unset($httpDataRequest['passwordString']);

        if ($response['status'] != 200) {
            $this->logger->error(
                "TeleHealthRemoteRegistrationService: Failed to suspend user {username}",
                ['username' => $username, ...$this->responseLogContext($response, 'usersuspend')]
            );
            return false;
        }

        $this->logger->debug("Suspended user on comlink api ", ['username' => $username]);
        $dbUserRecord->setIsActive(false);
        $this->userRepository->saveUser($dbUserRecord);
        return true;
    }

    public function resumeUser(string $username, string $password): bool
    {
        // first make sure we can do the api request
        $dbUserRecord = $this->userRepository->getUser($username);
        if (empty($dbUserRecord)) {
            throw new \BadMethodCallException("user does not exist for username " . $username);
        }

        $passwordString = $this->userRepository->decryptPassword($password);
        $httpDataRequest = ['userName' => $username, 'passwordString' => $passwordString];
        $passwordString = null; // clear out passwords in memory

        $response = $this->sendAPIRequest($this->getEndpointUrl("userresume"), $httpDataRequest);
        $httpDataRequest = null; // clear out passwords in memory
        if ($response['status'] != 200) {
            $this->logger->error(
                "TeleHealthRemoteRegistrationService: Failed to resume user {username}",
                ['username' => $username, ...$this->responseLogContext($response, 'userresume')]
            );
            return false;
        }

        $this->logger->debug("Resumed user on comlink api ", ['username' => $username]);
        $dbUserRecord->setIsActive(true);
        $this->userRepository->saveUser($dbUserRecord);
        return true;
    }

    public function deactivateUser(string $username, string $password): bool
    {
        // first make sure we can do the api request
        $dbUserRecord = $this->userRepository->getUser($username);
        if (empty($dbUserRecord)) {
            throw new \BadMethodCallException("user does not exist for username " . $username);
        }

        $httpDataRequest = ['userName' => $username, 'passwordString' => $password];

        $response = $this->sendAPIRequest($this->getEndpointUrl("userresume"), $httpDataRequest);

        if ($response['status'] != 200) {
            $this->logger->error(
                "TeleHealthRemoteRegistrationService: Failed to deactivate user {username}",
                ['username' => $username, ...$this->responseLogContext($response, 'userresume')]
            );
            return false;
        }

        $this->logger->debug("Deactivated user on comlink api ", ['username' => $username]);
        $dbUserRecord->setIsActive(false);
        $this->userRepository->saveUser($dbUserRecord);
        return true;
    }

    public function verifyProvisioningServiceIsValid(): array
    {
        $randomUuid = UuidV4::uuid4()->toString();
        $randomPassword = UuidV4::uuid4()->toString();

        // if we are not authorized we will get a 401 response from this.
        $response = $this->sendAPIRequest($this->getEndpointUrl('usersuspend'), ['userName' => $randomUuid, 'passwordString' => $randomPassword]);
        return ['status' => $response['internalStatus'], 'message' => $response['internalError']];
    }

    private function sendAPIRequest(string $endpointUrl, array $body): array
    {
        // because this could be an already existing event we've tried saving before we decode the json, even though
        // on the first event notification we may be doubling the work
        $client = $this->getHttpClient();
        $internalErrorResponse = null;
        $bodyResponse = null;
        $statusCode = 500;
        $internalStatusCode = 200;

        try {
            $httpRequestOptions = [
                "headers" => [
                    "SvcmgrTk1" => $this->apiId
                    ,"SvcmgrTk2" => $this->apiPassword
                    ,"SvcmgrTk3" => $this->apiCMSID
                ],
                "body" => json_encode($body),
                // Set per request too, so a client given through setHttpClient() also stops at a redirect.
                "allow_redirects" => false,
            ];
            $response = $client->post($endpointUrl, $httpRequestOptions);
            $statusCode = $response->getStatusCode();
            $response->getBody()->rewind();
            $bodyResponse = $response->getBody()->getContents();
            if ($statusCode >= 300 && $statusCode < 400) {
                // Redirects aren't followed, so the endpoint was never reached.
                $internalStatusCode = $statusCode;
                $internalErrorResponse = 'The registration endpoint answered with a redirect, which is not followed';
            }
        } catch (GuzzleException $exception) {
            $endpointPath = parse_url($endpointUrl, PHP_URL_PATH);
            $this->logger->error(
                "TeleHealthRemoteRegistrationService: Failed to send registration request to {endpointPath}",
                [
                    'endpointPath' => is_string($endpointPath) ? $endpointPath : '',
                    'exceptionClass' => $exception::class,
                    'code' => $exception->getCode(),
                ]
            );
            if ($exception->getCode() == 401) { // unauthorized exception meaning the credentials are incorrect
                $statusCode = 401;
            }
            $internalErrorResponse = $exception->getMessage();
            $internalStatusCode = $exception->getCode();
        }

        return ['status' => $statusCode, 'internalStatus' => $internalStatusCode, 'bodyResponse' => $bodyResponse, 'internalError' => $internalErrorResponse];
    }

    /**
     * Return minimal non-sensitive response metadata for error logs.
     *
     * @param array<mixed> $response
     * @return array{status: mixed, internalStatus: mixed, endpoint: string}
     */
    private function responseLogContext(array $response, string $endpoint): array
    {
        return [
            'status' => $response['status'] ?? null,
            'internalStatus' => $response['internalStatus'] ?? null,
            'endpoint' => $endpoint,
        ];
    }
}
