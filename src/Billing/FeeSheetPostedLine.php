<?php

/**
 * Matches a fee sheet line posted from the page to the saved line it was drawn for.
 *
 * The fee sheet redraws after a post by loading the visit's saved lines and
 * taking each one's edited values from the posted line at the same position.
 * The page may have been drawn for another visit: when the session moves to
 * another encounter of the patient (another visit opened, the Billing
 * Manager's Misc Billing Options link), the next post from an open page
 * carries the first visit's lines. A posted line counts only for the saved
 * line with the same id.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Billing;

final class FeeSheetPostedLine
{
    /**
     * The posted line when it is the saved line $savedId, else null.
     *
     * @param mixed  $posted  the posted line at the saved line's position (bill[n] or prod[n]), if any
     * @param string $idKey   the posted line's id field: 'id' for services, 'sale_id' for products
     * @param mixed  $savedId the saved line's id (billing.id or drug_sales.sale_id)
     * @return array<mixed>|null
     */
    public static function forSavedLine(mixed $posted, string $idKey, mixed $savedId): ?array
    {
        if (!is_array($posted)) {
            return null;
        }
        $postedId = self::id($posted[$idKey] ?? null);
        return $postedId !== null && $postedId === self::id($savedId) ? $posted : null;
    }

    /** A line id as a positive whole number, or null. */
    private static function id(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : null;
    }
}
