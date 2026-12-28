<?php

/**
 * PHQ-9 severity band for a total score.
 *
 * Cut-points are 5, 10, 15 and 20, following Kroenke, Spitzer and
 * Williams (2001), https://doi.org/10.1046/j.1525-1497.2001.016009606.x
 * A total of 0 is its own band so that a report never prints
 * "No depressive disorder" for a form where points were scored.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Abedel Hamdan
 * @copyright Copyright (c) 2026 Abedel Hamdan
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Forms\Phq9;

enum Phq9Severity
{
    case None;
    case Minimal;
    case Mild;
    case Moderate;
    case ModeratelySevere;
    case Severe;

    public static function fromTotal(int $total): self
    {
        return match (true) {
            $total <= 0 => self::None,
            $total < 5 => self::Minimal,
            $total < 10 => self::Mild,
            $total < 15 => self::Moderate,
            $total < 20 => self::ModeratelySevere,
            default => self::Severe,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::None => xl('No depressive disorder'),
            self::Minimal => xl('Minimal depressive disorder'),
            self::Mild => xl('Mild Depression'),
            self::Moderate => xl('Moderate Depression'),
            self::ModeratelySevere => xl('Moderately Severe Depression'),
            self::Severe => xl('Severe Depression'),
        };
    }

    /**
     * Whether the report should call out a positive item 9
     * (Suicidal Thoughts) next to the total. Only the lowest bands
     * need it, because their label could otherwise read as an
     * all clear. The item itself is always printed in the report.
     */
    public function showsItemNineNote(int|float $suicideScore): bool
    {
        return $suicideScore > 0
            && ($this === self::None || $this === self::Minimal);
    }
}
