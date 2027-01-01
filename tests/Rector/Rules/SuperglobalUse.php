<?php

/**
 * One use of a request superglobal in a file
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Rector\Rules;

use PhpParser\Node\Expr\ArrayDimFetch;

final readonly class SuperglobalUse
{
    /**
     * @param ?string $key The literal key, or null when the key is dynamic or absent
     * @param ?ArrayDimFetch $read The `$_GET['key']` node when the rule could replace it
     */
    public function __construct(
        public string $superglobal,
        public ?string $key,
        public ?ArrayDimFetch $read,
        public bool $isWrite,
        public bool $isArray,
    ) {
    }
}
