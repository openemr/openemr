<?php

/**
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Auth\OpenIDConnect\ClientConnectionSettings;
use PHPUnit\Framework\TestCase;

final class ClientConnectionSettingsTest extends TestCase
{
    public function testReplacementNeedsAnRs384VerificationKey(): void
    {
        $rsa = ['kty' => 'RSA', 'n' => self::encodeBytes(256), 'e' => 'AQAB', 'kid' => 'signing'];
        $other = ['kty' => 'OKP', 'crv' => 'Ed25519', 'x' => self::encodeBytes(32)];
        self::assertFalse(self::accepts($other));
        self::assertFalse(self::accepts(array_replace($rsa, ['n' => self::encodeBytes(128)])));
        self::assertFalse(self::accepts($rsa + ['alg' => 'RS256']));
        self::assertFalse(self::accepts($rsa + ['use' => 'enc']));
        self::assertFalse(self::accepts($rsa + ['key_ops' => ['sign']]));
        self::assertFalse(self::accepts($rsa, $other + ['d' => 'private']));
        self::assertTrue(self::accepts($rsa));
        self::assertTrue(self::accepts($other, $rsa + ['alg' => 'RS384', 'key_ops' => ['verify']]));
    }

    private static function encodeBytes(int $length): string
    {
        return rtrim(strtr(base64_encode(str_repeat("\xab", $length)), '+/', '-_'), '=');
    }

    /** @param array<string, string|list<string>> ...$keys */
    private static function accepts(array ...$keys): bool
    {
        $jwks = json_encode(['keys' => $keys], JSON_THROW_ON_ERROR);
        return (new ClientConnectionSettings('', '', '', $jwks))->hasValidJwks();
    }
}
