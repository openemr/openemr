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

use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Entities\UserEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\UserRepositoryInterface;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Auth\AuthUtils;
use OpenEMR\Common\Auth\ForcedPasswordChange;
use OpenEMR\Common\Auth\MfaUtils;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClaimSetInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\UserEntity;
use OpenEMR\Common\Auth\UuidUserAccount;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;

class UserRepository implements UserRepositoryInterface, IdentityProviderInterface
{
    use LoggerAwareTrait;

    public function __construct(private readonly string $fhirBaseUrl)
    {
    }

    public function getUserEntityByIdentifier(string $identifier): UserEntityInterface&ClaimSetInterface
    {
        return $this->createUserEntity($identifier);
    }

    /**
     * @return false|UserEntity
     * @throws OAuthServerException
     */
    public function getCustomUserEntityByUserCredentials(
        $userrole,
        $username,
        #[\SensitiveParameter] $password,
        $email,
        $grantType,
        ClientEntityInterface $clientEntity
    ) {
        $user = $this->createUserEntity();
        if (!empty($userrole) && !empty($username) && !empty($password)) {
            if (!$this->getAccountByPassword($user, $userrole, $username, $password, $email)) {
                return false;
            }

            return $user;
        }
        return false;
    }

    public function getUserEntityByUserCredentials(
        $username,
        #[\SensitiveParameter] $password,
        $grantType,
        ClientEntityInterface $clientEntity
    ) {
        return false;
    }


    /**
     * Gets the user account by password.
     *
     * @throws OAuthServerException
     */
    protected function getAccountByPassword(UserEntity $user, $userrole, $username, #[\SensitiveParameter] $password, $email = ''): bool
    {
        if (($userrole == UuidUserAccount::USER_ROLE_USERS) && ((OEGlobalsBag::getInstance()->get('oauth_password_grant') == 1) || (OEGlobalsBag::getInstance()->get('oauth_password_grant') == 3))) {
            $auth = new AuthUtils('api');
            if ($auth->confirmPassword($username, $password)) {
                $id = $auth->getUserId();
                if (!is_int($id) && !is_string($id)) {
                    $this->logger?->error("Unable to resolve user id after password grant login");
                    return false;
                }
                // The temporary password from an administrator's reset grants
                // nothing until the user picks a new one in OpenEMR.
                if (ForcedPasswordChange::blocksOAuthSignIn($id, is_string($username) ? $username : null)) {
                    $this->logger?->info('Password grant refused: the user must change their password first');
                    throw new OAuthServerException(
                        'Password change required. Sign in to OpenEMR to choose a new password.',
                        15,
                        'password_change_required',
                        403
                    );
                }
                UuidRegistry::createMissingUuidForRow('users', 'id', $id);
                $uuid = sqlQueryNoLog("SELECT `uuid` FROM `users` WHERE `id` = ?", [$id])['uuid'];
                if (empty($uuid)) {
                    $this->logger()->error("Unable to map uuid for user when creating oauth password grant token");
                    return false;
                }
                $user->setIdentifier(UuidRegistry::uuidToString($uuid));

                // Password grant can only satisfy TOTP as a second factor;
                // other factors (e.g. U2F) require an interactive browser
                // exchange. When any MFA is enrolled we must engage; falling
                // through would issue a token on the password alone.
                $mfa = new MfaUtils($id);
                $mfaToken = $mfa->tokenFromRequest(MfaUtils::TOTP);

                if ($mfa->isMfaRequired()) {
                    if (!in_array(MfaUtils::TOTP, $mfa->getType(), true)) {
                        // MFA required but TOTP is not one of the enrolled
                        // factors — password grant cannot complete for this
                        // user. Deny rather than silently skip the second
                        // factor.
                        throw new OAuthServerException(
                            'MFA required but not supported for this user via password grant.',
                            14,
                            'mfa_not_supported',
                            403
                        );
                    }
                    if (empty($mfaToken)) {
                        // Distinguish the two shapes empty() catches:
                        //   - null  = client hasn't submitted a token yet
                        //             (legit; standard "please provide" flow)
                        //   - false = client sent a malformed token that
                        //             tokenFromRequest's validateToken
                        //             rejected. That is an attempt; count
                        //             it so malformed spam can't sidestep
                        //             the MFA throttle. Preserve the
                        //             mfa_token_required response shape
                        //             either way — the block gate reads
                        //             the same counter on the next call.
                        if ($mfaToken === false) {
                            (new AuthUtils())->recordFailedMfaChallenge(is_string($username) ? $username : null);
                        }
                        throw new OAuthServerException(
                            'MFA token required.',
                            13,
                            'mfa_token_required',
                            401
                        );
                    }
                    if (!$mfa->check($mfaToken, MfaUtils::TOTP)) {
                        // MfaUtils::checkTOTP itself bumps the
                        // mfa_fail_counter / mfa_login_fail_counter
                        // (kept independent of the password lockout
                        // counters so the confirmPassword-success
                        // reset does not wipe them on every attempt).
                        throw new OAuthServerException(
                            $mfa->errorMessage(),
                            12,
                            'mfa_token_invalid',
                            401
                        );
                    }
                    // Full auth (password + MFA) succeeded — zero the
                    // MFA-specific counters so this user / IP starts
                    // fresh for the next authentication session.
                    $ip = collectIpAddresses();
                    AuthUtils::resetMfaChallengeCounters(
                        is_string($username) ? $username : null,
                        $ip['ip']
                    );
                    return true;
                }

                // No MFA enrolled. Reject an unexpected mfa_token — it
                // signals a client error (user is not configured for MFA)
                // rather than silently accepting the token.
                if (!is_null($mfaToken)) {
                    throw new OAuthServerException(
                        'MFA not supported.',
                        11,
                        'mfa_not_supported',
                        403
                    );
                }

                return true;
            }
        } elseif (($userrole == UuidUserAccount::USER_ROLE_PATIENT) && ((OEGlobalsBag::getInstance()->get('oauth_password_grant') == 2) || (OEGlobalsBag::getInstance()->get('oauth_password_grant') == 3))) {
            $auth = new AuthUtils('portal-api');
            if ($auth->confirmPassword($username, $password, $email)) {
                $id = $auth->getPatientId();
                if (!is_int($id) && !is_string($id)) {
                    $this->logger?->error("Unable to resolve patient id after password grant login");
                    return false;
                }
                UuidRegistry::createMissingUuidForRow('patient_data', 'pid', $id);
                $uuid = sqlQueryNoLog("SELECT `uuid` FROM `patient_data` WHERE `pid` = ?", [$id])['uuid'];
                if (empty($uuid)) {
                    $this->logger()->error("Unable to map uuid for patient when creating oauth password grant token");
                    return false;
                }
                $user->setIdentifier(UuidRegistry::uuidToString($uuid));
                return true;
            }
        }

        return false;
    }

    /**
     * @throws OAuthServerException if the fhir base URL is not a proper URL, see site_addr_oath if this is thrown
     */
    private function createUserEntity(?string $identifier = null): UserEntity
    {
        $user = new UserEntity();
        if (!empty($identifier)) {
            $user->setIdentifier($identifier);
        }
        $user->setFhirBaseUrl($this->fhirBaseUrl);
        return $user;
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
