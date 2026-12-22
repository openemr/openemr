<?php

/**
 * Verifies a companion (or mock) signature over a login challenge.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Smartcard;

interface ChallengeVerifierInterface
{
    /**
     * @param list<string> $allowedFingerprints Uppercase fingerprints belonging to the user
     *
     * @return string Fingerprint that produced a valid signature
     */
    public function verify(string $payload, string $armoredSignature, array $allowedFingerprints): string;
}
