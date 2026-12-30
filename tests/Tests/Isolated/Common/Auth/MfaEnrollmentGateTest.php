<?php

/**
 * MfaEnrollmentGate: the session mark for a user held at MFA enrollment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class MfaEnrollmentGateTest extends TestCase
{
    private const GOOGLE_GLOBALS = [
        MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_GLOBAL,
        MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_DOMAIN_GLOBAL,
    ];

    /** @var array<string, mixed> */
    private array $savedGlobals = [];

    protected function setUp(): void
    {
        // OEGlobalsBag falls back to $GLOBALS, so clear the Google keys for
        // the rows that test an unsaved setting.
        foreach (self::GOOGLE_GLOBALS as $key) {
            if (array_key_exists($key, $GLOBALS)) {
                $this->savedGlobals[$key] = $GLOBALS[$key];
                unset($GLOBALS[$key]);
            }
        }
    }

    protected function tearDown(): void
    {
        foreach (self::GOOGLE_GLOBALS as $key) {
            unset($GLOBALS[$key]);
        }
        foreach ($this->savedGlobals as $key => $value) {
            $GLOBALS[$key] = $value;
        }
        $this->savedGlobals = [];
    }

    public function testOnlyAMarkedRequestSignedInNow(): void
    {
        // Login fields posted by the client do not make a request a sign-in.
        $request = Request::create('/interface/main/main_screen.php', 'POST', [
            'new_login_session_management' => '1',
            MfaEnrollmentGate::SIGNED_IN_NOW_ATTRIBUTE => '1',
        ]);
        $this->assertFalse(MfaEnrollmentGate::signedInNow($request));

        MfaEnrollmentGate::markSignedInNow($request);
        $this->assertTrue(MfaEnrollmentGate::signedInNow($request));
        $this->assertFalse(MfaEnrollmentGate::signedInNow(Request::create('/interface/main/main_screen.php')));
    }

    public function testSignInAgainUrlIsTheLoginScreenForTheSessionSite(): void
    {
        $globals = new OEGlobalsBag(['login_screen' => '/interface/login_screen.php']);
        $session = new Session(new MockArraySessionStorage());
        $session->set('site_id', 'a site');
        $this->assertSame('/interface/login_screen.php?error=1&site=a+site', MfaEnrollmentGate::signInAgainUrl($globals, $session));

        $session->remove('site_id');
        $this->assertSame('/interface/login_screen.php?error=1&site=', MfaEnrollmentGate::signInAgainUrl($globals, $session));
    }

    public function testAFreshSessionIsNotHeld(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $this->assertFalse(MfaEnrollmentGate::isHeld($session));
        $this->assertNull(MfaEnrollmentGate::heldAfter($session));
    }

    public function testHoldKeepsTheFirstFactorTheLoginRecorded(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::GoogleSignIn);
        MfaEnrollmentGate::hold($session);
        $this->assertTrue(MfaEnrollmentGate::isHeld($session));
        $this->assertSame(FirstFactor::GoogleSignIn, MfaEnrollmentGate::heldAfter($session));

        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password);
        MfaEnrollmentGate::hold($session);
        $this->assertSame(FirstFactor::Password, MfaEnrollmentGate::heldAfter($session));
    }

    public function testASessionWithNoRecordedSignInIsHeldAsAPasswordSignIn(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session);
        $this->assertSame(FirstFactor::Password, MfaEnrollmentGate::heldAfter($session));

        $session->set(MfaEnrollmentGate::SIGNED_IN_WITH_KEY, 'something-else');
        MfaEnrollmentGate::hold($session);
        $this->assertSame(FirstFactor::Password, MfaEnrollmentGate::heldAfter($session));
    }

    public function testReleaseEndsTheHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session);
        MfaEnrollmentGate::release($session);
        $this->assertFalse(MfaEnrollmentGate::isHeld($session));
    }

    public function testANewSignInEndsAnEarlierHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password);
        MfaEnrollmentGate::hold($session);
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password);
        $this->assertFalse(MfaEnrollmentGate::isHeld($session));
    }

    #[TestWith([FirstFactor::Password])]
    #[TestWith([FirstFactor::GoogleSignIn])]
    #[TestWith([FirstFactor::Oidc])]
    public function testASignInIsUndecidedUntilItIsHeldOrReleased(FirstFactor $firstFactor): void
    {
        $session = new Session(new MockArraySessionStorage());
        $this->assertFalse(MfaEnrollmentGate::isUndecided($session), 'A session from before the mark existed counts as decided');

        MfaEnrollmentGate::recordSignIn($session, $firstFactor);
        $this->assertTrue(MfaEnrollmentGate::isUndecided($session));
        MfaEnrollmentGate::hold($session);
        $this->assertFalse(MfaEnrollmentGate::isUndecided($session));

        MfaEnrollmentGate::recordSignIn($session, $firstFactor);
        $this->assertTrue(MfaEnrollmentGate::isUndecided($session));
        MfaEnrollmentGate::release($session);
        $this->assertFalse(MfaEnrollmentGate::isUndecided($session));
    }

    public function testAnUnknownMarkIsNotAHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(MfaEnrollmentGate::SESSION_KEY, 'something-else');
        $this->assertFalse(MfaEnrollmentGate::isHeld($session));
    }

    /**
     * Each case: how the user signed in, the Workspace domain Google reported,
     * force_mfa, the Google setting (null when not saved yet), the exempt
     * domain setting (null when not saved yet), and whether enrollment is required.
     *
     * @return array<string, array{?FirstFactor, ?string, bool, ?bool, ?string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function enrollmentRequiredProvider(): array
    {
        return [
            'force_mfa off, password' => [FirstFactor::Password, null, false, true, '', false],
            'force_mfa off, Google' => [FirstFactor::GoogleSignIn, 'example.org', false, true, 'example.org', false],
            'force_mfa off, OIDC' => [FirstFactor::Oidc, null, false, true, '', false],
            'OIDC, Google setting on' => [FirstFactor::Oidc, null, true, true, '', true],
            'OIDC, the Google exemption does not apply' => [FirstFactor::Oidc, 'example.org', true, false, 'example.org', true],
            'password, Google setting on' => [FirstFactor::Password, null, true, true, '', true],
            'password, Google setting off' => [FirstFactor::Password, null, true, false, 'example.org', true],
            'password, a stray domain is ignored' => [FirstFactor::Password, 'example.org', true, false, 'example.org', true],
            'no recorded sign-in, Google setting off' => [null, null, true, false, 'example.org', true],
            'Google, Google setting on' => [FirstFactor::GoogleSignIn, 'example.org', true, true, 'example.org', true],
            'Google, Google setting off, exempt domain' => [FirstFactor::GoogleSignIn, 'example.org', true, false, 'example.org', false],
            'Google, domain matched without regard to case or spaces' => [FirstFactor::GoogleSignIn, 'Example.ORG', true, false, ' example.org ', false],
            'Google, Google setting off, other domain' => [FirstFactor::GoogleSignIn, 'other.example', true, false, 'example.org', true],
            'Google, Google setting off, no Workspace domain' => [FirstFactor::GoogleSignIn, null, true, false, 'example.org', true],
            'Google, Google setting off, no exempt domain set' => [FirstFactor::GoogleSignIn, 'example.org', true, false, '', true],
            'Google, Google setting off, domain setting not saved yet' => [FirstFactor::GoogleSignIn, 'example.org', true, false, null, true],
            'Google, Google setting not saved yet' => [FirstFactor::GoogleSignIn, 'example.org', true, null, 'example.org', true],
        ];
    }

    #[DataProvider('enrollmentRequiredProvider')]
    public function testEnrollmentRequiredDependsOnHowTheUserSignedIn(
        ?FirstFactor $signedInWith,
        ?string $googleDomain,
        bool $forceMfa,
        ?bool $forceMfaGoogle,
        ?string $exemptDomain,
        bool $expected,
    ): void {
        $session = new Session(new MockArraySessionStorage());
        if ($signedInWith instanceof FirstFactor) {
            MfaEnrollmentGate::recordSignIn($session, $signedInWith, $googleDomain);
        }
        $globals = [MfaEnrollmentGate::FORCE_MFA_GLOBAL => $forceMfa];
        if ($forceMfaGoogle !== null) {
            $globals[MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_GLOBAL] = $forceMfaGoogle;
        }
        if ($exemptDomain !== null) {
            $globals[MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_DOMAIN_GLOBAL] = $exemptDomain;
        }

        $this->assertSame(
            $expected,
            MfaEnrollmentGate::enrollmentRequired($session, new OEGlobalsBag($globals)),
        );
    }

    public function testAPasswordSignInForgetsAnEarlierGoogleDomain(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::GoogleSignIn, 'example.org');
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password, 'example.org');
        $this->assertFalse($session->has(MfaEnrollmentGate::GOOGLE_DOMAIN_KEY));

        MfaEnrollmentGate::recordSignIn($session, FirstFactor::GoogleSignIn, 'example.org');
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::GoogleSignIn);
        $this->assertFalse($session->has(MfaEnrollmentGate::GOOGLE_DOMAIN_KEY));
    }

    /**
     * @return array<string, array{FirstFactor, bool, bool, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mustSignInAgainProvider(): array
    {
        return [
            'still required, no factor yet' => [FirstFactor::Password, true, true, false, false],
            'still required, factor registered elsewhere' => [FirstFactor::Password, true, true, true, true],
            'force_mfa turned off' => [FirstFactor::Password, false, true, false, true],
            'Google setting turned off' => [FirstFactor::GoogleSignIn, true, false, false, true],
            'Google setting off, factor registered elsewhere' => [FirstFactor::GoogleSignIn, true, false, true, true],
            'Google setting off, OIDC sign-in stays held' => [FirstFactor::Oidc, true, false, false, false],
            'OIDC, factor registered elsewhere' => [FirstFactor::Oidc, true, true, true, true],
            'Google setting off, password sign-in stays held' => [FirstFactor::Password, true, false, false, false],
        ];
    }

    #[DataProvider('mustSignInAgainProvider')]
    public function testAHeldSessionSignsInAgainOnceItsHoldNoLongerApplies(
        FirstFactor $signedInWith,
        bool $forceMfa,
        bool $forceMfaGoogle,
        bool $hasSecondFactor,
        bool $expected,
    ): void {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::recordSignIn($session, $signedInWith, 'example.org');
        MfaEnrollmentGate::hold($session);
        $globals = new OEGlobalsBag([
            MfaEnrollmentGate::FORCE_MFA_GLOBAL => $forceMfa,
            MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_GLOBAL => $forceMfaGoogle,
            MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_DOMAIN_GLOBAL => 'example.org',
        ]);

        $this->assertTrue(MfaEnrollmentGate::isHeld($session), 'A policy change must not release the hold by itself');
        $this->assertSame(
            $expected,
            MfaEnrollmentGate::mustSignInAgain($session, $globals, static fn(): bool => $hasSecondFactor),
        );
    }

    public function testASessionThatWasNeverHeldNeverSignsInAgain(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $globals = new OEGlobalsBag([MfaEnrollmentGate::FORCE_MFA_GLOBAL => false]);

        $this->assertFalse(MfaEnrollmentGate::mustSignInAgain(
            $session,
            $globals,
            fn(): bool => $this->fail('The factor lookup must not run for a session that is not held'),
        ));
    }
}
