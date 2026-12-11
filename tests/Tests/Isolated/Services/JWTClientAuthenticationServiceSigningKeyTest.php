<?php

/**
 * Isolated tests for how JWTClientAuthenticationService picks the key that verifies a client assertion.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Milan Zivkovic <zivkovic.milan@gmail.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use DateTimeImmutable;
use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class JWTClientAuthenticationServiceSigningKeyTest extends TestCase
{
    private const CLIENT_ID = 'signing-key-test-client';
    private const AUDIENCE = 'https://openemr.example/oauth2/default/token';
    private const KID = 'current-key';
    private const OTHER_KID = 'rotated-out-key';
    private const NOW = '2026-06-01T12:00:00+00:00';

    private static RsaTestKeyPair $signingKey;
    private static RsaTestKeyPair $otherKey;

    public static function setUpBeforeClass(): void
    {
        self::$signingKey = RsaTestKeyPair::generate();
        self::$otherKey = RsaTestKeyPair::generate();
    }

    public function testAcceptsAnAssertionWhoseKidNamesTheSigningKey(): void
    {
        $client = $this->client([$this->jwk(self::$otherKey, self::OTHER_KID), $this->jwk(self::$signingKey, self::KID)]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');
        $logger->expects($this->never())->method('error');

        $token = $this->service($logger)->validateJWTClientAssertion($this->request($this->assertion(self::KID)), $client);

        self::assertSame(self::KID, $token->headers()->get('kid'));
    }

    public function testRejectsAnAssertionWhoseKidNamesAnotherKey(): void
    {
        // A signature made with one key fails against the key the kid names.
        $client = $this->client([$this->jwk(self::$otherKey, self::OTHER_KID), $this->jwk(self::$signingKey, self::KID)]);

        $this->expectException(OAuthServerException::class);
        $this->expectExceptionMessage('Client authentication failed');
        $this->service()->validateJWTClientAssertion($this->request($this->assertion(self::OTHER_KID)), $client);
    }

    public function testRejectsAnAssertionWhoseKidIsNotInTheJwks(): void
    {
        $client = $this->client([$this->jwk(self::$signingKey, self::KID)]);

        $this->expectException(OAuthServerException::class);
        $this->expectExceptionMessage('Client authentication failed');
        $this->service($this->loggerExpectingError('Failed to retrieve or validate JWK for client'))
            ->validateJWTClientAssertion($this->request($this->assertion('unknown-kid')), $client);
    }

    /**
     * @return array<string, array{?string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function declaredJwkAlgProvider(): array
    {
        return [
            'JWK without alg' => [null],
            'JWK declaring the assertion alg' => ['RS256'],
        ];
    }

    #[DataProvider('declaredJwkAlgProvider')]
    public function testRejectsAnAssertionSignedWithAnotherAlgorithmWithStatus400(?string $jwkAlg): void
    {
        // A JWK that declares RS256 fails key selection, which must not turn the
        // constraint failure's 400 into a 401.
        $client = $this->client([$this->jwk(self::$signingKey, self::KID, $jwkAlg)]);

        $exception = $this->captureRejection(
            $this->service($this->loggerExpectingError('JWT failed validation constraints')),
            $this->assertion(self::KID, new Sha256()),
            $client,
        );

        self::assertSame(400, $exception->getHttpStatusCode());
        self::assertSame('invalid_client', $exception->getErrorType());
    }

    public function testAcceptsAnAssertionWithoutKidWhenTheJwksHasOneKeyAndWarns(): void
    {
        $client = $this->client([$this->jwk(self::$signingKey, self::KID)]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'JWT client assertion has no kid header; a future release will reject it',
            ['client_id' => self::CLIENT_ID],
        );
        $logger->expects($this->never())->method('error');

        $token = $this->service($logger)->validateJWTClientAssertion($this->request($this->assertion(null)), $client);

        self::assertFalse($token->headers()->has('kid'));
    }

    public function testRejectsAnAssertionWithoutKidWhenTheJwksHasTwoKeys(): void
    {
        $client = $this->client([$this->jwk(self::$signingKey, self::KID), $this->jwk(self::$otherKey, self::OTHER_KID)]);

        $this->expectException(OAuthServerException::class);
        $this->expectExceptionMessage('Client authentication failed');
        $this->service($this->loggerExpectingError('Failed to retrieve or validate JWK for client'))
            ->validateJWTClientAssertion($this->request($this->assertion(null)), $client);
    }

    /**
     * @return array<string, array{string|int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function malformedKidProvider(): array
    {
        return [
            'empty string' => [''],
            'integer' => [7],
        ];
    }

    #[DataProvider('malformedKidProvider')]
    public function testRejectsAnAssertionWithAMalformedKidEvenWhenTheJwksHasOneKey(string|int $kid): void
    {
        // Without the check, a malformed kid would fall through to the kid-less one-key fallback.
        $client = $this->client([$this->jwk(self::$signingKey, self::KID)]);

        $this->expectException(OAuthServerException::class);
        $this->expectExceptionMessage('Client authentication failed');
        $this->service($this->loggerExpectingError('Failed to retrieve or validate JWK for client'))
            ->validateJWTClientAssertion($this->request($this->assertion($kid)), $client);
    }

    /**
     * @return array<string, string>
     */
    private function jwk(RsaTestKeyPair $keyPair, string $kid, ?string $alg = null): array
    {
        $jwk = ['kty' => 'RSA', 'kid' => $kid, 'n' => $keyPair->modulus, 'e' => $keyPair->exponent];
        if ($alg !== null) {
            $jwk['alg'] = $alg;
        }
        return $jwk;
    }

    private function captureRejection(
        JWTClientAuthenticationService $service,
        string $assertion,
        ClientEntity $client,
    ): OAuthServerException {
        try {
            $service->validateJWTClientAssertion($this->request($assertion), $client);
        } catch (OAuthServerException $exception) {
            return $exception;
        }
        self::fail('Expected the assertion to be rejected');
    }

    /**
     * @param list<array<string, string>> $keys
     */
    private function client(array $keys): ClientEntity
    {
        $client = new ClientEntity();
        $client->setIdentifier(self::CLIENT_ID);
        $client->setIsConfidential(true);
        $client->setIsEnabled(true);
        $client->setJwks(Json::encode(['keys' => $keys]));
        return $client;
    }

    /**
     * Build an assertion signed with self::$signingKey.
     *
     * @param string|int|null $kid The kid header value, or null to leave the header out.
     * @return non-empty-string
     */
    private function assertion(string|int|null $kid, Signer $signer = new Sha384()): string
    {
        $configuration = Configuration::forAsymmetricSigner(
            $signer,
            InMemory::plainText(self::$signingKey->privateKeyPem),
            InMemory::plainText(self::$signingKey->publicKeyPem),
        );
        $now = new DateTimeImmutable(self::NOW);
        $builder = $configuration->builder()
            ->issuedBy(self::CLIENT_ID)
            ->relatedTo(self::CLIENT_ID)
            ->permittedFor(self::AUDIENCE)
            ->identifiedBy('jti-' . bin2hex(random_bytes(8)))
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+60 seconds'));
        if ($kid !== null) {
            $builder = $builder->withHeader('kid', $kid);
        }
        return $builder->getToken($configuration->signer(), $configuration->signingKey())->toString();
    }

    private function request(string $assertion): ServerRequestInterface
    {
        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'client_assertion_type' => CustomClientCredentialsGrant::OAUTH_JWT_CLIENT_ASSERTION_TYPE,
            'client_assertion' => $assertion,
        ]);
        return $request;
    }

    private function service(?LoggerInterface $logger = null): JWTClientAuthenticationService
    {
        $jwtRepository = $this->createStub(JWTRepository::class);
        $jwtRepository->method('getClientJwtGrantHistory')->willReturn([]);
        $jwtRepository->method('saveJwtHistory')->willReturn(true);

        return new JWTClientAuthenticationService(
            self::AUDIENCE,
            $this->createStub(ClientRepositoryInterface::class),
            $jwtRepository,
            new FrozenClock(new DateTimeImmutable(self::NOW)),
            $logger ?? new NullLogger(),
        );
    }

    private function loggerExpectingError(string $message): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with($message, $this->anything());
        return $logger;
    }
}
