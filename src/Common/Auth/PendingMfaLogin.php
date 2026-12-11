<?php

/**
 * A login whose first factor passed and whose second factor is still owed.
 *
 * The web login checks the first factor (a password, or an external sign-in
 * such as Google) and then asks for the second. Between those two requests
 * the session must remember who passed, but must not count as signed in.
 * hold() moves the signed-in user out of the session's auth keys into a
 * pending entry, so every page except the challenge sends the session back to
 * the login screen. complete() moves the user back once the second factor
 * passes.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth;

use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Http\InputString;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\InputBag;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

final readonly class PendingMfaLogin
{
    public const SESSION_KEY = 'pending_mfa_login';

    /** The challenge form field that names the challenge it answers. */
    public const CHALLENGE_ID_FIELD = 'mfa_challenge_id';

    /** How long the second factor may take before the user has to sign in again. */
    public const TIMEOUT_SECONDS = 300;

    /**
     * @param string $challengeId random, so an answer to an older challenge page cannot complete a newer login
     */
    private function __construct(
        public int|string $userId,
        public string $username,
        public string $authGroup,
        private string $passwordHash,
        private int|string|null $userAuthorized,
        public string $facility,
        public FirstFactor $firstFactor,
        public string $challengeId,
        private int $heldAt,
    ) {
    }

    /**
     * Move the user the first factor signed in to a pending entry.
     *
     * $facility is the login form's facility choice, which the challenge
     * form does not send again.
     *
     * @throws \UnexpectedValueException when the session holds no signed-in user
     */
    public static function hold(
        SessionInterface $session,
        string $facility,
        FirstFactor $firstFactor,
        ClockInterface $clock,
    ): self {
        $userId = $session->get('authUserID');
        $username = $session->get('authUser');
        $authGroup = $session->get('authProvider');
        $passwordHash = $session->get('authPass');
        $userAuthorized = $session->get('userauthorized');
        if (
            !(is_int($userId) || (is_string($userId) && $userId !== ''))
            || !is_string($username) || $username === ''
            || !is_string($authGroup)
            || !is_string($passwordHash) || $passwordHash === ''
            || !(is_int($userAuthorized) || is_string($userAuthorized) || $userAuthorized === null)
        ) {
            throw new \UnexpectedValueException('The session holds no signed-in user to hold for a second factor');
        }

        $pending = new self(
            $userId,
            $username,
            $authGroup,
            $passwordHash,
            $userAuthorized,
            $facility,
            $firstFactor,
            bin2hex(random_bytes(16)),
            $clock->now()->getTimestamp(),
        );
        $session->set(self::SESSION_KEY, [
            'userId' => $pending->userId,
            'username' => $pending->username,
            'authGroup' => $pending->authGroup,
            'passwordHash' => $pending->passwordHash,
            'userAuthorized' => $pending->userAuthorized,
            'facility' => $pending->facility,
            'firstFactor' => $pending->firstFactor->value,
            'challengeId' => $pending->challengeId,
            'heldAt' => $pending->heldAt,
        ]);
        self::removeSignedInUser($session);
        return $pending;
    }

    /**
     * Return the pending login, or null when there is none or it has expired.
     * An expired or malformed entry is removed.
     */
    public static function resume(SessionInterface $session, ClockInterface $clock): ?self
    {
        $data = $session->get(self::SESSION_KEY);
        if ($data === null) {
            return null;
        }
        $pending = is_array($data) ? self::fromArray($data) : null;
        if ($pending === null || ($clock->now()->getTimestamp() - $pending->heldAt) > self::TIMEOUT_SECONDS) {
            self::discard($session);
            return null;
        }
        return $pending;
    }

    /**
     * The held login that $request answers the MFA challenge for. A post that
     * carries a first factor (a password or an external sign-in token)
     * starts a new login instead, so it resumes nothing. Neither does an
     * answer to a different challenge, which leaves the held login in place.
     */
    public static function resumeForChallengeAnswer(Request $request, SessionInterface $session, ClockInterface $clock): ?self
    {
        $post = $request->request;
        $challengeId = InputString::of($post, self::CHALLENGE_ID_FIELD);
        if (
            InputString::of($request->query, 'auth') !== 'login'
            || !$post->has('new_login_session_management')
            || InputString::of($post, 'form_response') === null
            || !self::isBlank($post, 'clearPass')
            || !self::isBlank($post, 'google_signin_token')
            || !self::isBlank($post, OidcLoginRequestEvent::ID_TOKEN_FIELD)
            || $challengeId === null
        ) {
            return null;
        }
        $pending = self::resume($session, $clock);
        if (!$pending instanceof self || !hash_equals($pending->challengeId, $challengeId)) {
            return null;
        }
        return $pending;
    }

    /** Sign the user in, once the second factor has passed. */
    public function complete(SessionInterface $session): void
    {
        self::discard($session);
        $session->set('authUser', $this->username);
        $session->set('authPass', $this->passwordHash);
        $session->set('authUserID', $this->userId);
        $session->set('authProvider', $this->authGroup);
        $session->set('userauthorized', $this->userAuthorized);
    }

    public static function discard(SessionInterface $session): void
    {
        $session->remove(self::SESSION_KEY);
    }

    /**
     * Whether $key is absent or empty. An array value is not blank, so a
     * malformed first factor does not pass as a challenge answer.
     *
     * @param InputBag<string> $post
     */
    private static function isBlank(InputBag $post, string $key): bool
    {
        return !$post->has($key) || InputString::of($post, $key) === '';
    }

    private static function removeSignedInUser(SessionInterface $session): void
    {
        foreach (['authUser', 'authPass', 'authUserID', 'authProvider', 'userauthorized'] as $key) {
            $session->remove($key);
        }
    }

    /**
     * @param array<mixed> $data
     */
    private static function fromArray(array $data): ?self
    {
        $userId = $data['userId'] ?? null;
        $username = $data['username'] ?? null;
        $authGroup = $data['authGroup'] ?? null;
        $passwordHash = $data['passwordHash'] ?? null;
        $userAuthorized = $data['userAuthorized'] ?? null;
        $facility = $data['facility'] ?? null;
        $rawFirstFactor = $data['firstFactor'] ?? null;
        $firstFactor = is_string($rawFirstFactor) ? FirstFactor::tryFrom($rawFirstFactor) : null;
        $challengeId = $data['challengeId'] ?? null;
        $heldAt = $data['heldAt'] ?? null;
        if (
            !(is_int($userId) || is_string($userId))
            || !is_string($username)
            || !is_string($authGroup)
            || !is_string($passwordHash)
            || !(is_int($userAuthorized) || is_string($userAuthorized) || $userAuthorized === null)
            || !is_string($facility)
            || !$firstFactor instanceof FirstFactor
            || !is_string($challengeId) || $challengeId === ''
            || !is_int($heldAt)
        ) {
            return null;
        }
        return new self(
            $userId,
            $username,
            $authGroup,
            $passwordHash,
            $userAuthorized,
            $facility,
            $firstFactor,
            $challengeId,
            $heldAt,
        );
    }
}
