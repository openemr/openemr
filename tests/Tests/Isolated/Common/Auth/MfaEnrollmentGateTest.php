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
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class MfaEnrollmentGateTest extends TestCase
{
    public function testAFreshSessionIsNotHeld(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, true));
        $this->assertNull(MfaEnrollmentGate::heldAfter($session, true));
    }

    public function testHoldKeepsTheFirstFactorTheLoginRecorded(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::GoogleSignIn);
        MfaEnrollmentGate::hold($session);
        $this->assertTrue(MfaEnrollmentGate::isHeld($session, true));
        $this->assertSame(FirstFactor::GoogleSignIn, MfaEnrollmentGate::heldAfter($session, true));

        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password);
        MfaEnrollmentGate::hold($session);
        $this->assertSame(FirstFactor::Password, MfaEnrollmentGate::heldAfter($session, true));
    }

    public function testASessionWithNoRecordedSignInIsHeldAsAPasswordSignIn(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session);
        $this->assertSame(FirstFactor::Password, MfaEnrollmentGate::heldAfter($session, true));

        $session->set(MfaEnrollmentGate::SIGNED_IN_WITH_KEY, 'something-else');
        MfaEnrollmentGate::hold($session);
        $this->assertSame(FirstFactor::Password, MfaEnrollmentGate::heldAfter($session, true));
    }

    public function testTurningForceMfaOffReleasesTheHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session);
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, false));
        $this->assertNull(MfaEnrollmentGate::heldAfter($session, false));
    }

    public function testReleaseEndsTheHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session);
        MfaEnrollmentGate::release($session);
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, true));
    }

    public function testANewSignInEndsAnEarlierHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password);
        MfaEnrollmentGate::hold($session);
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password);
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, true));
    }

    public function testAnUnknownMarkIsNotAHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(MfaEnrollmentGate::SESSION_KEY, 'something-else');
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, true));
    }

    /**
     * @return array<string, array{?FirstFactor, bool, ?bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function enrollmentRequiredProvider(): array
    {
        return [
            'force_mfa off, password' => [FirstFactor::Password, false, true, false],
            'force_mfa off, Google' => [FirstFactor::GoogleSignIn, false, true, false],
            'password, Google setting on' => [FirstFactor::Password, true, true, true],
            'password, Google setting off' => [FirstFactor::Password, true, false, true],
            'no recorded sign-in, Google setting off' => [null, true, false, true],
            'Google, Google setting on' => [FirstFactor::GoogleSignIn, true, true, true],
            'Google, Google setting off' => [FirstFactor::GoogleSignIn, true, false, false],
            'Google, Google setting not saved yet' => [FirstFactor::GoogleSignIn, true, null, true],
        ];
    }

    #[DataProvider('enrollmentRequiredProvider')]
    public function testEnrollmentRequiredDependsOnHowTheUserSignedIn(
        ?FirstFactor $signedInWith,
        bool $forceMfa,
        ?bool $forceMfaGoogle,
        bool $expected,
    ): void {
        $session = new Session(new MockArraySessionStorage());
        if ($signedInWith instanceof FirstFactor) {
            MfaEnrollmentGate::recordSignIn($session, $signedInWith);
        }
        $globals = [MfaEnrollmentGate::FORCE_MFA_GLOBAL => $forceMfa];
        if ($forceMfaGoogle !== null) {
            $globals[MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_GLOBAL] = $forceMfaGoogle;
        }

        $this->assertSame(
            $expected,
            MfaEnrollmentGate::enrollmentRequired($session, new OEGlobalsBag($globals)),
        );
    }

    public function testTurningGoogleEnrollmentOffReleasesAHeldGoogleSignIn(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::GoogleSignIn);
        MfaEnrollmentGate::hold($session);
        $globals = new OEGlobalsBag([
            MfaEnrollmentGate::FORCE_MFA_GLOBAL => true,
            MfaEnrollmentGate::FORCE_MFA_GOOGLE_SIGNIN_GLOBAL => false,
        ]);

        $this->assertFalse(
            MfaEnrollmentGate::isHeld($session, MfaEnrollmentGate::enrollmentRequired($session, $globals)),
        );
    }
}
