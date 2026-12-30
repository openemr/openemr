<?php

/**
 * JsonUtils - JSON decoding that throws instead of returning null on bad input.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

use OpenEMR\Common\Utils\Json;

final class JsonUtils
{
    /**
     * Decodes a JSON array or object, with objects as associative arrays.
     *
     * @return array<array-key, mixed>|null null when $json is valid JSON but a scalar or null
     * @throws \JsonException when $json is not valid JSON
     */
    public static function decodeArray(string $json): ?array
    {
        $decoded = Json::decode($json);
        return is_array($decoded) ? $decoded : null;
    }
}
