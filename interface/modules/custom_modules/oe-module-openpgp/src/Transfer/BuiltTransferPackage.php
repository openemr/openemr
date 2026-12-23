<?php

/**
 * Result of building a signed+encrypted transfer package.
 *
 * The passphrase (password-fallback mode only) is returned once for display and
 * must never be logged or persisted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

final readonly class BuiltTransferPackage
{
    public function __construct(
        public string $filename,
        public string $ciphertext,
        public string $packageSha3_512,
        public string $manifestJson,
        public ?string $passphrase = null,
    ) {
    }
}
