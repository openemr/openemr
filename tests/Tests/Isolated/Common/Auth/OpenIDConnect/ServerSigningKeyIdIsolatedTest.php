<?php

/**
 * Isolated tests for server signing key identifiers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Micky Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026-2027 Micky Tomar
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Auth\OpenIDConnect\ServerSigningKeyId;
use OpenEMR\Common\Utils\HttpUtils;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;

final class ServerSigningKeyIdIsolatedTest extends TestCase
{
    private const PRIVATE_KEY_PATH = __DIR__ . '/../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-private.key';
    private const PUBLIC_KEY_PATH = __DIR__ . '/../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-public.pem';

    public function testRsaKeyIdUsesCanonicalJwkThumbprint(): void
    {
        $modulus = HttpUtils::base64url_decode(
            '0vx7agoebGcQSuuPiLJXZptN9nndrQmbXEps2aiAFbWhM78LhWx4cbbfAAtVT86zwu1RK7aPFFxuhDR1L6tSoc_BJECPebWKRXjBZCiFV4n3oknjhMstn64tZ_2W-5JsGY4Hc5n9yBXArwl93lqt7_RN5w6Cf0h4QyQ5v-65YGjQR0_FDW2QvzqY368QQMicAtaSqzs8KJZgnYb9c7d0zgdAZHzu6qMQvRL5hajrn1n91CbOpbISD08qNLyrdkt-bFTWhAI4vMQFh6WeZu0fM4lFd2NcRwr3XPksINHaQ-G_xBniIqbw0Ls1jF44-csFCur-kEgU8awapJzKnqDKgw'
        );
        $exponent = HttpUtils::base64url_decode('AQAB');

        self::assertSame(
            'NzbLsXh8uDCcd-6MNwXF4W_7noWXFZAfHkxZsRGC9Xs',
            ServerSigningKeyId::fromRsaParameters($modulus, $exponent)
        );
    }

    public function testRejectsUnparseablePrivateKey(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unable to parse the OAuth2 private signing key');

        ServerSigningKeyId::fromPrivateKeyContents('not a private key');
    }

    public function testRejectsNonRsaPrivateKey(): void
    {
        $privateKey = openssl_pkey_new([
            'private_key_type' => OPENSSL_KEYTYPE_EC,
            'curve_name' => 'prime256v1',
        ]);
        self::assertNotFalse($privateKey);
        $keyContents = '';
        self::assertTrue(openssl_pkey_export($privateKey, $keyContents));
        self::assertIsString($keyContents);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('OAuth2 signing key must be an RSA key');

        ServerSigningKeyId::fromPrivateKeyContents($keyContents);
    }

    public function testPrivateAndPublicKeyParametersProduceTheSameId(): void
    {
        $filesystem = new Filesystem();
        $privateKeyContents = $filesystem->readFile(self::PRIVATE_KEY_PATH);
        $privateKeyId = ServerSigningKeyId::fromPrivateKeyContents($privateKeyContents);

        $publicKeyContents = $filesystem->readFile(self::PUBLIC_KEY_PATH);
        $publicKey = openssl_pkey_get_public($publicKeyContents);
        self::assertNotFalse($publicKey);
        $details = openssl_pkey_get_details($publicKey);
        self::assertIsArray($details);
        self::assertSame(OPENSSL_KEYTYPE_RSA, $details['type'] ?? null);
        $rsa = $details['rsa'] ?? null;
        self::assertIsArray($rsa);
        self::assertIsString($rsa['n'] ?? null);
        self::assertIsString($rsa['e'] ?? null);

        self::assertSame($privateKeyId, ServerSigningKeyId::fromRsaParameters($rsa['n'], $rsa['e']));
    }
}
