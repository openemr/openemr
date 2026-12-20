<?php

/**
 * Spell out quantities in English words.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Utils;

use Composer\Pcre\Preg;
use NumberFormatter;
use RuntimeException;

final class SpelledNumber
{
    /**
     * Spell out a quantity in capital English words, such as THIRTY for 30.
     *
     * A string quantity such as "1,000" or "2.50" is spelled from its own
     * digits, never through a float, so the words always match the digits
     * printed beside them. Returns an empty string for anything else,
     * including negative numbers and whole parts too large for an int.
     */
    public static function spellOut(int|string $quantity): string
    {
        $formatter = new NumberFormatter('en_US', NumberFormatter::SPELLOUT);
        if (is_int($quantity)) {
            return self::formatWords($formatter, $quantity);
        }
        if (!Preg::isMatchStrictGroups('/^(\d{1,3}(?:,\d{3})+|\d+)((?:\.\d+)?)$/', trim($quantity), $parts)) {
            return '';
        }
        $whole = ltrim(str_replace(',', '', $parts[1]), '0');
        $integer = filter_var($whole === '' ? '0' : $whole, FILTER_VALIDATE_INT);
        if ($integer === false) {
            return '';
        }
        $words = self::formatWords($formatter, $integer);
        if ($parts[2] === '') {
            return $words;
        }
        $digits = [];
        foreach (str_split(substr($parts[2], 1)) as $digit) {
            $value = filter_var($digit, FILTER_VALIDATE_INT);
            if ($value === false) {
                return '';
            }
            $digits[] = self::formatWords($formatter, $value);
        }
        return $words . ' POINT ' . implode(' ', $digits);
    }

    private static function formatWords(NumberFormatter $formatter, int $number): string
    {
        $words = $formatter->format($number);
        if ($words === false) {
            throw new RuntimeException('Failed to spell out a number');
        }
        return strtoupper($words);
    }
}
