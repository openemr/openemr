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

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

interface SignerInterface
{
    /**
     * Create a cleartext/detached ASCII-armored signature over $payload.
     *
     * @throws OpenPgpCryptoException
     */
    public function signDetached(string $payload, string $secretKeyArmored, string $passphrase): string;
}
