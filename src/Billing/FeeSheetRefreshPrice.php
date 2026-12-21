<?php

/**
 * Calculate the displayed amount for an unsaved service on Fee Sheet refresh.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class FeeSheetRefreshPrice
{
    /** The hidden X sentinel requests native price lookup when staff cannot enter a price. */
    public static function isValidForSave(mixed $price, bool $useHiddenPrice): bool
    {
        return is_numeric($price) || ($useHiddenPrice && $price === 'X');
    }

    /**
     * @param array<string, mixed> $line Posted service fields.
     * @param array<string, mixed> $type Configuration for this code type.
     * @param callable $lookup Native FeeSheet::getPrice, used only for the X sentinel.
     * @return array{int, float|null} Units and total before native currency formatting.
     */
    public static function calculate(array $line, array $type, callable $lookup): array
    {
        $units = (int) ($line['units'] ?? 1) ?: 1;
        if (!isset($line['price']) && !empty($type['diag']) && empty($type['fee'])) {
            return [$units, 0.0];
        }

        $price = ($line['price'] ?? null) === 'X'
            ? $lookup($line['pricelevel'], $line['code_type'], $line['code'])
            : ($line['price'] ?? null);

        return [$units, is_numeric($price) ? (float) $price * $units : null];
    }
}
