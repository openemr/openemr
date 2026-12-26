<?php

/**
 * Finds or creates the telehealth registration for providers and patients.
 *
 * @package openemr
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2023 Comlink Inc <https://comlinkinc.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Comlink\OpenEMR\Modules\TeleHealthModule\Services;

use Comlink\OpenEMR\Modules\TeleHealthModule\Exception\TelehealthProviderNotEnrolledException;
use Comlink\OpenEMR\Modules\TeleHealthModule\Exception\TeleHealthProviderSuspendedException;
use Comlink\OpenEMR\Modules\TeleHealthModule\Exception\TelehealthProvisioningServiceRequestException;
use Comlink\OpenEMR\Modules\TeleHealthModule\Repository\TeleHealthProviderRepository;
use Comlink\OpenEMR\Modules\TeleHealthModule\Repository\TeleHealthUserRepository;

class TeleHealthProvisioningService
{
    public function __construct(private readonly TeleHealthUserRepository $telehealthUserRepo, private readonly TeleHealthProviderRepository $providerRepository, private readonly TeleHealthRemoteRegistrationService $telehealthRegistration)
    {
    }

    /**
     * @return TeleHealthRemoteRegistrationService
     */
    public function getRemoteRegistrationService(): TeleHealthRemoteRegistrationService
    {
        return $this->telehealthRegistration;
    }
    /**
     * @param $user - a user as returned from UserService
     * @return \Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser|null
     * @throws TelehealthProvisioningServiceRequestException
     */
    public function getOrCreateTelehealthProvider($user): ?\Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser
    {
        $providerTelehealthSettings = $this->telehealthUserRepo->getUser($user['uuid']);
        if (empty($providerTelehealthSettings)) {
            if ($this->providerRepository->isEnabledProvider($user['id'])) {
                if ($this->telehealthRegistration->createUserRegistration($user)) {
                    $providerTelehealthSettings = $this->telehealthUserRepo->getUser($user['uuid']);
                } else {
                    throw new TelehealthProvisioningServiceRequestException("Could not create telehealth registration for user " . $user['uuid']);
                }
            } else {
                // we should never hit this situation as we are supposed to prevent launching of appointments on the client side of things.
                throw new TelehealthProviderNotEnrolledException("Provider is either suspended or not enrolled in telehealth. Cannot create telehealth registration for user " . $user['uuid']);
            }
        } elseif (!$providerTelehealthSettings->getIsActive()) {
            // provider is disabled... can't launch settings with this provider
            throw new TeleHealthProviderSuspendedException("Provider's telehealth subscription is suspended for user " . $user['uuid']);
        }
        return $providerTelehealthSettings;
    }

    /**
     * @param $patient
     * @return \Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser|null
     * @throws TelehealthProvisioningServiceRequestException
     */
    public function getOrCreateTelehealthPatient($patient): ?\Comlink\OpenEMR\Modules\TeleHealthModule\Models\TeleHealthUser
    {
        $telehealthSettings = $this->telehealthUserRepo->getUser($patient['uuid']);
        if (empty($telehealthSettings)) {
            if ($this->telehealthRegistration->createPatientRegistration($patient)) {
                $telehealthSettings = $this->telehealthUserRepo->getUser($patient['uuid']);
            } else {
                throw new TelehealthProvisioningServiceRequestException("Could not create video registration for patient " . $patient['uuid']);
            }
        }
        return $telehealthSettings;
    }
}
