<?php

/**
 * One file inside an OpenPGP transfer package (documents, CCDA, signatures).
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Transfer;

final readonly class TransferFile
{
    public function __construct(
        public string $path,
        public string $contents,
    ) {
        if ($path === '' || str_contains($path, '..') || str_starts_with($path, '/')) {
            throw new \InvalidArgumentException('Invalid transfer file path');
        }
    }

    public function sha3_512Hex(): string
    {
        return hash('sha3-512', $this->contents);
    }
}
