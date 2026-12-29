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
use OpenEMR\Common\Auth\MfaChallengeUser;
use OpenEMR\Common\Auth\PendingMfaLogin;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

#[Group('isolated')]
final class MfaChallengeUserTest extends TestCase
{
    public function testTheSignedInUserWhenNoLoginIsHeld(): void
    {
        $user = MfaChallengeUser::of(null, $this->signedInSession());

        $this->assertInstanceOf(MfaChallengeUser::class, $user);
        $this->assertSame('7', $user->id);
        $this->assertSame('admin', $user->username);
        $this->assertSame('Default', $user->authGroup);
    }

    public function testTheHeldUserWhenALoginIsHeld(): void
    {
        $session = $this->signedInSession();
        $pending = PendingMfaLogin::hold($session, '', FirstFactor::Password, new FrozenClock(new \DateTimeImmutable('@1000')));

        $user = MfaChallengeUser::of($pending, $session);

        $this->assertInstanceOf(MfaChallengeUser::class, $user);
        $this->assertSame('7', $user->id);
        $this->assertSame('admin', $user->username);
        $this->assertSame('Default', $user->authGroup);
    }

    public function testNoUserWhenNothingIsSignedIn(): void
    {
        $this->assertNull(MfaChallengeUser::of(null, new Session(new MockArraySessionStorage())));
    }

    public function testNoUserWhenTheSessionUserIdIsEmpty(): void
    {
        $session = $this->signedInSession();
        $session->set('authUserID', '');

        $this->assertNull(MfaChallengeUser::of(null, $session));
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
}
