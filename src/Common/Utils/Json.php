<?php

/**
 * JSON encoding and decoding that throws on failure instead of returning false or null.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

final class Json
{
    /**
     * Drops JSON_PARTIAL_OUTPUT_ON_ERROR, since it would turn a failure into partial output.
     *
     * @throws \JsonException when the value cannot be encoded
     */
    public static function encode(mixed $value, int $flags = 0): string
    {
        return json_encode($value, JSON_THROW_ON_ERROR | ($flags & ~JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /**
     * Decodes objects as associative arrays.
     *
     * @param int<1, max> $depth Maximum nesting depth; pass a lower value to bound untrusted input
     * @throws \JsonException when the text is not valid JSON or nests deeper than $depth
     */
    public static function decode(string $json, int $depth = 512): mixed
    {
        return json_decode($json, true, $depth, JSON_THROW_ON_ERROR);
    }

    /**
     * Decodes objects as stdClass instances.
     *
     * @param int<1, max> $depth Maximum nesting depth; pass a lower value to bound untrusted input
     * @throws \JsonException when the text is not valid JSON or nests deeper than $depth
     */
    public static function decodeObjects(string $json, int $depth = 512): mixed
    {
        return json_decode($json, false, $depth, JSON_THROW_ON_ERROR);
    }
}
