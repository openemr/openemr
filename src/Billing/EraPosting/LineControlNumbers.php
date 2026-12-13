<?php

/**
 * The line item control numbers a payer returned for a claim (REF*6R): the billing.id of
 * each line as the 837 sent it. They say which patient and encounter the payer answered,
 * apart from the claim id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing\EraPosting;

use OpenEMR\Common\Database\QueryUtils;

final class LineControlNumbers
{
    /** LX01, the 837's line counter, is at most three digits. */
    private const HIGHEST_LINE_COUNTER = 999;

    /**
     * Normalize an ERA REF*6R candidate that can name a billing row, excluding LX01 counters.
     */
    public static function normalize(mixed $number): ?int
    {
        if (!is_string($number) || $number === '' || !ctype_digit($number)) {
            return null;
        }
        $number = ltrim($number, '0');
        if ($number === '') {
            return null;
        }
        $integer = filter_var($number, FILTER_VALIDATE_INT);
        return is_int($integer) && $integer > self::HIGHEST_LINE_COUNTER ? $integer : null;
    }

    /**
     * The normalized billing-id candidates above 999 from parsed ERA data or a caller's list.
     *
     * @param mixed $out parsed claim or raw line control values
     * @return list<int>
     */
    public static function fromEra(mixed $out): array
    {
        if (!is_array($out)) {
            return [];
        }
        $numbers = [];
        $listed = $out['line_control_numbers'] ?? [];
        foreach (is_array($listed) ? $listed : [] as $number) {
            $normalized = self::normalize($number);
            if ($normalized !== null) {
                $numbers[] = $normalized;
            }
        }
        $lines = $out['svc'] ?? [];
        foreach (is_array($lines) ? $lines : [] as $line) {
            $number = is_array($line) ? ($line['line_ctrl'] ?? null) : null;
            $normalized = self::normalize($number);
            if ($normalized !== null) {
                $numbers[] = $normalized;
            }
        }
        return array_values(array_unique($numbers));
    }

    /**
     * Whether any candidate is a charge of another patient or encounter than the one the claim id named.
     *
     * @param list<int> $lineControlNumbers normalized billing-id candidates above 999
     */
    public static function nameAnotherClaim(array $lineControlNumbers, int $pid, int $encounter): bool
    {
        if ($lineControlNumbers === []) {
            return false;
        }
        $rows = QueryUtils::fetchRecords(
            'SELECT DISTINCT pid, encounter FROM billing WHERE id IN (' . implode(', ', array_fill(0, count($lineControlNumbers), '?')) . ')',
            $lineControlNumbers
        );
        foreach ($rows as $row) {
            $rowPid = $row['pid'] ?? null;
            $rowEncounter = $row['encounter'] ?? null;
            if (!is_numeric($rowPid) || !is_numeric($rowEncounter)) {
                continue;
            }
            if ((int) $rowPid !== $pid || (int) $rowEncounter !== $encounter) {
                return true;
            }
        }
        return false;
    }
}
