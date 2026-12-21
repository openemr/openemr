<?php

/**
 * Isolated tests for OidcTokenValidator: signature, claims, age, revocation,
 * replay, and claim mapping.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\Oidc\Token;

use Lcobucci\Clock\FrozenClock;
use OpenEMR\Common\Auth\Oidc\Identity\ClaimMapperInterface;
use OpenEMR\Common\Auth\Oidc\Identity\ClaimMappingException;
use OpenEMR\Common\Auth\Oidc\Identity\MinimalClaimMapper;
use OpenEMR\Common\Auth\Oidc\Token\JwksSigningKeyProvider;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidationException;
use OpenEMR\Common\Auth\Oidc\Token\OidcTokenValidator;
use OpenEMR\Common\Auth\Oidc\Token\OidcValidationParameters;
use OpenEMR\Common\Auth\Oidc\Token\TokenRevocationCheckerInterface;
use OpenEMR\Common\Auth\Oidc\Token\ValidatedToken;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\Cache\CacheClaimStore;
use OpenEMR\Tests\Isolated\Common\Auth\Oidc\OidcTestProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Psr16Cache;

final class OidcTokenValidatorIsolatedTest extends TestCase
{
    private \DateTimeImmutable $now;
    private OidcTestProvider $provider;

    /** @var list<array{string, string, ?int}> */
    private array $recorded = [];
    private bool $recordSucceeds = true;

    /** @var list<string> */
    private array $revoked = [];

    protected function setUp(): void
    {
        $this->now = new \DateTimeImmutable('2026-12-10 12:00:00 UTC');
        $this->provider = new OidcTestProvider();
    }

    #[Test]
    public function acceptsAValidTokenAndRecordsAnIssuerScopedKey(): void
    {
        $token = $this->validate(OidcTestProvider::idToken($this->now, ['jti' => 'abc', 'email' => 'a@example.com']));

        self::assertSame(OidcTestProvider::SUBJECT, $token->identity->externalId);
        self::assertSame(OidcTestProvider::ISSUER, $token->identity->issuer);
        self::assertSame('a@example.com', $token->identity->email);
        self::assertSame('abc', $token->jti);
        self::assertSame(self::jtiKey(OidcTestProvider::ISSUER, 'abc'), $token->revocationKey);
        self::assertSame($this->now->getTimestamp() + 3600, $token->expiresAt->getTimestamp());
        self::assertSame($this->now->getTimestamp(), $token->claims['iat']);
        self::assertSame(
            [[
                $token->revocationKey,
                OidcTokenValidator::REPLAY_CLIENT_ID,
                $this->now->getTimestamp() + 3600 + OidcValidationParameters::DEFAULT_CLOCK_SKEW_SECONDS,
            ]],
            $this->recorded,
        );
    }

    #[Test]
    public function derivesAReplayKeyForATokenWithoutJti(): void
    {
        $token = $this->validate(OidcTestProvider::idToken($this->now, ['jti' => null]));

        $expected = 'oidc-synthetic:' . hash(
            'sha256',
            OidcTestProvider::ISSUER . '|' . OidcTestProvider::SUBJECT . '|' . $this->now->getTimestamp(),
        );
        self::assertNull($token->jti);
        self::assertSame($expected, $token->revocationKey);
        self::assertSame($expected, $this->recorded[0][0]);
    }

    #[Test]
    public function readsTheKeySetOnceAndCachesIt(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $validator = $this->validator(cache: $cache);
        $parameters = new OidcValidationParameters(OidcTestProvider::ISSUER, OidcTestProvider::AUDIENCE);

        $validator->validate(OidcTestProvider::idToken($this->now), OidcTestProvider::JWKS_URI, $parameters);
        $validator->validate(OidcTestProvider::idToken($this->now), OidcTestProvider::JWKS_URI, $parameters);

        self::assertSame([OidcTestProvider::JWKS_URI], $this->provider->requestedUrls);
    }

    /**
     * @param array<string, mixed> $claims
     * @param array<string, mixed> $headers
     */
    #[Test]
    #[DataProvider('rejectedTokens')]
    public function rejectsAnInvalidToken(array $claims, array $headers, string $message): void
    {
        $this->expectException(OidcTokenValidationException::class);
        $this->expectExceptionMessage($message);

        $this->validate(OidcTestProvider::idToken($this->now, $claims, $headers));
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, mixed>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function rejectedTokens(): array
    {
        $now = (new \DateTimeImmutable('2026-12-10 12:00:00 UTC'))->getTimestamp();

        return [
            'algorithm not allowed' => [[], ['alg' => 'RS384'], 'algorithm that is not allowed'],
            'algorithm not a string' => [[], ['alg' => 7], 'algorithm that is not allowed'],
            'no kid' => [[], ['kid' => null], 'has no kid header'],
            'unknown kid' => [[], ['kid' => 'other-key'], 'Failed to retrieve the signing key'],
            'wrong issuer' => [['iss' => 'https://other.example'], [], 'failed validation'],
            'wrong audience' => [['aud' => 'other-client'], [], 'failed validation'],
            'expired' => [['exp' => $now - 60], [], 'failed validation'],
            'no exp' => [['exp' => null], [], 'failed validation'],
            'issued too long ago' => [['iat' => $now - 86401], [], 'issued too long ago'],
            'no iat' => [['iat' => null], [], 'has no iat claim'],
            'no jti and no sub' => [['jti' => null, 'sub' => null], [], 'no jti, and no sub'],
            'jti too long' => [['jti' => str_repeat('j', 513)], [], 'jti is too long'],
            'sub empty' => [['sub' => ''], [], 'Failed to map the token claims'],
        ];
    }

    #[Test]
    public function rejectsATokenSignedByAnotherKey(): void
    {
        $token = OidcTestProvider::idToken($this->now);
        [$header, $claims] = explode('.', $token);
        $forged = $header . '.' . $claims . '.' . rtrim(strtr(base64_encode(random_bytes(256)), '+/', '-_'), '=');

        $this->expectException(OidcTokenValidationException::class);
        $this->expectExceptionMessage('failed validation');

        $this->validate($forged);
    }

    #[Test]
    #[DataProvider('unparsableTokens')]
    public function rejectsAnUnparsableToken(string $token, string $message): void
    {
        $this->expectException(OidcTokenValidationException::class);
        $this->expectExceptionMessage($message);

        $this->validate($token);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unparsableTokens(): array
    {
        return [
            'empty' => ['', 'ID token is empty'],
            'not a JWT' => ['not-a-jwt', 'Failed to parse the ID token'],
            'unsigned' => ['eyJhbGciOiJub25lIn0.eyJzdWIiOiJ4In0.', 'Failed to parse the ID token'],
        ];
    }

    #[Test]
    public function rejectsARevokedToken(): void
    {
        $this->revoked = [self::jtiKey(OidcTestProvider::ISSUER, 'revoked-jti')];

        $this->expectException(OidcTokenValidationException::class);
        $this->expectExceptionMessage('has been revoked');

        $this->validate(OidcTestProvider::idToken($this->now, ['jti' => 'revoked-jti']));
    }

    #[Test]
    public function rejectsATokenAlreadyRecorded(): void
    {
        $this->recordSucceeds = false;

        $this->expectException(OidcTokenValidationException::class);
        $this->expectExceptionMessage('has already been used');

        $this->validate(OidcTestProvider::idToken($this->now));
    }

    #[Test]
    public function keepsTheSameJtiFromIssuersThatDifferOnlyInCaseApart(): void
    {
        $upper = $this->validateFor(OidcTestProvider::ISSUER . '/Tenant', ['jti' => 'shared']);
        $lower = $this->validateFor(OidcTestProvider::ISSUER . '/tenant', ['jti' => 'shared']);

        self::assertNotSame($upper->revocationKey, $lower->revocationKey);
        self::assertCount(2, $this->recorded);
    }

    #[Test]
    public function refetchesACachedKeySetThatLacksARotatedInKey(): void
    {
        $cache = new Psr16Cache(new ArrayAdapter());
        $validator = $this->validator(cache: $cache);
        $parameters = new OidcValidationParameters(OidcTestProvider::ISSUER, OidcTestProvider::AUDIENCE);
        $validator->validate(OidcTestProvider::idToken($this->now), OidcTestProvider::JWKS_URI, $parameters);

        $this->provider->respond(OidcTestProvider::JWKS_URI, 200, Json::encode(['keys' => [OidcTestProvider::jwk('key-2')]]));
        $token = $validator->validate(
            OidcTestProvider::idToken($this->now, [], ['kid' => 'key-2']),
            OidcTestProvider::JWKS_URI,
            $parameters,
        );

        self::assertSame(OidcTestProvider::SUBJECT, $token->identity->externalId);
        self::assertSame([OidcTestProvider::JWKS_URI, OidcTestProvider::JWKS_URI], $this->provider->requestedUrls);
    }

    #[Test]
    public function rejectsClaimsTheMapperDoesNotSupport(): void
    {
        $mapper = $this->createMock(ClaimMapperInterface::class);
        $mapper->method('supports')->willReturn(false);
        $mapper->expects(self::never())->method('map');

        $this->expectException(OidcTokenValidationException::class);
        $this->expectExceptionMessage('does not support this token');

        $this->validate(OidcTestProvider::idToken($this->now), $this->validator(mapper: $mapper));
    }

    #[Test]
    public function wrapsAClaimMappingFailure(): void
    {
        $mapper = $this->createMock(ClaimMapperInterface::class);
        $mapper->method('supports')->willReturn(true);
        $mapper->method('map')->willThrowException(ClaimMappingException::missingClaim('email'));

        try {
            $this->validate(OidcTestProvider::idToken($this->now), $this->validator(mapper: $mapper));
            self::fail('Expected OidcTokenValidationException');
        } catch (OidcTokenValidationException $e) {
            self::assertInstanceOf(ClaimMappingException::class, $e->getPrevious());
        }
    }

    #[Test]
    public function acceptsATokenWithinTheClockSkew(): void
    {
        $token = OidcTestProvider::idToken($this->now, ['exp' => $this->now->getTimestamp() - 10]);

        $validated = $this->validator()->validate(
            $token,
            OidcTestProvider::JWKS_URI,
            new OidcValidationParameters(OidcTestProvider::ISSUER, OidcTestProvider::AUDIENCE, clockSkewSeconds: 30),
        );

        self::assertSame(OidcTestProvider::SUBJECT, $validated->identity->externalId);
    }

    #[Test]
    public function keepsTheReplayRecordUntilTheClockSkewRunsOut(): void
    {
        $skew = JWTRepository::PURGE_GRACE_SECONDS * 2;

        $this->validator()->validate(
            OidcTestProvider::idToken($this->now, ['jti' => 'abc']),
            OidcTestProvider::JWKS_URI,
            new OidcValidationParameters(OidcTestProvider::ISSUER, OidcTestProvider::AUDIENCE, clockSkewSeconds: $skew),
        );

        self::assertSame($this->now->getTimestamp() + 3600 + $skew, $this->recorded[0][2]);
    }

    private function validate(
        string $idToken,
        ?OidcTokenValidator $validator = null,
    ): ValidatedToken {
        return ($validator ?? $this->validator())->validate(
            $idToken,
            OidcTestProvider::JWKS_URI,
            new OidcValidationParameters(OidcTestProvider::ISSUER, OidcTestProvider::AUDIENCE),
        );
    }

    /**
     * @param non-empty-string $issuer
     * @param array<string, mixed> $claims
     */
    private function validateFor(string $issuer, array $claims): ValidatedToken
    {
        return $this->validator()->validate(
            OidcTestProvider::idToken($this->now, ['iss' => $issuer] + $claims),
            OidcTestProvider::JWKS_URI,
            new OidcValidationParameters($issuer, OidcTestProvider::AUDIENCE),
        );
    }

    private static function jtiKey(string $issuer, string $jti): string
    {
        return 'oidc-jti:' . hash('sha256', hash('sha256', $issuer, true) . $jti);
    }

    private function validator(?ClaimMapperInterface $mapper = null, ?Psr16Cache $cache = null): OidcTokenValidator
    {
        $cache ??= new Psr16Cache(new ArrayAdapter());
        $repository = $this->createMock(JWTRepository::class);
        $repository->method('saveJwtHistory')->willReturnCallback(
            function (string $jti, string $clientId, ?int $expiration): bool {
                $this->recorded[] = [$jti, $clientId, $expiration];
                return $this->recordSucceeds;
            },
        );
        $revocations = $this->createMock(TokenRevocationCheckerInterface::class);
        $revocations->method('isRevoked')->willReturnCallback(
            fn(string $key): bool => in_array($key, $this->revoked, true),
        );

        return new OidcTokenValidator(
            new JwksSigningKeyProvider($this->provider, $cache, new NullLogger(), new CacheClaimStore($cache)),
            $mapper ?? new MinimalClaimMapper(),
            new FrozenClock($this->now),
            $repository,
            $revocations,
        );
    }
}
