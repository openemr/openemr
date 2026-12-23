<?php

/**
 * Deterministic companion stand-in for tests and local dry-runs.
 *
 * A valid signature is the ASCII token MOCK:&lt;FINGERPRINT&gt;:&lt;sha256(payload)&gt;.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Exception\VerificationFailureReason;

final class MockCompanionVerifier implements ChallengeVerifierInterface
{
    public static function sign(string $payload, string $fingerprint): string
    {
        return 'MOCK:' . strtoupper($fingerprint) . ':' . hash('sha256', $payload);
    }

    public function verify(string $payload, string $armoredSignature, array $allowedFingerprints): string
    {
        $parts = explode(':', $armoredSignature, 3);
        if (count($parts) !== 3 || $parts[0] !== 'MOCK') {
            throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
        }
        $fp = strtoupper($parts[1]);
        $expected = hash('sha256', $payload);
        if (!hash_equals($expected, $parts[2])) {
            throw new OpenPgpVerificationException(VerificationFailureReason::BadSignature);
        }
        $allowed = array_map(strtoupper(...), $allowedFingerprints);
        if (!in_array($fp, $allowed, true)) {
            throw new OpenPgpVerificationException(VerificationFailureReason::UnknownKey);
        }
        return $fp;
    }
}
