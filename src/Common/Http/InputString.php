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

use Composer\Pcre\Preg;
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

    /**
     * Each field's value by field name, or the default when it is absent or not a string.
     *
     * @param InputBag<string> $bag
     * @param list<string> $keys
     * @return array<string, ?string>
     */
    public static function allOf(InputBag $bag, array $keys, ?string $default = null): array
    {
        $values = [];
        foreach ($keys as $key) {
            $values[$key] = self::of($bag, $key) ?? $default;
        }
        return $values;
    }

    /**
     * Whether the field is absent or holds a value that empty() calls empty:
     * '', '0' or an empty array.
     *
     * It keeps the meaning of empty($_POST['field']). Where '0' is a real
     * answer, compare of() with null or '' instead.
     *
     * @param InputBag<string> $bag
     */
    public static function isBlank(InputBag $bag, string $key): bool
    {
        return in_array($bag->all()[$key] ?? null, [null, '', '0', []], true);
    }

    /**
     * The field's value with every character but digits, plus and minus
     * removed, or null when it is absent or not a string.
     *
     * It keeps the characters filter_input(..., FILTER_SANITIZE_NUMBER_INT)
     * kept, so '2026-12-22' stays as it is and '2026/12/22' becomes '20261222'.
     *
     * @param InputBag<string> $bag
     */
    public static function numberCharsOf(InputBag $bag, string $key): ?string
    {
        $value = self::of($bag, $key);
        return $value === null ? null : Preg::replace('/[^0-9+\-]/', '', $value);
    }
}
