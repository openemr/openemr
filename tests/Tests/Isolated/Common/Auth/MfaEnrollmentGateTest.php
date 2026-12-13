<?php

/**
 * MfaEnrollmentGate: the session mark for a user held at MFA enrollment.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use OpenEMR\Common\Auth\FirstFactor;
use OpenEMR\Common\Auth\MfaEnrollmentGate;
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

    public function testHoldKeepsTheFirstFactor(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session, FirstFactor::GoogleSignIn);
        $this->assertTrue(MfaEnrollmentGate::isHeld($session, true));
        $this->assertSame(FirstFactor::GoogleSignIn, MfaEnrollmentGate::heldAfter($session, true));

        MfaEnrollmentGate::hold($session, FirstFactor::Password);
        $this->assertSame(FirstFactor::Password, MfaEnrollmentGate::heldAfter($session, true));
    }

    public function testTurningForceMfaOffReleasesTheHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session, FirstFactor::Password);
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, false));
        $this->assertNull(MfaEnrollmentGate::heldAfter($session, false));
    }

    public function testReleaseEndsTheHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        MfaEnrollmentGate::hold($session, FirstFactor::Password);
        MfaEnrollmentGate::release($session);
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, true));
    }

    public function testAnUnknownMarkIsNotAHold(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(MfaEnrollmentGate::SESSION_KEY, 'something-else');
        $this->assertFalse(MfaEnrollmentGate::isHeld($session, true));
    }
}
