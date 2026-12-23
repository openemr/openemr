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

final readonly class TrustPath
{
    /**
     * @param list<string> $fingerprints From anchor to subject
     * @param array<string, string> $notations Trusted notations only
     */
    public function __construct(
        public TrustLevel $level,
        public array $fingerprints,
        public int $hops,
        public array $notations = [],
        public ?string $supervisor = null,
    ) {
    }

    public function pathString(): string
    {
        return implode(' -> ', $this->fingerprints);
    }
}
