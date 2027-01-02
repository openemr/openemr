<?php

/**
 * Handles the building and aggregation of SMART on FHIR session context information that are returned in the Access
 * Token request response body.  These include context information such as selected patient, launch, encounter, etc.
 *
 * @see http://hl7.org/fhir/smart-app-launch/scopes-and-launch-context/index.html
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Nielson <stephen@nielson.org>
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2022 Stephen Nielson <stephen@nielson.org>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

use League\OAuth2\Server\Entities\ScopeEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ScopeEntity;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\FHIR\SMART\SmartLaunchController;
use OpenEMR\FHIR\SMART\SMARTLaunchToken;
use OpenEMR\RestControllers\SMART\SMARTAuthorizationController;
use OpenEMR\Services\FHIR\UtilsService;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

class SMARTSessionTokenContextBuilder
{
    use LoggerAwareTrait;

    public function __construct(private ServerConfig $serverConfig, private SessionInterface $session)
    {
    }

    /**
     * @throws OAuthServerException
     */
    public function getEHRLaunchContext(): array
    {
        $launch = $this->session->get('launch');
        $this->logger()->debug("SMARTSessionTokenContextBuilder->getEHRLaunchContext() launch context is", ['launch' => $launch]);
        if (empty($launch)) {
            return [];
        }
        $context = [];
        try {
            $launchToken = SMARTLaunchToken::deserializeToken($launch);
            $this->logger()->debug(
                "SMARTSessionTokenContextBuilder->getEHRLaunchContext() decoded launch context is",
                ['patient' => $launchToken->getPatient(), 'encounter' => $launchToken->getEncounter(), 'intent' => $launchToken->getIntent()]
            );

            $this->assertLaunchMatchesLogin($launchToken);

            // we assume that if a patient is provided we are already displaying the patient
            // we may in the future need to adjust the need_patient_banner depending on the 'intent' chosen.
            if (!empty($launchToken->getPatient())) {
                $context['patient'] = $launchToken->getPatient();
                $context['need_patient_banner'] = false;
            }
            if (!empty($launchToken->getEncounter())) {
                $context['encounter'] = $launchToken->getEncounter();
            }
            if (!empty($launchToken->getIntent())) {
                $context['intent'] = $launchToken->getIntent();
            }
            $fhirContext = [];
            if (!empty($launchToken->getAppointmentUuid())) {
                // Preserve the existing appointment launch context while allowing additional FHIR references.
                $fhirContext[] = UtilsService::createRelativeReference('Appointment', $launchToken->getAppointmentUuid());
            }
            foreach ($launchToken->getFhirContext() as $fhirContextReference) {
                $fhirContext[] = $fhirContextReference;
            }
            if ($fhirContext !== []) {
                $context['fhirContext'] = $fhirContext;
            }
            $appContext = $launchToken->getAppContext();
            if ($appContext !== null && $appContext !== '') {
                $context['appContext'] = $appContext;
            }
            $context['smart_style_url'] = $this->getSmartStyleURL();
        } catch (\JsonException | \InvalidArgumentException $ex) {
            $this->logger()->error("SMARTSessionTokenContextBuilder->getEHRLaunchContext() Failed to decode launch context parameter", ['exception' => $ex]);
            throw new OAuthServerException("Invalid launch parameter", 0, 'invalid_launch_context', previous: $ex);
        }
        $this->logger()->debug("SMARTSessionTokenContextBuilder->getEHRLaunchContext() ehr launch context is ", $context);
        return $context;
    }

    /**
     * A patient may only use a launch for themselves, and a portal launch only by that patient.
     *
     * A patient login sets the session's user_id to the patient's uuid and its puuid to the same value; a staff login
     * (with or without a selected patient) never does. A launch naming another patient, or a portal launch used by
     * anyone but its patient, is refused rather than handed to the app as its context.
     *
     * @throws OAuthServerException
     */
    private function assertLaunchMatchesLogin(SMARTLaunchToken $launchToken): void
    {
        $userId = $this->session->get('user_id');
        $loggedInPatient = $this->session->get('puuid');
        $isPatientLogin = is_string($userId) && $userId !== '' && $userId === $loggedInPatient;
        $launchPatient = $launchToken->getPatient();
        $isPortalLaunch = $launchToken->getIntent() === SMARTLaunchToken::INTENT_PATIENT_PORTAL;

        if ($isPatientLogin && $launchPatient !== $loggedInPatient) {
            throw new OAuthServerException("Launch context is not for the logged in patient", 0, 'invalid_launch_context');
        }
        if ($isPortalLaunch && !$isPatientLogin) {
            throw new OAuthServerException("A patient portal launch must be used by its patient", 0, 'invalid_launch_context');
        }
    }

    public function getContextForScopesWithExistingContext(array $context, array $scopes): array
    {
        $returnContext = [];
        $populateKeys = ['patient'];
        if ($this->isStandaloneLaunchPatientRequest($scopes)) {
            $returnContext = [
                'need_patient_banner' => true
                ,'smart_style_url' => $this->getSmartStyleURL()
            ];
        } elseif ($this->isEHRLaunchRequest($scopes)) {
            $returnContext = [
                'need_patient_banner' => false
                ,'smart_style_url' => $this->getSmartStyleURL()
            ];
            $populateKeys[] = 'encounter';
            $populateKeys[] = 'intent';
            $populateKeys[] = 'fhirContext';
            $populateKeys[] = 'appContext';
        }

        // populate any values we have from our orig context into our return array
        foreach ($populateKeys as $item) {
            if (isset($context[$item])) {
                $returnContext[$item] = $context[$item];
            }
        }
        return $returnContext;
    }

    /**
     * @throws OAuthServerException
     */
    public function getContextForScopes(array $scopes): array
    {
        $context = [];
        $this->logger()->debug("SMARTSessionTokenContextBuilder->getContextForScopes()");
        if ($this->isStandaloneLaunchPatientRequest($scopes)) {
            $context = $this->getStandaloneLaunchContext();
        } elseif ($this->isEHRLaunchRequest($scopes)) {
            $context = $this->getEHRLaunchContext();
        }
        return $context;
    }

    public function getStandaloneLaunchContext(): array
    {
        $context = [];
        if (empty($this->session->get('puuid'))) {
            return $context;
        }
        $context['patient'] = $this->session->get('puuid');
        $context['need_patient_banner'] = true;
        $context['smart_style_url'] = $this->getSmartStyleURL();
        return $context;
    }

    /**
     * Needed for OpenEMR\FHIR\SMART\Capability::CONTEXT_STYLE support
     * Reading the SMART FHIR spec author forums so few app writers are actually using this at all, it seems like we
     * can just use defaults without getting trying to load up based upon which skin we have, or using node &
     * gulp to auto generate a skin.
     */
    private function getSmartStyleURL(): string
    {
        // need to make sure we grab the site id for this.
        return $this->serverConfig->getOauthAuthorizationUrl() . SMARTAuthorizationController::SMART_STYLE_URL;
    }

    /**
     * @param ScopeEntityInterface[] $scopes
     */
    public function isStandaloneLaunchPatientRequest(array $scopes): bool
    {
        return $this->hasScope($scopes, SmartLaunchController::CLIENT_APP_STANDALONE_LAUNCH_SCOPE);
    }

    /**
     * @param ScopeEntityInterface[] $scopes
     */
    public function isEHRLaunchRequest(array $scopes): bool
    {
        return $this->hasScope($scopes, SmartLaunchController::CLIENT_APP_REQUIRED_LAUNCH_SCOPE);
    }

    /**
     * @param ScopeEntity[] $scopes
     */
    private function hasScope(array $scopes, string $searchScope): bool
    {
        // Verify scope and make sure openid exists.
        $valid  = false;

        foreach ($scopes as $scope) {
            if ($scope->getIdentifier() == $searchScope) {
                $valid = true;
                break;
            }
        }

        return $valid;
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
