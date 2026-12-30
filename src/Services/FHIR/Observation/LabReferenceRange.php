<?php

/**
 * A lab result's reference range as FHIR can state it.
 *
 * Laboratories send the range as text. FHIR's low and high are both inclusive and can't carry a
 * comparator, so they are set only when they say exactly what the laboratory said. Any other range,
 * such as ">60", keeps the laboratory's own words.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\FHIR\Observation;

use Composer\Pcre\Preg;

final readonly class LabReferenceRange
{
    // Not \d: with /u it also matches digits of other scripts, which a float cast reads as 0.
    private const NUMBER = '[+-]?(?:[0-9]+(?:\.[0-9]*)?|\.[0-9]+)(?:[eE][+-]?[0-9]+)?';

    private function __construct(
        public ?float $low = null,
        public ?float $high = null,
        public ?string $text = null,
    ) {
    }

    /**
     * Reads the range a laboratory sent.
     *
     * @return self|null null when there is no range, or only a number that doesn't say which bound it is
     */
    public static function fromText(string $range): ?self
    {
        // With /u, \s covers the non-breaking spaces that trim() leaves.
        $range = Preg::replace('/^\s+|\s+$/u', '', $range);
        if ($range === '' || Preg::isMatch('/^' . self::NUMBER . '$/', $range)) {
            return null;
        }
        if (Preg::isMatchStrictGroups('/^(' . self::NUMBER . ')\s*[-–]\s*(' . self::NUMBER . ')$/u', $range, $bounds)) {
            $low = (float) $bounds[1];
            $high = (float) $bounds[2];
            // Bounds the wrong way round are a mistake to show, not to correct. One too large for a float is INF.
            return $low <= $high && is_finite($low) && is_finite($high) ? new self(low: $low, high: $high) : new self(text: $range);
        }
        if (Preg::isMatchStrictGroups('/^(>=|≥|<=|≤)\s*(' . self::NUMBER . ')$/u', $range, $bound)) {
            $value = (float) $bound[2];
            if (!is_finite($value)) {
                return new self(text: $range);
            }
            return in_array($bound[1], ['>=', '≥'], true) ? new self(low: $value) : new self(high: $value);
        }

        return new self(text: $range);
    }
}
