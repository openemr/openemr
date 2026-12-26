<?php

/**
 * Decide whether a layout field value fails the rule saved on it.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Simon Quigley <squigley@altispeed.com>
 * @copyright Copyright (c) 2026 Simon Quigley <squigley@altispeed.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Forms;

use Composer\Pcre\PcreException;
use Composer\Pcre\Preg;

final class LayoutFieldConstraint
{
    /**
     * One address shape for the browser and the server.
     * A consecutive dot is not an address, and a trailing newline is not the end of it.
     * The server uses Unicode whitespace, matching the browser.
     */
    private const EMAIL_BODY = '^(?:[^\\s@.]+(?:\\.[^\\s@.]+)*)@(?:[^\\s@.]+\\.)+[^\\s@.]+$';

    /**
     * The names rule was stored with a class that includes the characters
     * between Z and a. Repair that class wherever the rule is read.
     */
    public static function repairPattern(string $pattern): string
    {
        // The shipped names rule uses a class that includes the characters
        // between Z and a, and a separator class PCRE will not compile.
        if ($pattern === "[a-zA-z]+([ '-\\s][a-zA-Z]+)*") {
            return "[A-Za-z]+(?:[ '-][A-Za-z]+)*";
        }

        return $pattern;
    }

    /**
     * The stored rule is a whole-value pattern. validate.js treats it that
     * way. A raw PCRE match does not, unless the pattern is anchored.
     */
    public static function anchored(string $pattern): string
    {
        // Group the whole pattern. A trailing escaped dollar is not an
        // anchor, and an alternation has to be bound on both sides.
        return '^(?:' . self::repairPattern($pattern) . ')$';
    }

    /**
     * @param array<string, mixed> $rule
     */
    public static function rejects(string $value, array $rule): ?string
    {
        if (trim($value) === '') {
            return null;
        }

        if (self::enabled($rule['email'] ?? null) && !self::isEmail($value)) {
            return 'email';
        }

        if (self::enabled($rule['url'] ?? null) && !self::isUrl($value)) {
            return 'url';
        }

        $format = $rule['format'] ?? null;
        if (is_array($format)) {
            $pattern = $format['pattern'] ?? null;
            if (is_string($pattern) && $pattern !== '') {
                $pattern = self::anchored($pattern);
                if (!self::matches($pattern, $value)) {
                    return 'pattern';
                }
            }
        }

        $number = $rule['numericality'] ?? null;
        if (self::enabled($number)) {
            if (!is_array($number)) {
                $number = [];
            }
            if (($number['onlyInteger'] ?? false) === true) {
                if (Preg::isMatch('/\A-?\d+\z/', $value) !== true) {
                    return 'integer';
                }
            } elseif (Preg::isMatch('/\A[+-]?(?:\d+\.?\d*|\.\d+)\z/', $value) !== true) {
                return 'integer';
            }
            $numeric = (float) $value;
            $min = $number['greaterThanOrEqualTo'] ?? null;
            $max = $number['lessThanOrEqualTo'] ?? null;
            if ((is_int($min) || is_float($min)) && $numeric < $min) {
                return 'range';
            }
            if ((is_int($max) || is_float($max)) && $numeric > $max) {
                return 'range';
            }
        }

        if (self::enabled($rule['pastDate'] ?? null)) {
            $day = self::calendarDay($value);
            if ($day === null) {
                return 'past';
            }
            $limit = self::yearOnly($rule['pastDate']) ? date('Y') . '-01-01' : date('Y-m-d');
            if ($day >= $limit) {
                return 'past';
            }
        }

        if (self::enabled($rule['futureDate'] ?? null)) {
            $day = self::calendarDay($value);
            if ($day === null) {
                return 'future';
            }
            $limit = self::yearOnly($rule['futureDate']) ? date('Y') . '-12-31' : date('Y-m-d');
            if ($day <= $limit) {
                return 'future';
            }
        }

        if (self::enabled($rule['date'] ?? null) && self::calendarDay($value, !self::dateOnly($rule['date'])) === null) {
            return 'date';
        }

        if (self::enabled($rule['luhn'] ?? null) && !self::luhn($value)) {
            return 'luhn';
        }

        return null;
    }

    /**
     * JavaScript that runs inside the encounter form's validate().
     * An empty value is left to the required-field check.
     *
     * @param array<string, mixed> $constraints
     */
    public static function javascript(array $constraints, string $message): string
    {
        $needsLuhn = false;
        $lines = [];
        foreach ($constraints as $field => $rule) {
            if (!is_string($field) || !is_array($rule)) {
                continue;
            }
            if (self::enabled($rule['luhn'] ?? null)) {
                $needsLuhn = true;
            }
            $check = self::javascriptCheck($field, $rule, $message);
            if ($check !== '') {
                $lines[] = $check;
            }
        }

        $script = implode("\n", $lines);
        if ($needsLuhn) {
            $script = self::luhnFunction() . "\n" . $script;
        }

        return $script;
    }

    /**
     * @param array<string, mixed> $rule
     */
    private static function javascriptCheck(string $field, array $rule, string $message): string
    {
        $name = json_encode($field, JSON_THROW_ON_ERROR);
        $alert = json_encode($message, JSON_THROW_ON_ERROR);
        $tests = [];

        if (self::enabled($rule['email'] ?? null)) {
            $tests[] = 'if (!/' . self::EMAIL_BODY . '/.test(v)) { bad = true; }';
        }
        if (self::enabled($rule['url'] ?? null)) {
            $tests[] = 'if (!/^https?:\\/\\/\\S+$/.test(v)) { bad = true; }';
        }

        $format = $rule['format'] ?? null;
        if (is_array($format) && is_string($format['pattern'] ?? null) && $format['pattern'] !== '') {
            $pattern = json_encode(self::anchored($format['pattern']), JSON_THROW_ON_ERROR);
            $tests[] = 'try { if (!(new RegExp(' . $pattern . ')).test(v)) { bad = true; } } catch (e) { bad = true; }';
        }

        $number = $rule['numericality'] ?? null;
        if (self::enabled($number)) {
            if (!is_array($number)) {
                $number = [];
            }
            if (($number['onlyInteger'] ?? false) === true) {
                $tests[] = 'if (!/^-?\\d+$/.test(v)) { bad = true; }';
            } else {
                $tests[] = 'if (!/^[+-]?(?:\\d+\\.?\\d*|\\.\\d+)$/.test(v)) { bad = true; }';
            }
            $min = $number['greaterThanOrEqualTo'] ?? null;
            $max = $number['lessThanOrEqualTo'] ?? null;
            if (is_int($min) || is_float($min)) {
                $tests[] = 'if (Number(v) < ' . json_encode($min) . ') { bad = true; }';
            }
            if (is_int($max) || is_float($max)) {
                $tests[] = 'if (Number(v) > ' . json_encode($max) . ') { bad = true; }';
            }
        }

        $allowTime = !self::dateOnly($rule['date'] ?? null);
        if (self::enabled($rule['pastDate'] ?? null)) {
            $tests[] = self::dateScript('past', self::yearOnly($rule['pastDate']), $allowTime);
        }
        if (self::enabled($rule['futureDate'] ?? null)) {
            $tests[] = self::dateScript('future', self::yearOnly($rule['futureDate']), $allowTime);
        }
        if (
            self::enabled($rule['date'] ?? null)
            && !self::enabled($rule['pastDate'] ?? null)
            && !self::enabled($rule['futureDate'] ?? null)
        ) {
            $tests[] = self::dateScript('any', false, !self::dateOnly($rule['date']));
        }
        if (self::enabled($rule['luhn'] ?? null)) {
            $tests[] = 'if (!lbfLuhn(v)) { bad = true; }';
        }

        if ($tests === []) {
            return '';
        }

        $body = implode("\n    ", $tests);

        return <<<JS
if (f[{$name}] && !f[{$name}].disabled && trimlen(String(f[{$name}].value)) > 0) {
    var v = String(f[{$name}].value);
    var bad = false;
    {$body}
    if (bad) {
        if (f[{$name}].focus) f[{$name}].focus();
        alert({$alert});
        return false;
    }
}
JS;
    }



    private static function matches(string $pattern, string $value): bool
    {
        foreach (["\x1f", "\x1e", "\x1d", '~'] as $delimiter) {
            if (str_contains($pattern, $delimiter)) {
                continue;
            }
            try {
                return Preg::match($delimiter . $pattern . $delimiter . 'D', $value) === 1;
            } catch (PcreException) {
                return false;
            }
        }

        return false;
    }

    private static function enabled(mixed $rule): bool
    {
        return $rule === true || is_array($rule);
    }

    private static function yearOnly(mixed $rule): bool
    {
        return is_array($rule) && ($rule['onlyYear'] ?? false) === true;
    }

    private static function dateOnly(mixed $rule): bool
    {
        return is_array($rule) && ($rule['dateOnly'] ?? false) === true;
    }

    /**
     * ISO date, or a month-first numeric date, with an optional time.
     * Null when it is not a calendar day. Trailing text does not count.
     */
    private static function calendarDay(string $value, bool $allowTime = true): ?string
    {
        $value = trim($value);
        $time = $allowTime ? '(?:[ T](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?)?' : '';
        if (\Composer\Pcre\Preg::match('/\A(\d{4})-(\d{2})-(\d{2})' . $time . '\z/', $value, $match) === 1) {
            return checkdate((int) $match[2], (int) $match[3], (int) $match[1])
                ? $match[1] . '-' . $match[2] . '-' . $match[3]
                : null;
        }
        if (\Composer\Pcre\Preg::match('/\A(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4})' . $time . '\z/', $value, $match) !== 1) {
            return null;
        }
        $month = (int) $match[1];
        $day = (int) $match[2];
        $year = (int) $match[3];
        if (!checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    private static function dateScript(string $direction, bool $yearOnly, bool $allowTime = true): string
    {
        $time = $allowTime ? '(?:[ T](?:[01]\\d|2[0-3]):[0-5]\\d(?::[0-5]\\d)?)?' : '';
        $compare = match ($direction) {
            'past' => $yearOnly ? 'day.slice(0, 4) >= today.slice(0, 4)' : 'day >= today',
            'future' => $yearOnly ? 'day.slice(0, 4) <= today.slice(0, 4)' : 'day <= today',
            default => '',
        };
        $verdict = $compare === ''
            ? ''
            : "else {\n  var now = new Date();\n  var today = now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);\n  if ({$compare}) { bad = true; }\n}";

        return <<<JS
var text = String(v).trim();
var iso = text.match(/^(\d{4})-(\d{2})-(\d{2}){$time}$/);
var us = text.match(/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{4}){$time}$/);
var year = 0, month = 0, dayn = 0, real = false, day = '';
if (iso) { year = +iso[1]; month = +iso[2]; dayn = +iso[3]; }
else if (us) { year = +us[3]; month = +us[1]; dayn = +us[2]; }
if (year > 0) {
  var probe = new Date(0);
  probe.setUTCFullYear(year, month - 1, dayn);
  real = probe.getUTCFullYear() === year && probe.getUTCMonth() === month - 1 && probe.getUTCDate() === dayn;
  if (real) {
    day = ('0000' + year).slice(-4) + '-' + ('0' + month).slice(-2) + '-' + ('0' + dayn).slice(-2);
  }
}
if (!real) { bad = true; }
{$verdict}
JS;
    }

    private static function luhnFunction(): string
    {
        return <<<'JS'
function lbfLuhn(value) {
    if (!/^[\d\s-]+$/.test(String(value))) return false;
    var digits = String(value).replace(/\D/g, '');
    if (!digits) return false;
    var sum = 0;
    var alt = false;
    for (var i = digits.length - 1; i >= 0; i--) {
        var n = parseInt(digits.charAt(i), 10);
        if (alt) {
            n *= 2;
            if (n > 9) n -= 9;
        }
        sum += n;
        alt = !alt;
    }
    return sum % 10 === 0;
}
JS;
    }

    private static function isUrl(string $value): bool
    {
        try {
            return Preg::isMatch('/(*UCP)\Ahttps?:\/\/\S+\z/u', $value) === true;
        } catch (PcreException) {
            return false;
        }
    }

    private static function isEmail(string $value): bool
    {
        try {
            return Preg::isMatch('/(*UCP)' . self::EMAIL_BODY . '/uD', $value) === true;
        } catch (PcreException) {
            return false;
        }
    }

    private static function isDate(string $value): bool
    {
        return Preg::isMatch('/^\d{4}-\d{2}-\d{2}/', $value);
    }

    private static function luhn(string $value): bool
    {
        try {
            if (Preg::isMatch('/(*UCP)\A[\d\s-]+\z/u', $value) !== true) {
                return false;
            }
            $digits = Preg::replace('/(*UCP)\D/u', '', $value) ?? '';
        } catch (PcreException) {
            return false;
        }
        if ($digits === '' || !ctype_digit($digits)) {
            return false;
        }

        $sum = 0;
        $alt = false;
        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $n = (int) $digits[$i];
            if ($alt) {
                $n *= 2;
                if ($n > 9) {
                    $n -= 9;
                }
            }
            $sum += $n;
            $alt = !$alt;
        }

        return $sum % 10 === 0;
    }
}
