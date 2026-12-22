<?php

/**
 * Isolated tests for ClientRegistrationJwks.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect;

use League\OAuth2\Server\Exception\OAuthServerException;
use OpenEMR\Common\Auth\OpenIDConnect\ClientRegistrationJwks;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ClientRegistrationJwksIsolatedTest extends TestCase
{
    private const KEY_SET = ['keys' => [['kty' => 'RSA', 'kid' => 'k1', 'n' => 'AQAB', 'e' => 'AQAB']]];

    public function testAcceptsAKeySetObject(): void
    {
        self::assertSame(self::KEY_SET, ClientRegistrationJwks::parse(self::KEY_SET));
    }

    public function testAcceptsAKeySetSentAsAJsonString(): void
    {
        self::assertSame(self::KEY_SET, ClientRegistrationJwks::parse(Json::encode(self::KEY_SET)));
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function invalidProvider(): array
    {
        return [
            'null' => [null],
            'number' => [1],
            'string that is not JSON' => ['{"keys":'],
            'JSON string holding a number' => ['1'],
            'empty object' => [[]],
            'list instead of an object' => [['not', 'a', 'key', 'set']],
            'missing keys' => [['other' => []]],
            'keys is not a list' => [['keys' => ['a' => ['kty' => 'RSA']]]],
            'empty keys' => [['keys' => []]],
            'empty keys as a JSON string' => ['{"keys":[]}'],
            'key is not an object' => [['keys' => ['RSA']]],
            'key without kty' => [['keys' => [['kid' => 'k1']]]],
            'key with empty kty' => [['keys' => [['kty' => '']]]],
            'key with non-string kty' => [['keys' => [['kty' => 1]]]],
        ];
    }

    #[DataProvider('invalidProvider')]
    public function testRejectsAnythingButAKeySetWithKeys(mixed $jwks): void
    {
        try {
            ClientRegistrationJwks::parse($jwks);
        } catch (OAuthServerException $exception) {
            self::assertSame('invalid_client_metadata', $exception->getErrorType());
            return;
        }
        self::fail('The value should have been rejected');
    }
}
