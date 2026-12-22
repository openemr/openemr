<?php

/**
 * Canonical JSON for e-sign payloads: UTF-8, sorted keys, no whitespace.
 *
 * Do not use ESign Verification::stringifyArray().
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Supermagnum <krbjhvee@online.no>
 * @copyright Copyright (c) 2026 Supermagnum
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Modules\OpenPgp\Payload;

use OpenEMR\Modules\OpenPgp\Exception\OpenPgpCryptoException;

final class CanonicalPayload
{
    /**
     * @param array<mixed> $data
     */
    public static function encode(array $data): string
    {
        try {
            $normalized = self::normalize($data);
            $json = \OpenEMR\Common\Utils\Json::encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (\Throwable $e) {
            throw OpenPgpCryptoException::fromThrowable($e, 'canonical payload');
        }
        return $json;
    }

    /**
     * @return mixed
     */
    private static function normalize(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $isList = array_is_list($value);
        if ($isList) {
            $out = [];
            foreach ($value as $item) {
                $out[] = self::normalize($item);
            }
            return $out;
        }
        /** @var array<string, mixed> $value */
        ksort($value, SORT_STRING);
        $out = [];
        foreach ($value as $key => $item) {
            $out[(string) $key] = self::normalize($item);
        }
        return $out;
    }
}
