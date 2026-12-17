<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth;

use Doctrine\DBAL\Connection;
use OpenEMR\Common\Auth\TrustedBrowser;
use OpenEMR\Common\Auth\TrustedBrowserManagementController;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class TrustedBrowserTest extends TestCase
{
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
