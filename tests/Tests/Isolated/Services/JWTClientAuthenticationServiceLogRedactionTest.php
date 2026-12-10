<?php

/**
 * Checks that client assertion validation logs a fingerprint of the JWT, not its claim values.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Services;

use Lcobucci\Clock\FrozenClock;
use Lcobucci\JWT\Encoding\JoseEncoder;
use League\OAuth2\Server\Exception\OAuthServerException;
use Nyholm\Psr7\ServerRequest;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Services\JWTClientAuthenticationService;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;
use Symfony\Component\Filesystem\Filesystem;

final class JWTClientAuthenticationServiceLogRedactionTest extends TestCase
{
    private const JWKS_FIXTURE = __DIR__ . '/../../data/Unit/Common/Auth/Grant/jwk-public-valid.json';

    public function testRejectedAssertionLogsFingerprintWithoutClaimValues(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<array{level: mixed, message: string, context: array<mixed>}> */
            public array $records = [];

            /**
             * @param array<mixed> $context
             */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                $this->records[] = ['level' => $level, 'message' => $message instanceof Stringable ? $message->__toString() : $message, 'context' => $context];
            }
        };

        $jwks = (new Filesystem())->readFile(self::JWKS_FIXTURE);

        $client = $this->createMock(ClientEntity::class);
        $client->method('getIdentifier')->willReturn('test-client');
        $client->method('isEnabled')->willReturn(true);
        $client->method('getJwksUri')->willReturn(null);
        $client->method('getJwks')->willReturn($jwks);

        $clock = new FrozenClock(new \DateTimeImmutable());
        $service = new JWTClientAuthenticationService(
            'https://ehr.example/oauth2/default/token',
            $this->createMock(ClientRepository::class),
            $this->createMock(JWTRepository::class),
            $clock,
            $logger,
        );

        $encoder = new JoseEncoder();
        $now = $clock->now()->getTimestamp();
        $assertion = implode('.', [
            $encoder->base64UrlEncode($encoder->jsonEncode(['alg' => 'RS384', 'typ' => 'JWT', 'kid' => '5c17409c-87f0-4713-814f-c864bfe876bc'])),
            $encoder->base64UrlEncode($encoder->jsonEncode([
                'iss' => 'test-client',
                'sub' => 'test-client',
                'aud' => 'https://wrong-audience.example/token',
                'exp' => $now + 60,
                'iat' => $now,
                'jti' => 'fixture-jti',
                'secret_claim' => 'claim-value-that-must-not-be-logged',
            ])),
            $encoder->base64UrlEncode('not-a-real-signature'),
        ]);
        $request = (new ServerRequest('POST', 'https://ehr.example/oauth2/default/token'))
            ->withParsedBody(['client_assertion' => $assertion]);

        try {
            $service->validateJWTClientAssertion($request, $client);
            self::fail('A client assertion for the wrong audience must be rejected');
        } catch (OAuthServerException) {
            // Expected: the wrong audience and the bad signature both fail validation.
        }

        $byMessage = array_column($logger->records, 'context', 'message');
        $expectedFingerprint = [
            'client_id' => 'test-client',
            'kid' => '5c17409c-87f0-4713-814f-c864bfe876bc',
            'alg' => 'RS384',
            'jti' => 'fixture-jti',
            'claim_keys' => ['iss', 'sub', 'aud', 'exp', 'iat', 'jti', 'secret_claim'],
            'header_keys' => ['alg', 'typ', 'kid'],
        ];
        self::assertSame($expectedFingerprint, $byMessage['Parsed JWT token'] ?? null);

        $failure = $byMessage['JWT failed validation constraints'] ?? null;
        self::assertIsArray($failure);
        self::assertSame($expectedFingerprint, array_intersect_key($failure, $expectedFingerprint));
        self::assertSame('https://ehr.example/oauth2/default/token', $failure['expected_audience']);
        self::assertArrayNotHasKey('claims', $failure);

        $serialized = $encoder->jsonEncode($logger->records);
        self::assertStringNotContainsString('claim-value-that-must-not-be-logged', $serialized);
        self::assertStringNotContainsString('wrong-audience.example', $serialized);
    }
}
