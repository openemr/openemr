<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\Oidc\Event\OidcLoginRequestEvent;
use OpenEMR\Common\Auth\PendingMfaLogin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
final class PendingMfaLoginTest extends TestCase
{
    private const AUTH_KEYS = ['authUser', 'authPass', 'authUserID', 'authProvider', 'userauthorized'];
    private const OTHER_CHALLENGE = '0123456789abcdef0123456789abcdef';

    public function testHoldSignsTheSessionOut(): void
    {
        $session = $this->signedInSession();

        $pending = PendingMfaLogin::hold($session, '3', FirstFactor::Password, $this->clockAt(1000));

        foreach (self::AUTH_KEYS as $key) {
            $this->assertFalse($session->has($key), "{$key} must leave the session while the login is held");
        }
        $this->assertSame('7', $pending->userId);
        $this->assertSame('admin', $pending->username);
        $this->assertSame('Default', $pending->authGroup);
        $this->assertSame('3', $pending->facility);
        $this->assertSame(FirstFactor::Password, $pending->firstFactor);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $pending->challengeId);
    }

    public function testResumeKeepsTheFirstFactorAndChallenge(): void
    {
        $session = $this->signedInSession();
        $held = PendingMfaLogin::hold($session, '', FirstFactor::GoogleSignIn, $this->clockAt(1000));

        $pending = PendingMfaLogin::resume($session, $this->clockAt(1000));

        $this->assertInstanceOf(PendingMfaLogin::class, $pending);
        $this->assertSame(FirstFactor::GoogleSignIn, $pending->firstFactor);
        $this->assertSame($held->challengeId, $pending->challengeId);
    }

    public function testEachHoldStartsADifferentChallenge(): void
    {
        $first = PendingMfaLogin::hold($this->signedInSession(), '', FirstFactor::Password, $this->clockAt(1000));
        $second = PendingMfaLogin::hold($this->signedInSession(), '', FirstFactor::Password, $this->clockAt(1000));

        $this->assertNotSame($first->challengeId, $second->challengeId);
    }

    public function testCompleteRestoresTheSignedInUser(): void
    {
        $session = $this->signedInSession();
        $before = $this->authValues($session);
        PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));

        $pending = PendingMfaLogin::resume($session, $this->clockAt(1000 + PendingMfaLogin::TIMEOUT_SECONDS));
        $this->assertInstanceOf(PendingMfaLogin::class, $pending);
        $pending->complete($session);

        $this->assertSame($before, $this->authValues($session));
        $this->assertFalse($session->has(PendingMfaLogin::SESSION_KEY));
    }

    public function testCompleteKeepsANullAuthorizedFlag(): void
    {
        $session = $this->signedInSession();
        $session->set('authUserID', 7);
        $session->set('userauthorized', null);
        PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));

        $pending = PendingMfaLogin::resume($session, $this->clockAt(1000));
        $this->assertInstanceOf(PendingMfaLogin::class, $pending);
        $pending->complete($session);

        $this->assertSame(7, $session->get('authUserID'));
        $this->assertTrue($session->has('userauthorized'));
        $this->assertNull($session->get('userauthorized'));
    }

    public function testResumeWithoutAHeldLoginReturnsNull(): void
    {
        $this->assertNull(PendingMfaLogin::resume(new Session(new MockArraySessionStorage()), $this->clockAt(1000)));
    }

    public function testAnExpiredLoginIsDiscarded(): void
    {
        $session = $this->signedInSession();
        PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));

        $this->assertNull(PendingMfaLogin::resume($session, $this->clockAt(1001 + PendingMfaLogin::TIMEOUT_SECONDS)));
        $this->assertFalse($session->has(PendingMfaLogin::SESSION_KEY));
    }

    public function testAMalformedEntryIsDiscarded(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(PendingMfaLogin::SESSION_KEY, ['userId' => 7, 'username' => 'admin']);

        $this->assertNull(PendingMfaLogin::resume($session, $this->clockAt(1000)));
        $this->assertFalse($session->has(PendingMfaLogin::SESSION_KEY));
    }

    /**
     * @param array<string, mixed> $overrides
     */
    #[DataProvider('badFieldProvider')]
    public function testAnEntryWithABadFieldIsDiscarded(array $overrides): void
    {
        $session = $this->signedInSession();
        PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));
        $entry = $session->get(PendingMfaLogin::SESSION_KEY);
        $this->assertIsArray($entry);
        $session->set(PendingMfaLogin::SESSION_KEY, $overrides + $entry);

        $this->assertNull(PendingMfaLogin::resume($session, $this->clockAt(1000)));
        $this->assertFalse($session->has(PendingMfaLogin::SESSION_KEY));
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function badFieldProvider(): array
    {
        return [
            'unknown first factor' => [['firstFactor' => 'carrier-pigeon']],
            'first factor not a string' => [['firstFactor' => 1]],
            'empty challenge' => [['challengeId' => '']],
            'challenge not a string' => [['challengeId' => 7]],
        ];
    }

    public function testANonArrayEntryIsDiscarded(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(PendingMfaLogin::SESSION_KEY, 'admin');

        $this->assertNull(PendingMfaLogin::resume($session, $this->clockAt(1000)));
        $this->assertFalse($session->has(PendingMfaLogin::SESSION_KEY));
    }

    public function testDiscardRemovesTheHeldLogin(): void
    {
        $session = $this->signedInSession();
        PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));

        PendingMfaLogin::discard($session);

        $this->assertNull(PendingMfaLogin::resume($session, $this->clockAt(1000)));
    }

    public function testHoldRequiresASignedInUser(): void
    {
        $session = $this->signedInSession();
        $session->remove('authPass');

        $this->expectException(\UnexpectedValueException::class);
        PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));
    }

    public function testAChallengeAnswerResumesTheHeldLogin(): void
    {
        $session = $this->signedInSession();
        $held = PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));

        $pending = PendingMfaLogin::resumeForChallengeAnswer($this->challengeAnswer($held->challengeId), $session, $this->clockAt(1000));

        $this->assertInstanceOf(PendingMfaLogin::class, $pending);
        $this->assertSame('admin', $pending->username);
    }

    public function testAnAnswerToAnotherChallengeLeavesTheHeldLoginAlone(): void
    {
        $session = $this->signedInSession();
        PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));

        $this->assertNull(PendingMfaLogin::resumeForChallengeAnswer($this->challengeAnswer(self::OTHER_CHALLENGE), $session, $this->clockAt(1000)));
        $this->assertTrue($session->has(PendingMfaLogin::SESSION_KEY), 'An answer to another challenge must not cancel this one');
    }

    public function testAnAnswerWithoutAHeldLoginResumesNothing(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $this->assertNull(PendingMfaLogin::resumeForChallengeAnswer($this->challengeAnswer(self::OTHER_CHALLENGE), $session, $this->clockAt(1000)));
    }

    /**
     * @param array<string, string|list<string>> $query
     * @param array<string, string|list<string>> $post
     */
    #[DataProvider('notAChallengeAnswerProvider')]
    public function testOnlyAChallengeAnswerResumesTheHeldLogin(array $query, array $post): void
    {
        $session = $this->signedInSession();
        $held = PendingMfaLogin::hold($session, '', FirstFactor::Password, $this->clockAt(1000));
        $post += [PendingMfaLogin::CHALLENGE_ID_FIELD => $held->challengeId];
        $request = Request::create(
            '/interface/main/main_screen.php?' . http_build_query($query),
            'POST',
            $post
        );

        $this->assertNull(PendingMfaLogin::resumeForChallengeAnswer($request, $session, $this->clockAt(1000)));
        $this->assertTrue($session->has(PendingMfaLogin::SESSION_KEY), 'A post that resumes nothing must leave the held login alone');
    }

    /**
     * @return array<string, array{array<string, string|list<string>>, array<string, string|list<string>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function notAChallengeAnswerProvider(): array
    {
        $answer = ['new_login_session_management' => '1', 'form_response' => '123456'];
        return [
            'not a login' => [[], $answer],
            'no login marker' => [['auth' => 'login'], ['form_response' => '123456']],
            'no answer' => [['auth' => 'login'], ['new_login_session_management' => '1']],
            'carries a password' => [['auth' => 'login'], $answer + ['clearPass' => 'pass']],
            'carries a sign-in token' => [['auth' => 'login'], $answer + ['google_signin_token' => 'token']],
            'challenge is an array' => [['auth' => 'login'], $answer + [PendingMfaLogin::CHALLENGE_ID_FIELD => ['x']]],
            'auth is an array' => [['auth' => ['login']], $answer],
            'answer is an array' => [['auth' => 'login'], ['new_login_session_management' => '1', 'form_response' => ['x']]],
            'password is an array' => [['auth' => 'login'], $answer + ['clearPass' => ['x']]],
            'sign-in token is an array' => [['auth' => 'login'], $answer + ['google_signin_token' => ['x']]],
            'carries an OIDC ID token' => [['auth' => 'login'], $answer + [OidcLoginRequestEvent::ID_TOKEN_FIELD => 'token']],
            'OIDC ID token is an array' => [['auth' => 'login'], $answer + [OidcLoginRequestEvent::ID_TOKEN_FIELD => ['x']]],
        ];
    }

    private function challengeAnswer(string $challengeId): Request
    {
        return Request::create(
            '/interface/main/main_screen.php?auth=login',
            'POST',
            [
                'new_login_session_management' => '1',
                'form_response' => '123456',
                PendingMfaLogin::CHALLENGE_ID_FIELD => $challengeId,
            ]
        );
    }

    private function signedInSession(): Session
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', 'admin');
        $session->set('authPass', '$2y$10$abcdefghijklmnopqrstuv');
        $session->set('authUserID', '7');
        $session->set('authProvider', 'Default');
        $session->set('userauthorized', '1');
        return $session;
    }

    /**
     * @return array<string, mixed>
     */
    private function authValues(Session $session): array
    {
        $values = [];
        foreach (self::AUTH_KEYS as $key) {
            $values[$key] = $session->get($key);
        }
        return $values;
    }

    private function clockAt(int $timestamp): FrozenClock
    {
        return new FrozenClock(new \DateTimeImmutable('@' . $timestamp));
    }
}
