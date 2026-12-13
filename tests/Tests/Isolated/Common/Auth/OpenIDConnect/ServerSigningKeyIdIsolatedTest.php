<?php

/**
 * Isolated tests for server signing key identifiers.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    OpenEMR
 * @copyright Copyright (c) 2026 OpenEMR
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Auth\OpenIDConnect\ServerSigningKeyId;
use PHPUnit\Framework\TestCase;

final class ServerSigningKeyIdIsolatedTest extends TestCase
{
    private const PRIVATE_KEY_PATH = __DIR__ . '/../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-private.key';
    private const PUBLIC_KEY_PATH = __DIR__ . '/../../../../data/Unit/Common/Auth/Grant/openemr-rsa384-public.pem';

    public function testRsaKeyIdUsesCanonicalJwkThumbprint(): void
    {
        self::assertSame(
            'AuCy3xpUXDHppdPnS3oAqU6Roq1O40kcx-zwvNwnchE',
            ServerSigningKeyId::fromRsaParameters("\x01\x02\x03\x04", "\x01\x00\x01")
        );
    }

    public function testPrivateAndPublicKeyParametersProduceTheSameId(): void
    {
        $privateKeyContents = file_get_contents(self::PRIVATE_KEY_PATH);
        self::assertIsString($privateKeyContents);
        $privateKeyId = ServerSigningKeyId::fromPrivateKeyContents($privateKeyContents);

        $publicKeyContents = file_get_contents(self::PUBLIC_KEY_PATH);
        self::assertIsString($publicKeyContents);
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
