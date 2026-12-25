<?php

/**
 * PasswordChangeGate and LoginHold: holding a user at a required password change.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use DateTimeImmutable;
use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\LoginHold;
use OpenEMR\Common\Auth\LoginPasswordStatus;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
use OpenEMR\Common\Auth\PasswordChangeGate;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

class PasswordChangeGateTest extends TestCase
{
    public function testAFreshSessionIsNotHeld(): void
    {
        $this->assertFalse(PasswordChangeGate::isHeld(self::session()));
    }

    public function testARequiredChangeHoldsAPasswordSignIn(): void
    {
        $session = self::session(FirstFactor::Password);
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        $this->assertTrue(PasswordChangeGate::isHeld($session));
    }

    public function testASessionWithNoRecordedSignInIsHeldAsAPasswordSignIn(): void
    {
        $session = self::session();
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        $this->assertTrue(PasswordChangeGate::isHeld($session));
    }

    #[TestWith([FirstFactor::GoogleSignIn])]
    #[TestWith([FirstFactor::Oidc])]
    public function testAnExternalSignInIsNotHeld(FirstFactor $firstFactor): void
    {
        $session = self::session($firstFactor);
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        $this->assertFalse(PasswordChangeGate::isHeld($session));
    }

    public function testNoRequiredChangeReleasesAnEarlierHold(): void
    {
        $session = self::session(FirstFactor::Password);
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(false));
        $this->assertFalse(PasswordChangeGate::isHeld($session));
    }

    public function testAFailedStatusReadLeavesTheSessionHeld(): void
    {
        $session = self::session(FirstFactor::Password);
        try {
            PasswordChangeGate::holdUntilDecided($session, fn(): LoginPasswordStatus => throw new \RuntimeException('read failed'));
            $this->fail('The read failure should reach the caller');
        } catch (\RuntimeException) {
        }
        $this->assertTrue(PasswordChangeGate::isHeld($session));
    }

    #[TestWith([FirstFactor::GoogleSignIn])]
    #[TestWith([FirstFactor::Oidc])]
    public function testAnExternalSignInSkipsTheStatusRead(FirstFactor $firstFactor): void
    {
        $session = self::session($firstFactor);
        $status = PasswordChangeGate::holdUntilDecided($session, fn(): LoginPasswordStatus => throw new \RuntimeException('read failed'));
        $this->assertFalse($status->mustChange);
        $this->assertFalse($status->expired);
        $this->assertFalse(PasswordChangeGate::isHeld($session));
    }

    public function testADecidedStatusWithNoChangeReleasesTheHold(): void
    {
        $session = self::session(FirstFactor::Password);
        $status = PasswordChangeGate::holdUntilDecided($session, fn(): LoginPasswordStatus => self::passwordStatus(false));
        $this->assertFalse($status->mustChange);
        $this->assertFalse(PasswordChangeGate::isHeld($session));
    }

    #[TestWith([FirstFactor::GoogleSignIn])]
    #[TestWith([FirstFactor::Oidc])]
    public function testAnExternalSignInDropsAPasswordHoldFromAnEarlierOne(FirstFactor $firstFactor): void
    {
        $session = self::session(FirstFactor::Password);
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        MfaEnrollmentGate::recordSignIn($session, $firstFactor);
        $this->assertFalse(PasswordChangeGate::isHeld($session));
    }

    public function testAPasswordSignInIsHeldFromTheMomentItIsRecorded(): void
    {
        $session = self::session();
        MfaEnrollmentGate::recordSignIn($session, FirstFactor::Password);
        $this->assertTrue(PasswordChangeGate::isHeld($session));
    }

    public function testAnUnheldSessionGetsNoSignInLink(): void
    {
        $this->assertNull(PasswordChangeGate::signInUrlAfterChange(self::session()));
    }

    public function testAHeldSessionGetsASignInLinkForItsSite(): void
    {
        $session = self::session(FirstFactor::Password);
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        $session->set('site_id', 'clinic two');
        $this->assertSame('../logout.php?site=clinic+two', PasswordChangeGate::signInUrlAfterChange($session));
    }

    public function testReleaseEndsTheHold(): void
    {
        $session = self::session(FirstFactor::Password);
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        PasswordChangeGate::release($session);
        $this->assertFalse(PasswordChangeGate::isHeld($session));
    }

    public function testAnUnknownMarkIsNotAHold(): void
    {
        $session = self::session();
        $session->set(PasswordChangeGate::SESSION_KEY, 'yes');
        $this->assertFalse(PasswordChangeGate::isHeld($session));
    }

    public function testLoginHoldSendsAHeldUserToTheChangePageUnlessThePageOptsIn(): void
    {
        $session = self::session(FirstFactor::Password);
        $this->assertNull(LoginHold::redirectPath($session, false, false));

        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));
        $this->assertSame(PasswordChangeGate::CHANGE_PATH, LoginHold::redirectPath($session, false, false));
        $this->assertNull(LoginHold::redirectPath($session, false, true));
    }

    public function testLoginHoldSendsMfaEnrollmentFirst(): void
    {
        $session = self::session(FirstFactor::Password);
        MfaEnrollmentGate::hold($session);
        PasswordChangeGate::holdIfRequired($session, self::passwordStatus(true));

        $this->assertSame(MfaEnrollmentGate::ENROLLMENT_PATH, LoginHold::redirectPath($session, false, false));
        // The enrollment page stays reachable, or the two holds would redirect to each other.
        $this->assertNull(LoginHold::redirectPath($session, true, false));
        // Once enrollment ends, the pending password change applies.
        MfaEnrollmentGate::release($session);
        $this->assertSame(PasswordChangeGate::CHANGE_PATH, LoginHold::redirectPath($session, false, false));
    }

    private static function session(?FirstFactor $signedInWith = null): Session
    {
        $session = new Session(new MockArraySessionStorage());
        if ($signedInWith instanceof FirstFactor) {
            MfaEnrollmentGate::recordSignIn($session, $signedInWith);
            // Start each test after main_screen.php found no change required.
            PasswordChangeGate::holdIfRequired($session, self::passwordStatus(false));
        }
        return $session;
    }

    private static function passwordStatus(bool $mustChange): LoginPasswordStatus
    {
        return LoginPasswordStatus::fromRow(
            ['force_new_password' => $mustChange ? '1' : '0'],
            0,
            new DateTimeImmutable('2026-12-20'),
            new NullLogger()
        );
    }
}
