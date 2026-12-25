<?php

/**
 * Isolated tests for OidcSessionRefreshHandler: every check a refresh passes
 * through, run against a fake identity provider.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Session;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\Oidc\Audit\OidcRefreshAuditLoggerInterface;
use OpenEMR\Common\Auth\Oidc\Discovery\OidcDiscoveryClient;
use OpenEMR\Common\Auth\Oidc\Event\OidcRefreshValidationEvent;
use OpenEMR\Common\Auth\Oidc\Identity\ExternalIdentityMapping;
use OpenEMR\Common\Auth\Oidc\Identity\MinimalClaimMapper;
use OpenEMR\Common\Auth\Oidc\Identity\NormalizedIdentity;
use OpenEMR\Common\Auth\Oidc\Session\OidcAccountPolicyInterface;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionHelper;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionRefreshHandler;
use OpenEMR\Common\Auth\Oidc\Session\OidcSessionRefreshResult;
use OpenEMR\Common\Auth\Oidc\Token\JwksSigningKeyProvider;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidator;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Services\Cache\CacheClaimStore;
use OpenEMR\Tests\Isolated\Common\Auth\Oidc\OidcTestProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class OidcSessionRefreshHandlerIsolatedTest extends TestCase
{
    private const USERNAME = 'doctor';
    private const USER_ID = 42;
    private const OLD_KEY = 'old-jti';

    private \DateTimeImmutable $now;
    private OidcTestProvider $provider;
    private Session $session;
    private EventDispatcher $dispatcher;

    /** @var list<string> */
    private array $audit = [];

    /** @var list<string> */
    private array $revoked = [];

    private ?string $denyReason = null;

    private bool $auditFails = false;

    /** @var list<ExternalIdentityMapping> */
    private array $policyChecks = [];

    /** @var list<array{string, string}> */
    private array $seenByModule = [];

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-10 12:00:00 UTC');
        $this->provider = new OidcTestProvider();
        $this->dispatcher = new EventDispatcher();
        $this->session = new Session(new MockArraySessionStorage());
        $this->session->set('csrf_private_key', 'csrf-secret');
        $this->session->set('authUser', self::USERNAME);
        $this->session->set('authUserID', self::USER_ID);
        $this->helper()->setTokenMetadata(
            new ValidatedToken(
                new NormalizedIdentity(OidcTestProvider::SUBJECT, OidcTestProvider::ISSUER),
                [],
                $this->now->modify('+5 minutes'),
                self::OLD_KEY,
                self::OLD_KEY,
            ),
            OidcTestProvider::AUDIENCE,
        );
    }

    #[Test]
    public function extendsTheSessionWithAFreshToken(): void
    {
        $result = $this->refresh(OidcTestProvider::idToken($this->now, ['jti' => 'new-jti']));

        $expiresAt = $this->now->getTimestamp() + 3600;
        self::assertSame(200, $result->httpStatus);
        self::assertSame(['success' => true, 'expires_at' => $expiresAt], $result->body);
        self::assertSame($expiresAt, $this->helper()->getTokenExpiry());
        self::assertSame(
            'oidc-jti:' . hash('sha256', hash('sha256', OidcTestProvider::ISSUER, true) . 'new-jti'),
            $this->helper()->getRevocationKey(),
        );
        self::assertSame(['refreshSucceeded:' . self::USERNAME], $this->audit);
        self::assertEquals(
            [new ExternalIdentityMapping(self::USER_ID, OidcTestProvider::ISSUER, OidcTestProvider::SUBJECT)],
            $this->policyChecks,
        );
    }

    #[Test]
    public function acceptsAUserIdStoredAsAString(): void
    {
        $this->session->set('authUserID', '42');

        self::assertSame(200, $this->refresh(OidcTestProvider::idToken($this->now))->httpStatus);
    }

    #[Test]
    public function refusesASessionNotSignedInWithOidc(): void
    {
        $this->helper()->clearTokenMetadata();

        $this->assertRefused(400, 'not_oidc_session', $this->refresh(OidcTestProvider::idToken($this->now)));
        self::assertSame([], $this->audit);
    }

    #[Test]
    public function refusesASecondAttemptWithinTheCooldown(): void
    {
        $this->refresh('not-a-jwt');

        $result = $this->refresh(OidcTestProvider::idToken($this->now));

        $this->assertRefused(429, 'too_many_requests', $result);
    }

    #[Test]
    public function allowsAnotherAttemptOnceTheCooldownPasses(): void
    {
        $this->refresh('not-a-jwt');
        $this->now = $this->now->modify('+' . OidcSessionHelper::REFRESH_COOLDOWN_SECONDS . ' seconds');

        self::assertSame(200, $this->refresh(OidcTestProvider::idToken($this->now))->httpStatus);
    }

    #[Test]
    public function refusesASessionWhoseTokenWasRevoked(): void
    {
        $this->revoked = [self::OLD_KEY];

        $this->assertRefused(401, 'token_revoked', $this->refresh(OidcTestProvider::idToken($this->now)));
        self::assertSame(['refreshRejected:' . self::USERNAME . ':session token revoked'], $this->audit);
    }

    #[Test]
    public function refusesAWrongCsrfToken(): void
    {
        $result = $this->refresh(OidcTestProvider::idToken($this->now), 'wrong');

        $this->assertRefused(403, 'csrf_failed', $result);
        self::assertSame(['csrfFailed:' . self::USERNAME], $this->audit);
    }

    #[Test]
    public function refusesASessionWithoutACsrfKey(): void
    {
        $this->session->remove('csrf_private_key');

        $this->assertRefused(403, 'csrf_failed', $this->refresh(OidcTestProvider::idToken($this->now), 'any'));
    }

    #[Test]
    public function refusesAMissingToken(): void
    {
        $this->assertRefused(400, 'missing_token', $this->refresh(null));
        $this->assertRefused(400, 'missing_token', $this->refresh(''));
        self::assertSame(
            array_fill(0, 2, 'refreshRejected:' . self::USERNAME . ':no token posted'),
            $this->audit,
        );
    }

    #[Test]
    public function refusesASessionMissingItsAudience(): void
    {
        $this->session->remove('oidc_audience');

        $this->assertRefused(400, 'not_oidc_session', $this->refresh(OidcTestProvider::idToken($this->now)));
        self::assertSame(
            ['refreshRejected:' . self::USERNAME . ':session lacks issuer, audience or subject'],
            $this->audit,
        );
    }

    #[Test]
    public function refusesWhenDiscoveryFails(): void
    {
        $this->provider->respond(OidcTestProvider::ISSUER . '/.well-known/openid-configuration', 500);

        $this->assertRefused(401, 'token_invalid', $this->refresh(OidcTestProvider::idToken($this->now)));
        self::assertSame(['discoveryFailed:' . self::USERNAME], $this->audit);
    }

    #[Test]
    public function refusesAnInvalidToken(): void
    {
        $result = $this->refresh(OidcTestProvider::idToken($this->now, ['aud' => 'another-client']));

        $this->assertRefused(401, 'token_invalid', $result);
        self::assertSame(['tokenValidationFailed:' . self::USERNAME], $this->audit);
        self::assertSame(self::OLD_KEY, $this->helper()->getRevocationKey());
    }

    #[Test]
    public function refusesATokenForAnotherSubject(): void
    {
        $result = $this->refresh(OidcTestProvider::idToken($this->now, ['sub' => 'someone-else']));

        $this->assertRefused(401, 'subject_mismatch', $result);
        self::assertSame(['identityMismatch:' . self::USERNAME], $this->audit);
    }

    #[Test]
    public function refusesASessionWithoutAUserId(): void
    {
        $this->session->remove('authUserID');

        $this->assertRefused(401, 'refresh_rejected', $this->refresh(OidcTestProvider::idToken($this->now)));
        self::assertSame(['refreshRejected:' . self::USERNAME . ':no user id in session'], $this->audit);
    }

    #[Test]
    public function refusesWhenTheAccountPolicyDenies(): void
    {
        $this->denyReason = 'user is not active';

        $this->assertRefused(401, 'refresh_rejected', $this->refresh(OidcTestProvider::idToken($this->now)));
        self::assertSame(['refreshRejected:' . self::USERNAME . ':user is not active'], $this->audit);
    }

    #[Test]
    public function refusesWhenAModuleRejects(): void
    {
        $this->dispatcher->addListener(
            OidcRefreshValidationEvent::EVENT_NAME,
            function (OidcRefreshValidationEvent $event): void {
                $this->seenByModule[] = [$event->username, $event->token->identity->externalId];
                $event->reject('tenant not allowed');
            },
        );

        $result = $this->refresh(OidcTestProvider::idToken($this->now));

        $this->assertRefused(401, 'refresh_rejected', $result);
        self::assertSame([[self::USERNAME, OidcTestProvider::SUBJECT]], $this->seenByModule);
        self::assertSame(['refreshRejected:' . self::USERNAME . ':tenant not allowed'], $this->audit);
        self::assertSame(self::OLD_KEY, $this->helper()->getRevocationKey());
    }

    #[Test]
    public function aRevocationRecordedDuringTheRefreshStillEndsTheSession(): void
    {
        $this->dispatcher->addListener(OidcRefreshValidationEvent::EVENT_NAME, function (): void {
            $this->revoked = [self::OLD_KEY];
        });

        $result = $this->refresh(OidcTestProvider::idToken($this->now, ['jti' => 'new-jti']));

        self::assertSame(200, $result->httpStatus);
        self::assertNotSame(self::OLD_KEY, $this->helper()->getRevocationKey());
        $checker = $this->createStub(TokenRevocationCheckerInterface::class);
        $checker->method('isRevoked')->willReturnCallback(fn (string $key): bool => in_array($key, $this->revoked, true));
        self::assertTrue($this->helper()->isTokenRevoked($checker));
    }

    private function assertRefused(
        int $status,
        string $error,
        OidcSessionRefreshResult $result,
    ): void {
        self::assertSame($status, $result->httpStatus);
        self::assertSame(['error' => $error], $result->body);
    }

    private function refresh(?string $idToken, ?string $csrfToken = null): OidcSessionRefreshResult
    {
        return $this->handler()->handle(
            $this->session,
            $csrfToken ?? CsrfUtils::collectCsrfToken($this->session),
            $idToken,
        );
    }

    private function helper(): OidcSessionHelper
    {
        return new OidcSessionHelper($this->session);
    }

    private function handler(): OidcSessionRefreshHandler
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $clock = new FrozenClock($this->now);
        $revocations = $this->createMock(TokenRevocationCheckerInterface::class);
        $revocations->method('isRevoked')->willReturnCallback(
            fn(string $key): bool => in_array($key, $this->revoked, true),
        );
        $repository = $this->createMock(JWTRepository::class);
        $repository->method('saveJwtHistory')->willReturn(true);
        $policy = $this->createMock(OidcAccountPolicyInterface::class);
        $policy->method('denyReason')->willReturnCallback(function (ExternalIdentityMapping $identity): ?string {
            $this->policyChecks[] = $identity;
            return $this->denyReason;
        });

        return new OidcSessionRefreshHandler(
            new OidcTokenValidator(
                new JwksSigningKeyProvider($this->provider, $cache, new NullLogger(), new CacheClaimStore($cache)),
                new MinimalClaimMapper(),
                $clock,
                $repository,
                $revocations,
            ),
            new OidcDiscoveryClient($this->provider, $cache),
            $revocations,
            $policy,
            $this->auditLogger(),
            $this->dispatcher,
            $clock,
        );
    }

    #[Test]
    public function leavesTheSessionAloneWhenTheAuditWriteFails(): void
    {
        $expiryBefore = $this->helper()->getTokenExpiry();
        $keyBefore = $this->helper()->getRevocationKey();
        $this->auditFails = true;

        try {
            $this->refresh(OidcTestProvider::idToken($this->now, ['jti' => 'new-jti']));
            self::fail('The audit failure should reach the caller');
        } catch (\RuntimeException $e) {
            self::assertSame('audit write failed', $e->getMessage());
        }

        self::assertSame($expiryBefore, $this->helper()->getTokenExpiry());
        self::assertSame($keyBefore, $this->helper()->getRevocationKey());
    }

    private function auditLogger(): OidcRefreshAuditLoggerInterface
    {
        $logger = $this->createMock(OidcRefreshAuditLoggerInterface::class);
        foreach (['csrfFailed', 'discoveryFailed', 'tokenValidationFailed', 'identityMismatch', 'refreshSucceeded'] as $method) {
            $logger->method($method)->willReturnCallback(function (string $username) use ($method): void {
                if ($this->auditFails) {
                    throw new \RuntimeException('audit write failed');
                }
                $this->audit[] = $method . ':' . $username;
            });
        }
        $logger->method('refreshRejected')->willReturnCallback(function (string $username, string $reason): void {
            $this->audit[] = 'refreshRejected:' . $username . ':' . $reason;
        });

        return $logger;
    }
}
