<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Audit;

final readonly class AuditChainEntry
{
    public function __construct(
        public int $id,
        public string $prevHash,
        public string $payload,
        public string $entryHash,
        public ?string $siteSignature = null,
    ) {
    }
}
