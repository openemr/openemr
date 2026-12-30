<?php

/**
 * Signs an administrator in to the database upgrade pages.
 *
 * The pages run before the database matches the code, so they can't rely on
 * the normal login. This sign-in checks a password, the administrator ACL and
 * an authentication code itself, then records in the session that it may run
 * the upgrade to this release for this site.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\UpgradeSignIn;

use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Http\InputString;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class UpgradeSignIn
{
    public const CSRF_SUBJECT = 'upgradesignin';

    public const RUN_CSRF_SUBJECT = 'upgraderun';

    private const SESSION_KEY = 'upgrade_sign_in';

    /**
     * @param string $release identifies the code's release, so a sign-in
     *                        doesn't carry over to the next upgrade
     */
    public function __construct(
        private SignInChecks $checks,
        private string $siteId,
        private string $release,
    ) {
    }

    public function isSignedIn(SessionInterface $session): bool
    {
        $signIn = $session->get(self::SESSION_KEY);
        return is_array($signIn)
            && ($signIn['site'] ?? null) === $this->siteId
            && ($signIn['release'] ?? null) === $this->release;
    }

    /**
     * @param InputBag<string> $form the posted fields
     */
    public function attempt(InputBag $form, SessionInterface $session): SignInResult
    {
        if ($this->isSignedIn($session)) {
            return SignInResult::SignedIn;
        }
        if (!$this->checks->passwordSchemaPresent()) {
            return SignInResult::DatabaseTooOld;
        }
        if (InputString::of($form, 'upgrade_sign_in') === null) {
            return SignInResult::ShowForm;
        }
        if (!$this->tokenAccepted(InputString::of($form, 'csrf_token_form') ?? '', $session)) {
            return SignInResult::FormExpired;
        }

        $username = InputString::of($form, 'username') ?? '';
        $userId = $this->checks->verifyPassword($username, InputString::of($form, 'password') ?? '');
        if ($userId === null || !$this->checks->isAdministrator($username)) {
            return SignInResult::Rejected;
        }

        $factors = $this->checks->secondFactors($userId);
        if ($factors->totp) {
            if (!$this->checks->totpSchemaPresent()) {
                return SignInResult::SecondFactorUnsupported;
            }
            $code = trim(InputString::of($form, 'totp') ?? '');
            if ($code === '' || !$this->checks->verifyTotp($userId, $code)) {
                return SignInResult::Rejected;
            }
            $this->checks->totpAccepted($userId, $username);
        } elseif ($factors->u2fKey) {
            return SignInResult::SecondFactorUnsupported;
        }

        // Keep the grant off any session ID that existed before the sign-in.
        if (!$session->migrate(true)) {
            throw new \RuntimeException('The session could not start a new ID after the upgrade sign-in.');
        }
        $session->set(self::SESSION_KEY, ['site' => $this->siteId, 'release' => $this->release, 'user' => $username]);
        CsrfUtils::setupCsrfKey($session);
        return SignInResult::SignedIn;
    }

    /**
     * The token for the sign-in form, creating the session's key if needed.
     */
    public function formToken(SessionInterface $session): string
    {
        if (!$this->hasCsrfKey($session)) {
            CsrfUtils::setupCsrfKey($session);
        }
        return CsrfUtils::collectCsrfToken($session, self::CSRF_SUBJECT);
    }

    /**
     * The token for the button that starts the upgrade once signed in.
     */
    public function runToken(SessionInterface $session): string
    {
        if (!$this->hasCsrfKey($session)) {
            CsrfUtils::setupCsrfKey($session);
        }
        return CsrfUtils::collectCsrfToken($session, self::RUN_CSRF_SUBJECT);
    }

    /**
     * Whether a signed-in session posted the run button with its token.
     *
     * @param InputBag<string> $form the posted fields
     */
    public function runAccepted(InputBag $form, SessionInterface $session): bool
    {
        return $this->isSignedIn($session)
            && InputString::of($form, 'upgrade_run') !== null
            && $this->hasCsrfKey($session)
            && CsrfUtils::verifyCsrfToken(InputString::of($form, 'csrf_token_form') ?? '', $session, self::RUN_CSRF_SUBJECT);
    }

    private function tokenAccepted(#[\SensitiveParameter] string $token, SessionInterface $session): bool
    {
        return $this->hasCsrfKey($session) && CsrfUtils::verifyCsrfToken($token, $session, self::CSRF_SUBJECT);
    }

    private function hasCsrfKey(SessionInterface $session): bool
    {
        $key = $session->get('csrf_private_key');
        return is_string($key) && $key !== '';
    }
}
