<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use Doctrine\DBAL\Connection;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Auth\MfaChallengeUser;
use OpenEMR\Common\Auth\TrustedBrowser;
use OpenEMR\Common\Auth\TrustedBrowserLogin;
use OpenEMR\Common\Auth\TrustedBrowserManagementController;
use OpenEMR\Common\Session\SessionWrapperFactory;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class TrustedBrowserTest extends TestCase
{
    public function testVerifiedFactorWithoutHeldChallengeRecordsOnlyFreshProof(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUserID', 10);
        $session->set('authUser', 'example');
        $session->set('authProvider', 'staff');
        $user = MfaChallengeUser::of(null, $session);
        self::assertNotNull($user);
        $flow = new TrustedBrowserLogin($session, $user);
        $request = Request::create('/', 'POST', ['trust_browser' => '1']);
        $flow->complete(null, false, $request->request);
        self::assertFalse($session->has(TrustedBrowser::FACTOR_PROOF));
        $flow->complete(null, true, $request->request);
        self::assertTrue(TrustedBrowser::hasFreshProof($session->get(TrustedBrowser::FACTOR_PROOF), 10, time()));
        self::assertFalse($session->has(TrustedBrowser::REMEMBERED_SESSION));
        self::assertFalse($flow->offered);
    }

    public function testRememberedSessionKeepsInheritedClinicalAccess(): void
    {
        $sessions = SessionWrapperFactory::getInstance();
        $originalSession = $sessions->getActiveSession();
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUser', 'example');
        $session->set(TrustedBrowser::REMEMBERED_SESSION, true);
        $property = new \ReflectionProperty(AclMain::class, 'gaclObject');
        $originalAcl = $property->getValue();
        $superOnly = new class {
            public function acl_query($section, $value, ...$args): array
            {
                return $section === 'admin' && $value === 'super'
                    ? [['acl_id' => 1, 'allow' => true, 'return_value' => 'write']]
                    : [];
            }
        };
        try {
            $sessions->setActiveSession($session);
            $property->setValue(null, $superOnly);
            AclMain::clearSuperuserCache();
            self::assertTrue(AclMain::aclCheckCore('patients', 'demo'));
            foreach (['super', 'users', 'acl', 'database', 'manage_modules'] as $restricted) {
                self::assertFalse(AclMain::aclCheckCore('admin', $restricted));
            }
            $session->remove(TrustedBrowser::REMEMBERED_SESSION);
            self::assertTrue(AclMain::aclCheckCore('admin', 'super'));
        } finally {
            $property->setValue(null, $originalAcl);
            AclMain::clearSuperuserCache();
            $sessions->setActiveSession($originalSession);
        }
    }

    public function testManagementRequiresFreshAdministrativeProofToViewAnotherAccount(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set('authUserID', 1);
        $request = Request::create('/interface/usergroup/mfa_registrations.php?view=trusted-browsers&user=2');
        $response = (new TrustedBrowserManagementController())->handle($request, $session);

        self::assertSame(403, $response->getStatusCode());
        self::assertTrue($response->headers->hasCacheControlDirective('no-store'));
        self::assertSame('', $response->getContent());
    }

    public function testAdministrativeDurationOptionsAreIndependentlyBounded(): void
    {
        self::assertSame(['off', '30d', '90d'], TrustedBrowser::terms(true));
        self::assertSame(['off', '30d', '90d', '6m', '1y', 'until'], TrustedBrowser::terms(false));
    }

    public function testAbsoluteLifetimesIncludingLeapDay(): void
    {
        $start = strtotime('2024-02-29 15:00 UTC');
        foreach (['30d' => '2024-03-30', '90d' => '2024-05-29', '6m' => '2024-08-29', '1y' => '2025-02-28'] as $term => $date) {
            self::assertSame(strtotime($date . ' 15:00 UTC'), TrustedBrowser::deadline($term, $start));
        }
        self::assertNull(TrustedBrowser::deadline('until', $start));
        $this->expectException(RuntimeException::class);
        TrustedBrowser::deadline('off', $start);
    }

    public function testCredentialNamespaceIncludesAccountDeploymentAndSite(): void
    {
        $db = $this->createStub(Connection::class);
        $key = random_bytes(32);
        $a = new TrustedBrowser($db, $key, 'first-site');
        self::assertStringStartsWith('__Host-', $a->cookieName(27));
        self::assertNotSame($a->cookieName(27), $a->cookieName(28));
        self::assertNotSame($a->cookieName(27), (new TrustedBrowser($db, $key, 'another-site'))->cookieName(27));
        self::assertNotSame($a->cookieName(27), (new TrustedBrowser($db, random_bytes(32), 'first-site'))->cookieName(27));
        self::assertFalse($a->recognize(27, 'example', null));
    }

    public function testAdministrativeProofIsPositiveRecentAndAccountBound(): void
    {
        self::assertTrue(TrustedBrowser::hasFreshProof([6, 1000], 6, 1300));
        foreach ([null, true, [], [6], [6, '1000'], [7, 1000], [6, 999], [6, 1301]] as $absentOrInvalid) {
            self::assertFalse(TrustedBrowser::hasFreshProof($absentOrInvalid, 6, 1300));
        }
    }
}
