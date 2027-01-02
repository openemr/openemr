<?php

/**
 * Derives the public JWK thumbprint used to identify OpenEMR's signing key.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Micky Tomar <53561753+shwetanktomar@users.noreply.github.com>
 * @copyright Copyright (c) 2026-2027 Micky Tomar
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Auth\OpenIDConnect;

use OpenEMR\Common\Utils\HttpUtils;
use OpenEMR\Common\Utils\Json;
use RuntimeException;

final class ServerSigningKeyId
{
    public static function fromPrivateKeyContents(string $keyContents, string $passphrase = ''): string
    {
        $privateKey = openssl_pkey_get_private($keyContents, $passphrase);
        if ($privateKey === false) {
            throw new RuntimeException('Unable to parse the OAuth2 private signing key');
        }

        $details = openssl_pkey_get_details($privateKey);
        if ($details === false || ($details['type'] ?? null) !== OPENSSL_KEYTYPE_RSA) {
            throw new RuntimeException('OAuth2 signing key must be an RSA key');
        }

        $rsa = $details['rsa'] ?? null;
        if (!is_array($rsa) || !is_string($rsa['n'] ?? null) || !is_string($rsa['e'] ?? null)) {
            throw new RuntimeException('OAuth2 RSA signing key is missing its public parameters');
        }

        return self::fromRsaParameters($rsa['n'], $rsa['e']);
    }

    public static function fromRsaParameters(string $modulus, string $exponent): string
    {
        $canonicalJwk = Json::encode([
            'e' => HttpUtils::base64url_encode($exponent),
            'kty' => 'RSA',
            'n' => HttpUtils::base64url_encode($modulus),
        ]);

        return HttpUtils::base64url_encode(hash('sha256', $canonicalJwk, true));
    }
}
