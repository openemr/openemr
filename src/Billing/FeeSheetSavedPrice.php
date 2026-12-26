<?php

/**
 * The unit price of a saved fee sheet line, for a save by a user who may not see prices.
 *
 * That user can't have changed the price, so it comes from the saved line: it may have been set by
 * hand, or the schedule may have changed since. Only choosing another price level prices the line again.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final readonly class FeeSheetSavedPrice
{
    /** @param float $units The saved units as the page shows them. */
    public function __construct(private float $fee, private float $units, private string $level)
    {
    }

    /**
     * @param array<mixed> $row A billing or drug_sales row.
     * @param string $unitsColumn The row's units column.
     * @param float $basicUnits Inventory units in one unit on the page, for a product.
     */
    public static function fromRow(array $row, string $unitsColumn, float $basicUnits = 1.0): self
    {
        $fee = $row['fee'] ?? null;
        $units = $row[$unitsColumn] ?? null;
        $level = $row['pricelevel'] ?? null;
        return new self(
            is_numeric($fee) ? (float) $fee : 0.0,
            is_numeric($units) ? (float) $units / $basicUnits : 0.0,
            is_string($level) ? $level : ''
        );
    }

    /**
     * The saved unit price, or null when the user chose another price level.
     *
     * @param string $postedLevel '' when the page has no price level to choose.
     * @param string $defaultLevel The level the page selects for a line saved without one.
     */
    public function unitPrice(string $postedLevel, string $defaultLevel): ?float
    {
        $shownLevel = $this->level !== '' ? $this->level : $defaultLevel;
        if ($postedLevel !== '' && $postedLevel !== $shownLevel) {
            return null;
        }
        return $this->fee / ($this->units ?: 1.0);
    }
}
