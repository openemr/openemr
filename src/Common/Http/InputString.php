<?php

/**
 * Read one string field from a request bag without letting an array value throw.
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

final class InputString
{
    /**
     * The field's value, or null when it is absent or not a string.
     *
     * InputBag::getString() throws BadRequestException when a client posts
     * the field as an array (`field[]=x`), which an unauthenticated page
     * would otherwise turn into a 500.
     *
     * @param InputBag<string> $bag
     */
    public static function of(InputBag $bag, string $key): ?string
    {
        $value = $bag->all()[$key] ?? null;
        return is_string($value) ? $value : null;
    }
}
