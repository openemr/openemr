<?php

/**
 * Builds URL query strings from typed parameter maps
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Http;

/**
 * Encodes keys and values exactly as urlencode() does (a space becomes '+'),
 * so a hand-concatenated query string can be replaced without changing a byte.
 * The result is URL-encoded, not HTML- or JS-escaped: pass it through attr()
 * or js_escape() at the point of output.
 */
final class QueryString
{
    /**
     * Coerces like buildUntyped() when a value's runtime type differs from its PHPDoc.
     *
     * @param array<string, string|int> $params
     * @throws \InvalidArgumentException when a value is an array or a non-Stringable object
     */
    public static function build(array $params): string
    {
        return self::encode($params);
    }

    /**
     * Appends with '?' or '&' as $url requires, keeping any #fragment last.
     * Returns $url unchanged when $params is empty.
     *
     * @param array<string, string|int> $params
     * @throws \InvalidArgumentException when a value is an array or a non-Stringable object
     */
    public static function append(string $url, array $params): string
    {
        return self::appendQuery($url, self::encode($params));
    }

    private static function appendQuery(string $url, string $query): string
    {
        if ($query === '') {
            return $url;
        }

        $parts = explode('#', $url, 2);
        $base = $parts[0];
        $fragment = isset($parts[1]) ? '#' . $parts[1] : '';

        return $base . self::separatorFor($base) . $query . $fragment;
    }

    /**
     * For values PHPStan cannot type yet, such as database rows. Coerces each
     * value as urlencode() and attr_url() do, so replacing them keeps the URL
     * byte-identical.
     *
     * @param array<string, mixed> $params
     * @throws \InvalidArgumentException when a value is an array or a non-Stringable object
     */
    public static function buildUntyped(array $params): string
    {
        return self::encode($params);
    }

    /**
     * append() for untyped values; see buildUntyped().
     *
     * @param array<string, mixed> $params
     * @throws \InvalidArgumentException when a value is an array or a non-Stringable object
     */
    public static function appendUntyped(string $url, array $params): string
    {
        return self::appendQuery($url, self::encode($params));
    }

    /**
     * http_build_query() alone would drop a null, print false as 0, and nest an array.
     *
     * @param array<string, mixed> $params
     */
    private static function encode(array $params): string
    {
        $coerced = [];
        foreach ($params as $key => $value) {
            $coerced[$key] = match (true) {
                $value === null, $value === false => '',
                $value === true => '1',
                is_string($value) => $value,
                is_int($value), is_float($value), $value instanceof \Stringable => (string) $value,
                default => throw new \InvalidArgumentException(sprintf(
                    'Query parameter "%s" must be a scalar or Stringable, %s given',
                    $key,
                    get_debug_type($value),
                )),
            };
        }
        // Pass the separator explicitly; the default comes from the arg_separator.output ini setting.
        return http_build_query($coerced, '', '&', PHP_QUERY_RFC1738);
    }

    private static function separatorFor(string $base): string
    {
        if (!str_contains($base, '?')) {
            return '?';
        }
        if (str_ends_with($base, '?') || str_ends_with($base, '&')) {
            return '';
        }
        return '&';
    }
}
