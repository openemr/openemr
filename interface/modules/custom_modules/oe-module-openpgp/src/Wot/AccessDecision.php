<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Wot;

final readonly class AccessDecision
{
    public function __construct(
        public bool $allowed,
        public TrustLevel $level,
        public string $trustPath,
        public ?string $supervisor,
        public string $reason,
        public bool $breakGlass = false,
    ) {
    }
}
