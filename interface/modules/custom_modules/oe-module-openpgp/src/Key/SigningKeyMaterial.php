<?php

/**
 * Secret material needed to create a detached signature.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Key;

final readonly class SigningKeyMaterial
{
    public function __construct(
        public string $fingerprint,
        public string $armoredPublicKey,
        public string $armoredSecretKey,
        public string $passphrase,
    ) {
    }
}
