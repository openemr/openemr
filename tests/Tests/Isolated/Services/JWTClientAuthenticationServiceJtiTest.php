<?php

/**
 * Isolated tests for how JWTClientAuthenticationService records and checks client assertion jti values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use DateTimeImmutable;
use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha384;
use Lcobucci\JWT\UnencryptedToken;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

final class JWTClientAuthenticationServiceJtiTest extends TestCase
{
    private const CLIENT_ID = 'jti-test-client';
    private const AUDIENCE = 'https://openemr.example/oauth2/default/token';
    private const KID = 'current-key';
    private const JTI = 'jti-test-assertion';
    private const NOW = '2026-06-01T12:00:00+00:00';
    private const LIFETIME_SECONDS = 60;

    private static RsaTestKeyPair $signingKey;

    public static function setUpBeforeClass(): void
    {
        self::$signingKey = RsaTestKeyPair::generate();
    }

    public function testRecordsTheJtiForTheClientUntilTheAssertionExpires(): void
    {
        $now = (new DateTimeImmutable(self::NOW))->getTimestamp();
        $jwtRepository = $this->createMock(JWTRepository::class);
        $jwtRepository->expects($this->once())
            ->method('getClientJwtGrantHistory')
            ->with(self::CLIENT_ID, self::JTI, $now)
            ->willReturn([]);
        $jwtRepository->expects($this->once())
            ->method('saveJwtHistory')
            ->with(self::JTI, self::CLIENT_ID, $now + self::LIFETIME_SECONDS)
            ->willReturn(true);

        $token = $this->service($jwtRepository)->validateJWTClientAssertion($this->request(), $this->client());

        self::assertInstanceOf(UnencryptedToken::class, $token);
        self::assertSame(self::JTI, $token->claims()->get('jti'));
    }

    public function testRejectsAJtiTheClientHasAlreadyUsedWithStatus400(): void
    {
        $jwtRepository = $this->createMock(JWTRepository::class);
        $jwtRepository->method('getClientJwtGrantHistory')->willReturn([['jti' => self::JTI]]);
        $jwtRepository->expects($this->never())->method('saveJwtHistory');

        $exception = $this->captureRejection($this->service($jwtRepository, $this->loggerExpectingConstraintError()));

        self::assertSame(400, $exception->getHttpStatusCode());
        self::assertSame('invalid_client', $exception->getErrorType());
    }

    public function testRejectsAJtiAConcurrentRequestRecordedFirstWithStatus400(): void
    {
        // The lookup found nothing, but the insert found the row another
        // request with the same assertion wrote in between.
        $jwtRepository = $this->createMock(JWTRepository::class);
        $jwtRepository->method('getClientJwtGrantHistory')->willReturn([]);
        $jwtRepository->expects($this->once())->method('saveJwtHistory')->willReturn(false);

        $exception = $this->captureRejection($this->service($jwtRepository, $this->loggerExpectingConstraintError()));

        self::assertSame(400, $exception->getHttpStatusCode());
        self::assertSame('invalid_client', $exception->getErrorType());
    }

    private function captureRejection(JWTClientAuthenticationService $service): OAuthServerException
    {
        try {
            $service->validateJWTClientAssertion($this->request(), $this->client());
        } catch (OAuthServerException $exception) {
            return $exception;
        }
        // @codeCoverageIgnoreStart
        // Defensive: runs only when the service accepts an assertion these tests expect it to reject.
        self::fail('Expected the assertion to be rejected');
        // @codeCoverageIgnoreEnd
    }

    private function loggerExpectingConstraintError(): LoggerInterface
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with('JWT failed validation constraints', $this->anything());
        return $logger;
    }

    private function client(): ClientEntity
    {
        $client = new ClientEntity();
        $client->setIdentifier(self::CLIENT_ID);
        $client->setIsConfidential(true);
        $client->setIsEnabled(true);
        $client->setJwks(Json::encode(['keys' => [[
            'kty' => 'RSA',
            'kid' => self::KID,
            'n' => self::$signingKey->modulus,
            'e' => self::$signingKey->exponent,
        ]]]));
        return $client;
    }

    private function request(): ServerRequestInterface
    {
        $configuration = Configuration::forAsymmetricSigner(
            new Sha384(),
            InMemory::plainText(self::$signingKey->privateKeyPem),
            InMemory::plainText(self::$signingKey->publicKeyPem),
        );
        $now = new DateTimeImmutable(self::NOW);
        $assertion = $configuration->builder()
            ->issuedBy(self::CLIENT_ID)
            ->relatedTo(self::CLIENT_ID)
            ->permittedFor(self::AUDIENCE)
            ->identifiedBy(self::JTI)
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+' . self::LIFETIME_SECONDS . ' seconds'))
            ->withHeader('kid', self::KID)
            ->getToken($configuration->signer(), $configuration->signingKey())
            ->toString();

        $request = $this->createStub(ServerRequestInterface::class);
        $request->method('getParsedBody')->willReturn([
            'client_assertion_type' => CustomClientCredentialsGrant::OAUTH_JWT_CLIENT_ASSERTION_TYPE,
            'client_assertion' => $assertion,
        ]);
        return $request;
    }

    private function service(JWTRepository $jwtRepository, ?LoggerInterface $logger = null): JWTClientAuthenticationService
    {
        return new JWTClientAuthenticationService(
            self::AUDIENCE,
            $this->createStub(ClientRepositoryInterface::class),
            $jwtRepository,
            new FrozenClock(new DateTimeImmutable(self::NOW)),
            $logger ?? new NullLogger(),
        );
    }
}
