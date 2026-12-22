<?php

/**
 * WebAuthn assertion verification (ES256) against a stored SPKI public key.
 *
 * Follows the WebAuthn Level 2 assertion checks: type, challenge, origin/rpId
 * hash, user-present flag, and signature over authenticatorData || SHA-256(clientDataJSON).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\WebAuthn;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;
use ParagonIE\ConstantTime\Base64;

final class WebAuthnAssertionVerifier
{
    public function verify(
        string $clientDataJson,
        string $authenticatorData,
        string $signature,
        string $publicKeyPem,
        string $expectedChallenge,
        string $expectedRpId,
        ?string $expectedOrigin = null,
    ): int {
        $client = json_decode($clientDataJson, true);
        if (!is_array($client)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn client data');
        }
        $type = $client['type'] ?? null;
        $challenge = $client['challenge'] ?? null;
        $origin = $client['origin'] ?? null;
        if ($type !== 'webauthn.get' || !is_string($challenge)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn type');
        }
        if (!hash_equals($this->normalizeChallenge($expectedChallenge), $this->normalizeChallenge($challenge))) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn challenge');
        }
        if ($expectedOrigin !== null && is_string($origin) && $origin !== $expectedOrigin) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn origin');
        }
        if (strlen($authenticatorData) < 37) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn authenticator data');
        }
        $rpIdHash = substr($authenticatorData, 0, 32);
        if (!hash_equals(hash('sha256', $expectedRpId, true), $rpIdHash)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn rpid');
        }
        $flags = ord($authenticatorData[32]);
        if (($flags & 0x01) !== 0x01) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn user presence');
        }
        $signCount = unpack('NsignCount', substr($authenticatorData, 33, 4));
        if ($signCount === false || !isset($signCount['signCount']) || !is_int($signCount['signCount'])) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn sign count');
        }
        $signed = $authenticatorData . hash('sha256', $clientDataJson, true);
        $ok = openssl_verify($signed, $signature, $publicKeyPem, OPENSSL_ALGO_SHA256);
        if ($ok !== 1) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn signature');
        }
        return $signCount['signCount'];
    }

    public static function base64UrlDecode(string $value): string
    {
        $padded = strtr($value, '-_', '+/');
        $pad = strlen($padded) % 4;
        if ($pad > 0) {
            $padded .= str_repeat('=', 4 - $pad);
        }
        try {
            return Base64::decode($padded, true);
        } catch (\RangeException) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn base64');
        }
    }

    public static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private function normalizeChallenge(string $challenge): string
    {
        $trim = rtrim($challenge, '=');
        return strtr($trim, '+/', '-_');
    }
}
