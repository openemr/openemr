<?php

/**
 * The prices table, read as the fee sheet prices a new line.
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

final readonly class FeeSheetPriceSchedule
{
    /**
     * @param bool $percentPricing The enable_percent_pricing setting: a level whose notes hold
     *                             a percentage is that much off the first level's price.
     *                             As on the page, that is the first active level with a price
     *                             for the item.
     */
    public function __construct(private bool $percentPricing)
    {
    }

    /**
     * The price of one unit of a service (codes.id, no selector) or a product
     * (drugs.drug_id and its template's selector) at a price level, or 0.0 when it has none.
     */
    public function unitPrice(int $itemId, string $selector, string $level): float
    {
        return $this->scheduledPrice($itemId, $selector, $level) ?? 0.0;
    }

    /** The same price, or null when the item has none at the level, so a price of zero can be told apart. */
    public function scheduledPrice(int $itemId, string $selector, string $level): ?float
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                lo.option_id,
                lo.notes,
                lo.activity,
                p.pr_price
            FROM list_options AS lo
            LEFT JOIN
                prices AS p
                ON lo.option_id = p.pr_level AND p.pr_id = ? AND p.pr_selector = ?
            WHERE lo.list_id = 'pricelevel'
            ORDER BY lo.seq, lo.title
            SQL,
            // prices.pr_id is a varchar, so a string uses its index.
            [(string) $itemId, $selector]
        );
        $base = null;
        foreach ($rows as $row) {
            if ($base === null && is_numeric($row['activity']) && (int) $row['activity'] === 1) {
                $base = self::price($row);
            }
            if ($row['option_id'] !== $level) {
                continue;
            }
            $percent = $this->percentPricing ? self::percentOff($row['notes']) : 0;
            $price = $percent > 0 ? $base ?? self::price($row) : self::price($row);
            return $price === null ? null : $price * ((100 - max($percent, 0)) / 100);
        }
        return null;
    }

    /** The level the fee sheet selects for a line that has none, or '' when no level is the default. */
    public function defaultLevel(): string
    {
        $level = QueryUtils::fetchSingleValue(
            <<<'SQL'
            SELECT option_id
            FROM list_options
            WHERE list_id = 'pricelevel' AND activity = 1 AND is_default = 1
            ORDER BY seq, title
            LIMIT 1
            SQL,
            'option_id'
        );
        return is_string($level) ? $level : '';
    }

    private static function percentOff(mixed $notes): int
    {
        return is_string($notes) && str_contains($notes, '%') ? intval(str_replace('%', '', $notes)) : 0;
    }

    /** @param array<mixed> $row */
    private static function price(array $row): ?float
    {
        $price = $row['pr_price'] ?? null;
        return is_numeric($price) ? (float) $price : null;
    }
}
