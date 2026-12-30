<?php

/**
 * Read one floating-point field from a request bag without letting bad input throw.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

use Symfony\Component\HttpFoundation\InputBag;

final class InputFloat
{
    /**
     * The field's value as a float, or null when it is absent or not a number.
     *
     * It applies FILTER_VALIDATE_FLOAT's rules, the same ones that
     * filter_input(..., FILTER_VALIDATE_FLOAT) applied, so it allows surrounding
     * whitespace, a leading sign and an exponent. An array value gives null
     * instead of the BadRequestException that InputBag::filter() throws for one.
     *
     * @param InputBag<string> $bag
     */
    public static function of(InputBag $bag, string $key): ?float
    {
        $value = $bag->all()[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $float = $bag->filter($key, null, FILTER_VALIDATE_FLOAT, FILTER_NULL_ON_FAILURE);

        return is_float($float) ? $float : null;
    }
}
