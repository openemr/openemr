<?php

/**
 * Isolated tests for OidcSessionHelper, the OIDC state kept in a session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Session;

use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class OidcSessionHelperIsolatedTest extends TestCase
{
    private Session $session;
    private OidcSessionHelper $helper;

    protected function setUp(): void
    {
        $this->session = new Session(new MockArraySessionStorage());
        $this->helper = new OidcSessionHelper($this->session);
    }

    #[Test]
    public function reportsNothingOutsideAnOidcSession(): void
    {
        self::assertFalse($this->helper->isOidcSession());
        self::assertNull($this->helper->getTokenExpiry());
        self::assertNull($this->helper->getIssuer());
        self::assertNull($this->helper->getAudience());
        self::assertNull($this->helper->getSubject());
        self::assertNull($this->helper->getRevocationKey());
        self::assertFalse($this->helper->isRefreshOnCooldown(1000));
    }

    #[Test]
    public function storesTheTokenTheSessionSignedInWith(): void
    {
        $this->helper->setTokenMetadata(self::token(1700000000, 'key-1'), 'client');

        self::assertTrue($this->helper->isOidcSession());
        self::assertSame(1700000000, $this->helper->getTokenExpiry());
        self::assertSame('https://idp.example', $this->helper->getIssuer());
        self::assertSame('client', $this->helper->getAudience());
        self::assertSame('subject', $this->helper->getSubject());
        self::assertSame('key-1', $this->helper->getRevocationKey());
    }

    #[Test]
    public function movesOntoARefreshedToken(): void
    {
        $this->helper->setTokenMetadata(self::token(1700000000, 'key-1'), 'client');

        $this->helper->updateTokenExpiry(self::token(1700003600, 'key-2'));

        self::assertSame(1700003600, $this->helper->getTokenExpiry());
        self::assertSame('key-2', $this->helper->getRevocationKey());
    }

    #[Test]
    public function checksTheSessionTokenForRevocation(): void
    {
        $checker = $this->createMock(TokenRevocationCheckerInterface::class);
        $checker->expects(self::once())->method('isRevoked')->with('key-1')->willReturn(true);

        self::assertFalse($this->helper->isTokenRevoked($checker));
        $this->helper->setTokenMetadata(self::token(1700000000, 'key-1'), 'client');
        self::assertTrue($this->helper->isTokenRevoked($checker));
    }

    #[Test]
    public function aRevocationOfTheReplacedTokenStillCounts(): void
    {
        $checker = $this->createStub(TokenRevocationCheckerInterface::class);
        $checker->method('isRevoked')->willReturnCallback(static fn (string $key): bool => $key === 'key-1');
        $this->helper->setTokenMetadata(self::token(1700000000, 'key-1'), 'client');

        $this->helper->updateTokenExpiry(self::token(1700003600, 'key-2'));
        self::assertTrue($this->helper->isTokenRevoked($checker));

        $this->helper->setTokenMetadata(self::token(1700003600, 'key-3'), 'client');
        self::assertFalse($this->helper->isTokenRevoked($checker), 'A new sign-in forgets the earlier tokens');
    }

    #[Test]
    public function aReplacedTokenCountsUntilItExpires(): void
    {
        $checker = $this->createStub(TokenRevocationCheckerInterface::class);
        $checker->method('isRevoked')->willReturnCallback(static fn (string $key): bool => $key === 'key-1');
        $this->helper->setTokenMetadata(self::token(1000, 'key-1'), 'client');

        $this->helper->updateTokenExpiry(self::token(2000, 'key-2'));
        $this->helper->forgetExpiredReplacedTokens(999);
        $this->helper->updateTokenExpiry(self::token(3000, 'key-3'));
        self::assertTrue($this->helper->isTokenRevoked($checker), 'A second refresh must not drop an unexpired token');

        $this->helper->forgetExpiredReplacedTokens(1000);
        self::assertFalse($this->helper->isTokenRevoked($checker));
    }

    #[Test]
    public function holdsRefreshesForTheCooldown(): void
    {
        $this->helper->recordRefresh(1000);

        self::assertTrue($this->helper->isRefreshOnCooldown(1000 + OidcSessionHelper::REFRESH_COOLDOWN_SECONDS - 1));
        self::assertFalse($this->helper->isRefreshOnCooldown(1000 + OidcSessionHelper::REFRESH_COOLDOWN_SECONDS));
    }

    #[Test]
    public function clearsEveryKey(): void
    {
        $this->session->set('authUser', 'doctor');
        $this->helper->setTokenMetadata(self::token(1700000000, 'key-1'), 'client');
        $this->helper->updateTokenExpiry(self::token(1700003600, 'key-2'));
        $this->helper->recordRefresh(1000);

        $this->helper->clearTokenMetadata();

        self::assertSame(['authUser' => 'doctor'], $this->session->all());
    }

    /**
     * @param non-empty-string $revocationKey
     */
    private static function token(int $expiresAt, string $revocationKey): ValidatedToken
    {
        return new ValidatedToken(
            new NormalizedIdentity('subject', 'https://idp.example'),
            [],
            (new \DateTimeImmutable())->setTimestamp($expiresAt),
            null,
            $revocationKey,
        );
    }
}
