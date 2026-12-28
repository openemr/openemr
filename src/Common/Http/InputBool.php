<?php

/**
 * Read one boolean field from a request bag without letting bad input throw.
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

final class InputBool
{
    /**
     * The field's value as a boolean, or null when it is absent or not a boolean word.
     *
     * It applies FILTER_VALIDATE_BOOL's rules, the same ones that
     * filter_input(..., FILTER_VALIDATE_BOOLEAN) applied: "1", "true", "on" and
     * "yes" are true, and "0", "false", "off", "no" and "" are false, in any case.
     * InputBag::getBoolean() throws on any other value or an array, which a page
     * would otherwise turn into a 500.
     *
     * @param InputBag<string> $bag
     */
    public static function of(InputBag $bag, string $key): ?bool
    {
        $value = $bag->all()[$key] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $bool = $bag->filter($key, null, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return is_bool($bool) ? $bool : null;
    }
}
