<?php

/**
 * Guards positional Globals form submissions against index shifts and
 * PHP max_input_vars truncation.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Globals;

final class GlobalsSaveGuard
{
    /**
     * Check whether a posted positional Globals form index still refers to the
     * expected metadata key. Returns true when global_id_<index> was not posted
     * (legacy caller) or matches $expectedId, and false on a shifted mismatch.
     */
    public static function postedGlobalIdMatches(
        string $expectedId,
        mixed $postedId,
        bool $requirePostedId = false,
    ): bool {
        if (!is_string($postedId) || $postedId === '') {
            return !$requirePostedId;
        }

        return $postedId === $expectedId;
    }

    /**
     * Decode the trailing JSON manifest mapping rendered positional index to global id.
     * Returns null when absent or invalid JSON.
     *
     * @return array<int, string>|null
     */
    public static function decodeGlobalIdMap(mixed $raw): ?array
    {
        if (!is_string($raw) || $raw === '') {
            return null;
        }
        try {
            $decoded = json_decode($raw, true, 4, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }
        if (!is_array($decoded)) {
            return null;
        }
        $map = [];
        foreach ($decoded as $index => $id) {
            if (!is_int($index) || $index < 0 || !is_string($id) || $id === '') {
                return null;
            }
            $map[$index] = $id;
        }

        return $map;
    }

    /**
     * True when the leading marker was posted (a browser form submission)
     * but the trailing global_id_map manifest was truncated away (e.g. by max_input_vars).
     */
    public static function isTruncatedGlobalPost(bool $expectedPresent, mixed $rawMap): bool
    {
        return $expectedPresent && self::decodeGlobalIdMap($rawMap) === null;
    }

    /**
     * Detect whether a globals form POST carries global_id_<index> guard fields.
     *
     * @param iterable<int|string> $postedKeys
     */
    public static function hasPostedGlobalIds(iterable $postedKeys): bool
    {
        foreach ($postedKeys as $key) {
            if (is_string($key) && str_starts_with($key, 'global_id_') && $key !== 'global_id_map' && $key !== 'global_id_map_expected') {
                return true;
            }
        }

        return false;
    }
}
