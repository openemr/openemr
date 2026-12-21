<?php

/**
 * A billing line key split into its code and modifier.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\PaymentProcessing;

final readonly class LineCode
{
    private function __construct(
        public int|string $code,
        public string $modifier,
    ) {
    }

    /**
     * Split a "code:modifier" line key at its first colon. A key with no
     * colon, or one that starts with a colon, is all code. An int key (PHP
     * turns numeric array keys into ints) stays an int.
     */
    public static function fromLineKey(int|string $key): self
    {
        if (is_int($key) || !str_contains($key, ':') || str_starts_with($key, ':')) {
            return new self($key, '');
        }
        [$code, $modifier] = explode(':', $key, 2);
        return new self($code, $modifier);
    }
}
