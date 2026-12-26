<?php

/**
 * Isolated tests for signing an AccessTokenEntity as a JWT.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect\Entities;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use League\OAuth2\Server\CryptKey;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use OpenEMR\Common\Auth\OpenIDConnect\Entities\AccessTokenEntity;
use OpenEMR\Common\Auth\OpenIDConnect\ServerSigningKeyId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AccessTokenEntityTest extends TestCase
{
    private const KEY_PATH_PRIVATE = __DIR__ . '/../../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-private.key';

    public function testAnIntegerUserIdentifierBecomesTheSubject(): void
    {
        $token = $this->newToken('client-1', 'token-1', 42);

        $jwt = $token->__toString();
        $this->assertNotSame('', $jwt);
        $parsed = (new Parser(new JoseEncoder()))->parse($jwt);

        self::assertInstanceOf(UnencryptedToken::class, $parsed);
        self::assertSame('42', $parsed->claims()->get('sub'));
        self::assertSame(['client-1'], $parsed->claims()->get('aud'));
        self::assertSame('token-1', $parsed->claims()->get('jti'));

        $privateKeyContents = file_get_contents(self::KEY_PATH_PRIVATE);
        self::assertIsString($privateKeyContents);
        self::assertSame(
            ServerSigningKeyId::fromPrivateKeyContents($privateKeyContents),
            $parsed->headers()->get('kid')
        );
    }

    /**
     * @return array<string, array{string, ?string, string|int|null, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function missingClaimProvider(): array
    {
        return [
            'empty client identifier' => ['', 'token-1', 'user-1', 'client identifier'],
            'no token identifier' => ['client-1', null, 'user-1', 'Access token identifier'],
            'no user identifier' => ['client-1', 'token-1', null, 'user identifier'],
            'empty user identifier' => ['client-1', 'token-1', '', 'user identifier'],
        ];
    }

    #[DataProvider('missingClaimProvider')]
    public function testItRefusesToSignWithoutARequiredClaim(
        string $clientId,
        ?string $tokenId,
        string|int|null $userIdentifier,
        string $expectedMessage,
    ): void {
        $token = $this->newToken($clientId, $tokenId, $userIdentifier);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);
        $token->__toString();
    }

    private function newToken(string $clientId, ?string $tokenId, string|int|null $userIdentifier): AccessTokenEntity
    {
        $client = $this->createStub(ClientEntityInterface::class);
        $client->method('getIdentifier')->willReturn($clientId);

        $token = new AccessTokenEntity();
        if ($tokenId !== null) {
            $token->setIdentifier($tokenId);
        }
        $token->setClient($client);
        $token->setExpiryDateTime(new \DateTimeImmutable('+1 hour'));
        $token->setUserIdentifier($userIdentifier);
        // Git tracks only the executable bit, so the fixture cannot carry the 0600 mode the check wants.
        $token->setPrivateKey(new CryptKey(self::KEY_PATH_PRIVATE, keyPermissionsCheck: false));
        return $token;
    }
}
