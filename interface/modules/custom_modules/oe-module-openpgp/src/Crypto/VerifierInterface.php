<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Crypto;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpVerificationException;
use OpenEMR\Modules\OpenPgp\Key\KeyRegistryInterface;

interface VerifierInterface
{
    /**
     * Verify a detached ASCII-armored signature against the key registry.
     *
     * @throws OpenPgpVerificationException
     */
    public function verifyDetached(
        string $payload,
        string $armoredSignature,
        KeyRegistryInterface $registry,
    ): void;
}
