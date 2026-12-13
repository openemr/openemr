<?php

/**
 * The patient and encounter of a claim id a payer sent back without its separator.
 *
 * A claim goes out as pid-encounter. Some payers return the two run together, and "223" is
 * then patient 2 encounter 23 as well as patient 22 encounter 3. A split is taken only when
 * something else confirms it: the line item control numbers the 835 returned (REF*6R, the
 * billing.id of each line), or else a patient of the ERA's name who has that encounter.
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

final readonly class UnseparatedClaimId
{
    /**
     * @param int  $pid       0 when the claim id was not resolved
     * @param int  $encounter 0 when the claim id was not resolved
     * @param bool $ambiguous the claim id fits more than one patient, so none was taken
     */
    private function __construct(
        public int $pid,
        public int $encounter,
        public bool $ambiguous,
    ) {
    }

    /**
     * @param string       $claimId            CLP01 with no space or hyphen in it
     * @param list<string> $lineControlNumbers REF*6R of the claim's service lines, as the payer returned them
     */
    public static function resolve(string $claimId, string $lastName, string $firstName, array $lineControlNumbers): self
    {
        if (!ctype_digit($claimId)) {
            return new self(0, 0, false);
        }

        $named = self::fromLineControlNumbers($claimId, $lineControlNumbers);
        if ($named !== null) {
            return $named;
        }

        $candidates = [];
        $patients = QueryUtils::fetchTableColumn(
            'SELECT pid FROM patient_data WHERE lname LIKE ? AND fname LIKE ? ORDER BY pid DESC',
            'pid',
            [$lastName, $firstName]
        );
        foreach ($patients as $pid) {
            if (!is_int($pid) && !(is_string($pid) && ctype_digit($pid))) {
                continue;
            }
            $prefix = (string) $pid;
            if (!str_starts_with($claimId, $prefix)) {
                continue;
            }
            $encounter = substr($claimId, strlen($prefix));
            if ($encounter === '' || $encounter[0] === '0' || !self::encounterExists((int) $prefix, (int) $encounter)) {
                continue;
            }
            $candidates[] = [(int) $prefix, (int) $encounter];
        }

        return match (count($candidates)) {
            0 => new self(0, 0, false),
            1 => new self($candidates[0][0], $candidates[0][1], false),
            default => new self(0, 0, true),
        };
    }

    /**
     * The one patient and encounter the returned line control numbers belong to, when its
     * pid followed by its encounter is the claim id. Numbers that name no charge, or charges
     * of more than one encounter, or an encounter the claim id does not spell, decide nothing.
     *
     * @param list<string> $lineControlNumbers
     */
    private static function fromLineControlNumbers(string $claimId, array $lineControlNumbers): ?self
    {
        $ids = array_values(array_unique(array_filter($lineControlNumbers, ctype_digit(...))));
        if ($ids === []) {
            return null;
        }
        $rows = QueryUtils::fetchRecords(
            'SELECT DISTINCT pid, encounter FROM billing WHERE id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')',
            $ids
        );
        if (count($rows) !== 1) {
            return null;
        }
        $pid = $rows[0]['pid'] ?? null;
        $encounter = $rows[0]['encounter'] ?? null;
        if (!is_numeric($pid) || !is_numeric($encounter) || (int) $pid . (int) $encounter !== $claimId) {
            return null;
        }

        return new self((int) $pid, (int) $encounter, false);
    }

    private static function encounterExists(int $pid, int $encounter): bool
    {
        return QueryUtils::fetchRecords(
            'SELECT 1 FROM form_encounter WHERE pid = ? AND encounter = ? LIMIT 1',
            [$pid, $encounter]
        ) !== [];
    }
}
