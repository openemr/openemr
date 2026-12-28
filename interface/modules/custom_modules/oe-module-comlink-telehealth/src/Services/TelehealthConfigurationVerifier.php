<?php

/**
 * Verifies the Comlink telehealth configuration and provisioning of users.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2023 Comlink Inc <https://comlinkinc.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Comlink\OpenEMR\Modules\TeleHealthModule\Services;

use Comlink\OpenEMR\Modules\TeleHealthModule\Exception\TelehealthProvisioningServiceRequestException;
use Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser;
use Comlink\OpenEMR\Modules\TeleHealthModule\Repository\TeleHealthUserRepository;
use Comlink\OpenEMR\Modules\TeleHealthModule\TelehealthGlobalConfig;
use Comlink\OpenEMR\Modules\TeleHealthModule\Util\TelehealthAuthUtils;
use GuzzleHttp\Client;
use Psr\Log\LoggerInterface;

class TelehealthConfigurationVerifier
{
    private readonly Client $httpClient;

    /**
     * @var TeleHealthRemoteRegistrationService $telehealthRegistration
     */
    private readonly TeleHealthRemoteRegistrationService $telehealthRegistration;


    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly TeleHealthProvisioningService $provisioningService,
        private readonly TeleHealthUserRepository $userRepository,
        private readonly TelehealthGlobalConfig $config
    ) {
        $this->httpClient = new Client();
        $this->telehealthRegistration = $this->provisioningService->getRemoteRegistrationService();
    }

    public function verifyInstallationSettings($user)
    {
        // using a json object so we can add additional checks / messages later
        $resultObject = [
            'status' => 'error'
            ,'message' => xlt('Could not verify settings')
        ];

        $config = $this->config;
        if (!$config->isTelehealthCoreSettingsConfigured()) { // no settings saved, means we can't continue.
            $resultObject['message'] = xlt('Telehealth settings must be saved to verify configuration');
        } elseif (!$config->isTelehealthConfigured()) {
            $resultObject['message'] = xlt('Telehealth settings portal is not setup for patient session invitations');
        } else {
            try {
                // for existing users we need to make sure we can issue operations on the user so we are going to
                // suspend and activate the user to make sure we can do this.
                // TODO: @adunsulag if comlink provides a better mechanism for api health checks we can use that instead
                if ($this->isProvisionedUser($user)) {
                    $provider = $this->suspendAndActivateUser($user);
                } else {
                    // provision the user through the normal process
                    $provider = $this->provisioningService->getOrCreateTelehealthProvider($user);
                }
                if (!$provider instanceof TeleHealthUser) {
                    throw new TelehealthProvisioningServiceRequestException('Could not find the telehealth user after provisioning');
                }
                $bridgeSettings = $this->getVerifyBridgeSettings($provider);
                http_response_code(200);
                $resultObject['message'] = xlt('Settings verified');
                $resultObject['status'] = 'success';
                $resultObject['bridgeSettings'] = $bridgeSettings;
            } catch (\Throwable $exception) {
                $this->logger->error(
                    "Failed to verify telehealth connection settings" . $exception->getMessage(),
                    ['exception' => $exception]
                );
                $resultObject["message"] = xlt("Could not successfully communicate with telehealth servers.  Check that your Telehealth configuration settings are valid.");
            }
        }
        echo json_encode($resultObject);
    }

    private function isProvisionedUser(array $user): bool
    {
        $providerTelehealthSettings = $this->userRepository->getUser($user['uuid']);
        return $providerTelehealthSettings instanceof TeleHealthUser;
    }

    private function suspendAndActivateUser(array $user): ?\Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser
    {
        $providerTelehealthSettings = $this->userRepository->getUser($user['uuid']);
        $didSuspend = $this->telehealthRegistration->suspendUser($providerTelehealthSettings->getUsername(), $providerTelehealthSettings->getAuthToken());
        if ($didSuspend) {
            $didActivate = $this->telehealthRegistration->resumeUser($providerTelehealthSettings->getUsername(), $providerTelehealthSettings->getAuthToken());
            if ($didActivate) {
                return $providerTelehealthSettings;
            } else {
                throw new TelehealthProvisioningServiceRequestException("Could not activate user " . $user['id'] . ' with username ' . $user['username']);
            }
        } else {
            throw new TelehealthProvisioningServiceRequestException("Could not suspend user " . $user['id'] . ' with username ' . $user['username']);
        }
    }

    private function getVerifyBridgeSettings(TeleHealthUser $user): array
    {
        $password = $this->userRepository->decryptPassword($user->getAuthToken());
        $hashedPassword = TelehealthAuthUtils::getFormattedPassword($password);
        return ["userId" => $user->getUsername(), "passwordHash" => $hashedPassword
            , "type" => "normal"
            , 'telehealthApiUrl' => $this->config->getTelehealthAPIURI()
            , 'successMessage' => xlj("Successfully verified settings")
            , 'errorMessage' => xlj("Telehealth Video API URI is invalid")
        ];
    }
}
