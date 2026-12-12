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
    /**
     * Whether any of the numbers is a charge of another patient or encounter than the one
     * the claim id named. Numbers that are not charges here decide nothing: a payer may
     * return its own, and a claim sent before OpenEMR sent them has none.
     *
     * @param list<string> $lineControlNumbers
     */
    public static function nameAnotherClaim(array $lineControlNumbers, int $pid, int $encounter): bool
    {
        $ids = array_values(array_unique(array_filter($lineControlNumbers, ctype_digit(...))));
        if ($ids === []) {
            return false;
        }
        $rows = QueryUtils::fetchRecords(
            'SELECT DISTINCT pid, encounter FROM billing WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids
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
