<?php

/**
 * Isolated tests for the validity window JWTClientAuthenticationService applies to a client assertion.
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
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\JWTClientAuthenticationService;
use OpenEMR\Tests\Support\Crypto\RsaTestKeyPair;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;

final class JWTClientAuthenticationServiceExpiryTest extends TestCase
{
    private const CLIENT_ID = 'expiry-test-client';
    private const AUDIENCE = 'https://openemr.example/oauth2/default/token';
    private const KID = 'current-key';
    private const NOW = '2026-06-01T12:00:00+00:00';

    private static RsaTestKeyPair $signingKey;

    public static function setUpBeforeClass(): void
    {
        self::$signingKey = RsaTestKeyPair::generate();
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function expiredWithinDriftProvider(): array
    {
        return [
            'exp is now' => ['+0 seconds'],
            'exp 30 seconds ago' => ['-30 seconds'],
        ];
    }

    #[DataProvider('expiredWithinDriftProvider')]
    public function testRejectsAnAssertionFromItsExpOnward(string $expOffset): void
    {
        // The one-minute drift tolerance covers nbf and iat, not exp.
        $jwtRepository = $this->jwtRepository();
        $jwtRepository->expects($this->never())->method('saveJwtHistory');

        $rejection = null;
        try {
            $this->service($jwtRepository)->validateJWTClientAssertion(
                $this->request($this->assertion(exp: $expOffset)),
                $this->client(),
            );
        } catch (OAuthServerException $exception) {
            $rejection = $exception;
        }

        self::assertInstanceOf(OAuthServerException::class, $rejection, 'Expected the assertion to be rejected');
        self::assertSame(400, $rejection->getHttpStatusCode());
        self::assertSame('invalid_client', $rejection->getErrorType());
    }

    public function testAcceptsAnAssertionBeforeItsExp(): void
    {
        $jwtRepository = $this->jwtRepository();
        $jwtRepository->expects($this->once())->method('saveJwtHistory')->willReturn(true);

        $token = $this->service($jwtRepository)->validateJWTClientAssertion(
            $this->request($this->assertion(exp: '+30 seconds')),
            $this->client(),
        );

        self::assertSame(self::KID, $token->headers()->get('kid'));
    }

    public function testStillAppliesTheDriftToAFutureNbf(): void
    {
        $jwtRepository = $this->jwtRepository();
        $jwtRepository->expects($this->once())->method('saveJwtHistory')->willReturn(true);

        $token = $this->service($jwtRepository)->validateJWTClientAssertion(
            $this->request($this->assertion(nbf: '+30 seconds', exp: '+2 minutes')),
            $this->client(),
        );

        self::assertSame(self::KID, $token->headers()->get('kid'));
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

    /**
     * Build an assertion signed with self::$signingKey, with times relative to self::NOW.
     *
     * @return non-empty-string
     */
    private function assertion(string $exp, string $nbf = '+0 seconds'): string
    {
        $configuration = Configuration::forAsymmetricSigner(
            new Sha384(),
            InMemory::plainText(self::$signingKey->privateKeyPem),
            InMemory::plainText(self::$signingKey->publicKeyPem),
        );
        $now = new DateTimeImmutable(self::NOW);
        return $configuration->builder()
            ->withHeader('kid', self::KID)
            ->issuedBy(self::CLIENT_ID)
            ->relatedTo(self::CLIENT_ID)
            ->permittedFor(self::AUDIENCE)
            ->identifiedBy('jti-' . bin2hex(random_bytes(8)))
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now->modify($nbf))
            ->expiresAt($now->modify($exp))
            ->getToken($configuration->signer(), $configuration->signingKey())
            ->toString();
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

    /**
     * @return JWTRepository&MockObject
     */
    private function jwtRepository(): JWTRepository
    {
        $jwtRepository = $this->createMock(JWTRepository::class);
        $jwtRepository->method('getClientJwtGrantHistory')->willReturn([]);
        return $jwtRepository;
    }

    private function service(JWTRepository $jwtRepository): JWTClientAuthenticationService
    {
        return new JWTClientAuthenticationService(
            self::AUDIENCE,
            $this->createStub(ClientRepositoryInterface::class),
            $jwtRepository,
            new FrozenClock(new DateTimeImmutable(self::NOW)),
            new NullLogger(),
        );
    }
}
