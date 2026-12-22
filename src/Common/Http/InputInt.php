<?php

/**
 * Read one integer field from a request bag without letting bad input throw.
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

final class InputInt
{
    /**
     * The field's value as an integer, or null when it is absent or not an integer.
     *
     * It applies FILTER_VALIDATE_INT's rules, the same ones that
     * filter_input(..., FILTER_VALIDATE_INT) applied, so it allows surrounding
     * whitespace and a leading sign and rejects leading zeros.
     * InputBag::getInt() throws BadRequestException on an invalid or array
     * value, which an unauthenticated page would otherwise turn into a 500.
     *
     * @param InputBag<string> $bag
     */
    public static function of(InputBag $bag, string $key): ?int
    {
        $value = $bag->all()[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $int = $bag->filter($key, null, FILTER_VALIDATE_INT, FILTER_NULL_ON_FAILURE);

        return is_int($int) ? $int : null;
    }
}
