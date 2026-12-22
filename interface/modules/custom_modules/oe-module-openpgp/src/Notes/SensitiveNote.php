<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Notes;

use DateTimeImmutable;

final readonly class SensitiveNote
{
    public function __construct(
        public int $id,
        public int $pid,
        public int $authorUserId,
        public string $ciphertext,
        public DateTimeImmutable $created,
    ) {
    }
}
