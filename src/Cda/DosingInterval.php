<?php

/**
 * Maps OpenEMR's drug interval list to the repeat period a C-CDA carries.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Cda;

/**
 * Dosing intervals that repeat on a fixed schedule.
 *
 * The backing values are the codes on the drug_interval list. Intervals with no
 * fixed schedule (as needed, immediately, before or after meals) have no case,
 * because no period describes them truthfully. "Every hour" (Q1H) has no case
 * either: the converter handles it, since users enter "every 24 h" as a dosage
 * of 24 with that interval.
 *
 * @see https://terminology.hl7.org/CodeSystem-v3-GTSAbbreviation.html
 */
enum DosingInterval: string
{
    case Morning = 'AM';
    case Evening = 'PM';
    case Bedtime = 'HS';
    case Daily = 'QD';
    case TwiceDaily = 'BID';
    case ThreeTimesDaily = 'TID';
    case FourTimesDaily = 'QID';
    case EveryThreeHours = 'Q3H';
    case EveryFourHours = 'Q4H';
    case EveryFiveHours = 'Q5H';
    case EverySixHours = 'Q6H';
    case EveryEightHours = 'Q8H';
    case Weekly = 'WK';
    case Monthly = 'MO';

    /**
     * Find the interval by its list code, or by its English list title when the
     * list entry has no code. An unknown code matches nothing, because its title
     * may not mean the same thing.
     */
    public static function fromListOption(string $code, string $title): ?self
    {
        if ($code !== '') {
            return self::tryFrom(strtoupper($code));
        }

        return match (strtolower($title)) {
            'a.m.' => self::Morning,
            'p.m.' => self::Evening,
            'h.s.' => self::Bedtime,
            'daily', 'q.d.' => self::Daily,
            'b.i.d.' => self::TwiceDaily,
            't.i.d.' => self::ThreeTimesDaily,
            'q.i.d.' => self::FourTimesDaily,
            'q.3h' => self::EveryThreeHours,
            'q.4h' => self::EveryFourHours,
            'q.5h' => self::EveryFiveHours,
            'q.6h' => self::EverySixHours,
            'q.8h' => self::EveryEightHours,
            'weekly' => self::Weekly,
            'monthly' => self::Monthly,
            // The list is user-editable, so an unknown title is expected input.
            default => null,
        };
    }

    /** How many of periodUnit() pass between doses. */
    public function periodValue(): int
    {
        return match ($this) {
            self::Morning, self::Evening, self::Bedtime, self::Daily, self::Weekly, self::Monthly => 1,
            self::EveryThreeHours => 3,
            self::EveryFourHours => 4,
            self::EveryFiveHours => 5,
            self::EverySixHours, self::FourTimesDaily => 6,
            self::EveryEightHours, self::ThreeTimesDaily => 8,
            self::TwiceDaily => 12,
        };
    }

    /** The UCUM unit of the period. */
    public function periodUnit(): string
    {
        return match ($this) {
            self::Morning, self::Evening, self::Bedtime, self::Daily => 'd',
            self::TwiceDaily, self::ThreeTimesDaily, self::FourTimesDaily,
            self::EveryThreeHours, self::EveryFourHours, self::EveryFiveHours,
            self::EverySixHours, self::EveryEightHours => 'h',
            self::Weekly => 'wk',
            self::Monthly => 'mo',
        };
    }

    /**
     * Whether whoever gives the drug chooses the exact times ("three times a
     * day"), as opposed to spacing doses by the clock ("every 8 hours").
     */
    public function isInstitutionSpecified(): bool
    {
        return match ($this) {
            self::EveryThreeHours, self::EveryFourHours, self::EveryFiveHours,
            self::EverySixHours, self::EveryEightHours => false,
            self::Morning, self::Evening, self::Bedtime, self::Daily,
            self::TwiceDaily, self::ThreeTimesDaily, self::FourTimesDaily,
            self::Weekly, self::Monthly => true,
        };
    }
}
