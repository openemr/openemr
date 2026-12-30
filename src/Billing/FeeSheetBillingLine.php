<?php

/**
 * Finds a saved billing line the fee sheet may change for a visit.
 *
 * A fee sheet page drawn for one visit posts that visit's billing line ids.
 * When the session has moved to another encounter of the patient since, the
 * save runs for the new encounter, so a posted id is looked up within the
 * visit being saved: another visit's line is never changed or deleted.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

use OpenEMR\Common\Database\QueryUtils;

final class FeeSheetBillingLine
{
    /**
     * The billing row $id when it is an unbilled, active line of this patient's visit, else null.
     * The ids come as the fee sheet holds them: ints or digit strings.
     *
     * @return array<mixed>|null
     */
    public function editable(mixed $id, mixed $pid, mixed $encounter): ?array
    {
        $id = self::id($id);
        $pid = self::id($pid);
        $encounter = self::id($encounter);
        if ($id === null || $pid === null || $encounter === null) {
            return null;
        }
        $row = QueryUtils::querySingleRow(
            'SELECT * FROM billing WHERE id = ? AND pid = ? AND encounter = ? AND billed = 0 AND activity = 1',
            [$id, $pid, $encounter]
        );
        return is_array($row) ? $row : null;
    }

    /** An id as a positive whole number, or null. */
    private static function id(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : null;
    }
}
