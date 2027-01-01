<?php

/**
 * The confrontation visual field marks on the eye exam report.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\EyeMag;

final class VisualFieldMarks
{
    private const DEFECT = 'X';
    private const FULL = 'O';

    /**
     * Plain text marks for one eye's four quadrants, the same on screen and in the PDF.
     * Takes the ODVF1-4 or OSVF1-4 values, '1' for a defect.
     *
     * @return array<int, string> keyed 1 to 4, as the columns are numbered
     */
    public static function forEye(mixed $one, mixed $two, mixed $three, mixed $four): array
    {
        return array_map(
            static fn (mixed $quadrant): string => self::isDefect($quadrant) ? self::DEFECT : self::FULL,
            [1 => $one, 2 => $two, 3 => $three, 4 => $four],
        );
    }

    /**
     * Whether any quadrant of either eye has a defect.
     */
    public static function anyDefect(mixed ...$quadrants): bool
    {
        return array_any($quadrants, self::isDefect(...));
    }

    private static function isDefect(mixed $quadrant): bool
    {
        return $quadrant === '1' || $quadrant === 1;
    }
}
