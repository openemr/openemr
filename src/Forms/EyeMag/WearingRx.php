<?php

/**
 * A glasses prescription the patient wears, as stored in form_eye_mag_wearing.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

final class WearingRx
{
    /**
     * The lens columns of a form_eye_mag_wearing row, prism as its horizontal
     * and vertical power and base.
     */
    public const LENS_COLUMNS = [
        'ODSPH', 'ODCYL', 'ODAXIS', 'ODADD', 'ODMIDADD', 'ODHPD', 'ODHBASE', 'ODVPD', 'ODVBASE',
        'OSSPH', 'OSCYL', 'OSAXIS', 'OSADD', 'OSMIDADD', 'OSHPD', 'OSHBASE', 'OSVPD', 'OSVBASE',
    ];

    /**
     * The acuities with the glasses, distance and near.
     */
    public const ACUITY_COLUMNS = ['ODVA', 'OSVA', 'ODNEARVA', 'OSNEARVA'];

    /**
     * Whether a stored row holds a prescription. Every save of the form
     * stores Rx #1, so most rows are blank.
     *
     * @param array<mixed> $row a form_eye_mag_wearing row
     */
    public static function hasLensValues(array $row): bool
    {
        return self::hasAny($row, self::LENS_COLUMNS);
    }

    /**
     * Whether the report lists the row: it has lens values or a comment, or it
     * is Rx #2 or later with acuities. Rx #1's acuities are shown with the
     * other acuities, so they alone don't list it.
     *
     * @param array<mixed> $row a form_eye_mag_wearing row
     */
    public static function isShownOnReport(array $row): bool
    {
        if (self::hasLensValues($row) || self::text($row, 'COMMENTS') !== '') {
            return true;
        }
        $rxNumber = $row['RX_NUMBER'] ?? null;
        $isFirst = $rxNumber === 1 || $rxNumber === '1';
        return !$isFirst && self::hasAny($row, self::ACUITY_COLUMNS);
    }

    /**
     * One eye's prism as written on a prescription: the horizontal power and
     * base, then the vertical, for example "2 BI, 1 BU". '' when none is entered.
     *
     * @param array<mixed> $row a form_eye_mag_wearing row
     * @param 'OD'|'OS' $eye
     */
    public static function prism(array $row, string $eye): string
    {
        $parts = [];
        foreach (['H', 'V'] as $direction) {
            $part = trim(self::text($row, $eye . $direction . 'PD') . ' ' . self::text($row, $eye . $direction . 'BASE'));
            if ($part !== '') {
                $parts[] = $part;
            }
        }
        return implode(', ', $parts);
    }

    /**
     * @param array<mixed> $row
     * @param list<string> $columns
     */
    private static function hasAny(array $row, array $columns): bool
    {
        foreach ($columns as $column) {
            if (self::text($row, $column) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * A text column's value, trimmed; '' when it is missing, NULL or blank.
     *
     * @param array<mixed> $row
     */
    private static function text(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        return is_string($value) ? trim($value) : '';
    }
}
