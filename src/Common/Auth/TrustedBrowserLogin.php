<?php

/**
 * Coordinates remembered-browser offers and assurance markers around native MFA.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Http\InputString;
use OpenEMR\Core\OEGlobalsBag;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final class TrustedBrowserLogin
{
    public const ENROLLMENT_FAILED = 'trusted_browser_enrollment_failed';

    public private(set) bool $recognized = false;
    public private(set) bool $offered = false;

    public function __construct(
        private readonly SessionInterface $session,
        private readonly MfaChallengeUser $user,
    ) {
    }

    public static function start(SessionInterface $session, ?FirstFactor $factor): bool
    {
        foreach ([TrustedBrowser::CHALLENGE, TrustedBrowser::FACTOR_PROOF, TrustedBrowser::REMEMBERED_SESSION, self::ENROLLMENT_FAILED] as $key) {
            $session->remove($key);
        }
        return $factor === FirstFactor::Password && !AuthUtils::useActiveDirectory($session->get('authUser'));
    }

    private function challengeAllowed(): bool
    {
        return !(new AuthUtils())->isMfaChallengeBlocked($this->user->username, collectIpAddresses()['ip']);
    }

    public function prepare(?PendingMfaLogin $pending, InputBag $post, bool $verifiedLocalPassword): ?PendingMfaLogin
    {
        if ($pending !== null) {
            $offer = $this->session->get(TrustedBrowser::CHALLENGE);
            $this->offered = is_array($offer) && ($offer[0] ?? null) === $pending->challengeId && is_string($offer[1] ?? null);
            return $pending;
        }

        $globals = OEGlobalsBag::getInstance();
        if (!$verifiedLocalPassword || $post->has('form_response') || !getenv('OPENEMR_TRUSTED_BROWSER_KEY_FILE')
            || ($globals->getString('trusted_browser_duration') === 'off' && $globals->getString('trusted_browser_privileged_duration') === 'off')) {
            return null;
        }

        $pending = PendingMfaLogin::hold($this->session, InputString::of($post, 'facility') ?? '', FirstFactor::Password, ServiceContainer::getClock());
        try {
            $browser = TrustedBrowser::forRequest();
            if ($browser !== null && $this->challengeAllowed()) {
                $id = (int) $this->user->id;
                $state = $browser->offer($id, $this->user->username);
                $this->session->set(TrustedBrowser::CHALLENGE, [$pending->challengeId, $state]);
                $this->offered = true;
                $cookie = CurrentRequest::get()->cookies->get($browser->cookieName($id));
                $this->recognized = $browser->recognize($id, $this->user->username, $cookie);
            }
        } catch (\Throwable) {
            // Optional storage failures leave the native challenge in effect.
        }
        return $pending;
    }

    /** Called only after native verification and any pending-login account recheck. */
    public function complete(?PendingMfaLogin $pending, bool $freshProof, InputBag $post): void
    {
        $offer = $this->session->remove(TrustedBrowser::CHALLENGE);
        if ($this->recognized) {
            $this->session->set(TrustedBrowser::REMEMBERED_SESSION, true);
            return;
        }
        if (!$freshProof) {
            return;
        }

        $id = (int) $this->user->id;
        $this->session->set(TrustedBrowser::FACTOR_PROOF, [$id, time()]);
        if (!$this->offered || $pending === null || !is_array($offer) || ($offer[0] ?? null) !== $pending->challengeId
            || !is_string($offer[1] ?? null) || InputString::of($post, 'trust_browser') !== '1') {
            return;
        }

        try {
            $browser = TrustedBrowser::forRequest();
            if ($browser !== null && $this->challengeAllowed()) {
                $browser->checkCoverage();
                if ($browser->issue($id, $this->user->username, $offer[1])) {
                    return;
                }
            }
        } catch (\Throwable) {
            // The verified native login succeeds independently of optional enrollment.
        }
        $this->session->set(self::ENROLLMENT_FAILED, true);
    }
}
