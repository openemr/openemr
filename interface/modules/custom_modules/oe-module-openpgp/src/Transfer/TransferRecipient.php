<?php

/**
 * Recipient public key for asymmetric transfer export.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

final readonly class TransferRecipient
{
    public function __construct(
        public string $fingerprint,
        public string $armoredPublicKey,
        public bool $verified,
    ) {
    }
}
