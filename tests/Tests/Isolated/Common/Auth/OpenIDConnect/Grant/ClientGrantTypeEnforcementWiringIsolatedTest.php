<?php

/**
 * Checks where OAuth2 grant types are enforced and verifies that an unregistered
 * grant is rejected before public client token issuance needs keys or a database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\Grant;

use DateInterval;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Repositories\AccessTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\AuthCodeRepositoryInterface;
use League\OAuth2\Server\Repositories\ClientRepositoryInterface;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\Repositories\ScopeRepositoryInterface;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\ClientEntity;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\ClientGrantTypeGuardTrait;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomAuthCodeGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomClientCredentialsGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomPasswordGrant;
use OpenEMR\Common\Auth\OpenIDConnect\Grant\CustomRefreshTokenGrant;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

#[Group('isolated')]
#[Group('security')]
final class ClientGrantTypeEnforcementWiringIsolatedTest extends TestCase
{
    private static function source(string $relativePath): string
    {
        $path = __DIR__ . '/../../../../../../../' . $relativePath;
        $content = file_get_contents($path);
        self::assertIsString($content, 'could not read ' . $relativePath);
        return $content;
    }

    /**
     * @return array<string, array{class-string, string, int}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function grantProvider(): array
    {
        $grantDir = 'src/Common/Auth/OpenIDConnect/Grant/';
        return [
            // Check during authorization, client validation, and token issuance for
            // public clients that skip validateClient().
            'authorization_code' => [CustomAuthCodeGrant::class, $grantDir . 'CustomAuthCodeGrant.php', 3],
            'refresh_token' => [CustomRefreshTokenGrant::class, $grantDir . 'CustomRefreshTokenGrant.php', 1],
            'password' => [CustomPasswordGrant::class, $grantDir . 'CustomPasswordGrant.php', 1],
            'client_credentials' => [CustomClientCredentialsGrant::class, $grantDir . 'CustomClientCredentialsGrant.php', 1],
        ];
    }

    /**
     * @param class-string $grantClass
     */
    #[DataProvider('grantProvider')]
    public function testGrantEnforcesRegisteredGrantTypes(string $grantClass, string $file, int $expectedCalls): void
    {
        $this->assertContains(ClientGrantTypeGuardTrait::class, class_uses($grantClass), $grantClass . ' must use ClientGrantTypeGuardTrait');
        $this->assertSame(
            $expectedCalls,
            preg_match_all('/\$this->assertClientMayUseGrant\(\s*\$client\s*,\s*\$this->getIdentifier\(\)/', self::source($file)),
            $grantClass . ' must check the client against its own grant identifier'
        );
    }

    public function testPublicClientWithoutAuthorizationCodeGrantCannotIssueAccessToken(): void
    {
        $client = new ClientEntity();
        $client->setIdentifier('public-client');
        $client->setIsConfidential(false);
        $client->setGrantTypes(['refresh_token']);

        $grant = new class (
            $this->createStub(AuthCodeRepositoryInterface::class),
            $this->createStub(RefreshTokenRepositoryInterface::class),
            new DateInterval('PT5M'),
            []
        ) extends CustomAuthCodeGrant {
            public function issueForClient(ClientEntity $client): void
            {
                $this->issueAccessToken(new DateInterval('PT1H'), $client, 'user');
            }
        };
        $grant->setLogger(new NullLogger());

        try {
            $grant->issueForClient($client);
            $this->fail('Expected token issuance to reject the unregistered authorization_code grant.');
        } catch (OAuthServerException $exception) {
            $this->assertSame('unauthorized_client', $exception->getErrorType());
            $this->assertSame(400, $exception->getHttpStatusCode());
        }
    }

    public function testDisabledPublicClientCannotRedeemAnAuthorizationCode(): void
    {
        $client = new ClientEntity();
        $client->setIdentifier('public-client');
        $client->setIsConfidential(false);
        $client->setIsEnabled(false);
        $client->setGrantTypes(['authorization_code']);
        $clients = $this->createStub(ClientRepositoryInterface::class);
        $clients->method('getClientEntity')->willReturn($client);
        $scopes = $this->createStub(ScopeRepositoryInterface::class);
        $scopes->method('finalizeScopes')->willReturn([]);
        $tokens = $this->createMock(AccessTokenRepositoryInterface::class);
        $tokens->expects($this->never())->method('getNewToken');

        $grant = new class (
            $this->createStub(AuthCodeRepositoryInterface::class),
            $this->createStub(RefreshTokenRepositoryInterface::class),
            new DateInterval('PT5M'),
            []
        ) extends CustomAuthCodeGrant {
            public function encryptCode(string $payload): string
            {
                return $this->encrypt($payload);
            }
        };
        $grant->setLogger(new NullLogger());
        $grant->setClientRepository($clients);
        $grant->setScopeRepository($scopes);
        $grant->setAccessTokenRepository($tokens);
        $grant->setEncryptionKey('disabled-public-client-test-key');
        $verifier = str_repeat('a', 43);
        // The code was issued while the client was still enabled.
        $code = $grant->encryptCode(Json::encode([
            'auth_code_id' => 'code',
            'client_id' => 'public-client',
            'expire_time' => time() + 60,
            'redirect_uri' => null,
            'scopes' => [],
            'user_id' => 'user',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]));
        $request = (new ServerRequest('POST', 'https://openemr.example/oauth2/default/token'))->withParsedBody([
            'client_id' => 'public-client',
            'code' => $code,
            'code_verifier' => $verifier,
        ]);

        $this->expectExceptionObject(OAuthServerException::invalidClient($request));
        $grant->respondToAccessTokenRequest($request, $this->createStub(ResponseTypeInterface::class), new DateInterval('PT1H'));
    }

    public function testAuthCodeJwtBranchDoesNotReturnBeforeTheEnabledAndGrantChecks(): void
    {
        $source = self::source('src/Common/Auth/OpenIDConnect/Grant/CustomAuthCodeGrant.php');
        $start = strpos($source, 'protected function validateClient(');
        $this->assertIsInt($start);
        $end = strpos($source, "\n    }\n", $start);
        $this->assertIsInt($end);
        $body = substr($source, $start, $end - $start);
        // exactly one return, at the end, after isEnabled() and the grant-type check
        $this->assertSame(1, substr_count($body, 'return $client;'));
        $this->assertLessThan(strrpos($body, 'return $client;'), strpos($body, '->isEnabled()'));
        $this->assertLessThan(strrpos($body, 'return $client;'), strpos($body, 'assertClientMayUseGrant'));
    }

    public function testRegistrationResolvesGrantTypesBeforePersisting(): void
    {
        $source = self::source('src/RestControllers/AuthorizationController.php');
        $resolve = strpos($source, 'resolveRegistrationGrantTypes(');
        $insert = strpos($source, 'insertNewClient(');
        $this->assertIsInt($resolve, 'clientRegistration must resolve grant_types through ClientGrantTypePolicy');
        $this->assertIsInt($insert);
        $this->assertLessThan($insert, $resolve, 'grant_types must be validated before the client is saved');
    }

    public function testScopeFinalizationAppliesTheGrantScopeRule(): void
    {
        $source = self::source('src/Common/Auth/OpenIDConnect/Repositories/ScopeRepository.php');
        $start = strpos($source, 'public function finalizeScopes(');
        $this->assertIsInt($start);
        $end = strpos($source, "\n    }\n", $start);
        $this->assertIsInt($end);
        $this->assertStringContainsString(
            '->grantAllowsScope(',
            substr($source, $start, $end - $start),
            'finalizeScopes must drop scopes the grant may not carry (user/patient scopes on client_credentials)'
        );
    }
}
