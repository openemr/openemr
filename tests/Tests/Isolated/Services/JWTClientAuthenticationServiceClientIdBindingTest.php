<?php

/**
 * Checks that a client_id sent with a JWT client assertion must name the assertion's client.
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
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\ClientRepository;
use OpenEMR\Common\Auth\OpenIDConnect\Repositories\JWTRepository;
use OpenEMR\Services\JWTClientAuthenticationService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class JWTClientAuthenticationServiceClientIdBindingTest extends TestCase
{
    private const ASSERTION_CLIENT = 'client-a';

    /**
     * @return array<string, array{array<string, string|list<string>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function acceptedClientIdProvider(): array
    {
        return [
            'no client_id' => [[]],
            'empty client_id' => [['client_id' => '']],
            'same client_id' => [['client_id' => self::ASSERTION_CLIENT]],
        ];
    }

    /**
     * @param array<string, string|list<string>> $extraParams
     */
    #[DataProvider('acceptedClientIdProvider')]
    public function testClientIdThatIsAbsentOrMatchesIsAccepted(array $extraParams): void
    {
        $clientId = $this->buildService()->extractClientIdFromJWT($this->buildRequest($extraParams));

        self::assertSame(self::ASSERTION_CLIENT, $clientId);
    }

    /**
     * @return array<string, array{array<string, string|list<string>>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function mismatchedClientIdProvider(): array
    {
        return [
            'another client' => [['client_id' => 'client-b']],
            'different case' => [['client_id' => 'CLIENT-A']],
            'array client_id' => [['client_id' => [self::ASSERTION_CLIENT]]],
        ];
    }

    /**
     * @param array<string, string|list<string>> $extraParams
     */
    #[DataProvider('mismatchedClientIdProvider')]
    public function testClientIdThatNamesAnotherClientIsRejected(array $extraParams): void
    {
        try {
            $this->buildService()->extractClientIdFromJWT($this->buildRequest($extraParams));
            self::fail('A client_id that differs from the assertion subject must be rejected');
        } catch (OAuthServerException $exception) {
            self::assertSame('invalid_client', $exception->getErrorType());
        }
    }

    private function buildService(): JWTClientAuthenticationService
    {
        return new JWTClientAuthenticationService(
            'https://ehr.example/oauth2/default/token',
            $this->createMock(ClientRepository::class),
            $this->createMock(JWTRepository::class),
            new FrozenClock(new \DateTimeImmutable('2026-01-01T00:00:00Z')),
            new NullLogger(),
        );
    }

    /**
     * @param array<string, string|list<string>> $extraParams
     */
    private function buildRequest(array $extraParams): ServerRequest
    {
        // Extraction reads the claims before any signature check, so an unsigned assertion is enough.
        $encoder = new JoseEncoder();
        $assertion = implode('.', [
            $encoder->base64UrlEncode($encoder->jsonEncode(['alg' => 'RS384', 'typ' => 'JWT'])),
            $encoder->base64UrlEncode($encoder->jsonEncode([
                'iss' => self::ASSERTION_CLIENT,
                'sub' => self::ASSERTION_CLIENT,
            ])),
            $encoder->base64UrlEncode('not-a-real-signature'),
        ]);

        return (new ServerRequest('POST', 'https://ehr.example/oauth2/default/token'))
            ->withParsedBody([
                'client_assertion_type' => JWTClientAuthenticationService::OAUTH_JWT_CLIENT_ASSERTION_TYPE,
                'client_assertion' => $assertion,
                ...$extraParams,
            ]);
    }
}
