<?php

/**
 * Verifies a WebAuthn registration ceremony and extracts an ES256 SPKI public key.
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

final class WebAuthnRegistrationVerifier
{
    /**
     * @return array{credentialId: string, publicKeyPem: string, signCount: int}
     */
    public function verify(
        string $clientDataJson,
        string $attestationObject,
        string $expectedChallenge,
        string $expectedRpId,
        ?string $expectedOrigin = null,
    ): array {
        $client = json_decode($clientDataJson, true);
        if (!is_array($client)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn client data');
        }
        $type = $client['type'] ?? null;
        $challenge = $client['challenge'] ?? null;
        $origin = $client['origin'] ?? null;
        if ($type !== 'webauthn.create' || !is_string($challenge)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn create type');
        }
        $normalizedExpected = rtrim(strtr($expectedChallenge, '+/', '-_'), '=');
        $normalizedGot = rtrim(strtr($challenge, '+/', '-_'), '=');
        if (!hash_equals($normalizedExpected, $normalizedGot)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn create challenge');
        }
        if ($expectedOrigin !== null && is_string($origin) && $origin !== $expectedOrigin) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn create origin');
        }

        $reader = new CborReader($attestationObject);
        $attestation = $reader->read();
        if (!is_array($attestation)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn attestation');
        }
        $authData = $attestation['authData'] ?? null;
        if (!is_string($authData) || strlen($authData) < 37) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn authData');
        }
        if (!hash_equals(hash('sha256', $expectedRpId, true), substr($authData, 0, 32))) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn create rpid');
        }
        $flags = ord($authData[32]);
        if (($flags & 0x01) !== 0x01 || ($flags & 0x40) !== 0x40) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn create flags');
        }
        $countUnpack = unpack('NsignCount', substr($authData, 33, 4));
        if ($countUnpack === false || !isset($countUnpack['signCount']) || !is_int($countUnpack['signCount'])) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn create sign count');
        }
        if (strlen($authData) < 55) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn attested credential');
        }
        $credLenUnpack = unpack('nlen', substr($authData, 53, 2));
        if ($credLenUnpack === false || !isset($credLenUnpack['len']) || !is_int($credLenUnpack['len'])) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn credential length');
        }
        $credLen = $credLenUnpack['len'];
        $credStart = 55;
        if ($credLen <= 0 || strlen($authData) < $credStart + $credLen) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn credential id');
        }
        $credentialId = substr($authData, $credStart, $credLen);
        $coseBytes = substr($authData, $credStart + $credLen);
        $coseReader = new CborReader($coseBytes);
        $cose = $coseReader->read();
        if (!is_array($cose)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn cose key');
        }
        $pem = $this->coseEc2ToPem($cose);
        return [
            'credentialId' => WebAuthnAssertionVerifier::base64UrlEncode($credentialId),
            'publicKeyPem' => $pem,
            'signCount' => $countUnpack['signCount'],
        ];
    }

    /**
     * @param array<int|string, mixed> $cose
     */
    private function coseEc2ToPem(array $cose): string
    {
        $kty = $cose[1] ?? null;
        $alg = $cose[3] ?? null;
        $crv = $cose[-1] ?? null;
        $x = $cose[-2] ?? null;
        $y = $cose[-3] ?? null;
        if ($kty !== 2 || $alg !== -7 || $crv !== 1 || !is_string($x) || !is_string($y)) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn cose es256');
        }
        if (strlen($x) !== 32 || strlen($y) !== 32) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn cose coordinates');
        }
        $prefix = hex2bin('3059301306072a8648ce3d020106082a8648ce3d03010703420004');
        if ($prefix === false) {
            throw new OpenPgpCryptoException('OpenPGP operation failed: webauthn spki');
        }
        $spki = $prefix . $x . $y;
        return "-----BEGIN PUBLIC KEY-----\n"
            . chunk_split(base64_encode($spki), 64, "\n")
            . "-----END PUBLIC KEY-----\n";
    }
}
