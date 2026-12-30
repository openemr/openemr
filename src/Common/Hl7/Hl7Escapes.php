<?php

/**
 * HL7 v2 escape sequences in received text, including hex escapes such as \XC9\.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Hl7;

use Composer\Pcre\Preg;

final class Hl7Escapes
{
    /**
     * One escape sequence, or a run of adjacent hex escapes, since a lab may escape each byte
     * of a UTF-8 character on its own. Matching the other sequences too keeps their backslashes
     * from being read as the start of a hex escape, as in \E\XC9\E\, which is the text \XC9\.
     */
    private const PATTERN = '/(?<hex>(?:\\\\X(?:[0-9A-Fa-f]{2})++\\\\)++)|\\\\(?<name>[EFHNRST]|\.[a-z]++[^\\\\]*+)\\\\/';

    /**
     * The text with each hex escape replaced by its raw bytes.
     *
     * This is only for choosing the character set those bytes are in. Do not split the result:
     * a decoded byte can equal a delimiter.
     */
    public static function hexToBytes(string $text): string
    {
        return self::replace(
            $text,
            static fn(string $bytes, string $escape): string => $bytes,
            static fn(string $name, string $escape): string => $escape,
        );
    }

    /**
     * The text with the non-ASCII characters in its hex escapes as UTF-8, read in the given encoding.
     *
     * ASCII characters stay escaped, because they can equal a delimiter. The result can therefore
     * still be split into components, and decode() reads what is left once it has been.
     *
     * @throws \UnexpectedValueException when mbstring cannot convert the text
     */
    public static function nonAsciiToUtf8(string $text, string $encoding): string
    {
        return self::replace(
            $text,
            static function (string $bytes, string $escape) use ($encoding): string {
                if (mb_check_encoding($bytes, 'ASCII')) {
                    return $escape;
                }
                $converted = '';
                foreach (mb_str_split(Hl7Charset::toUtf8($bytes, $encoding), 1, 'UTF-8') as $character) {
                    $converted .= strlen($character) === 1
                        ? '\\X' . strtoupper(bin2hex($character)) . '\\'
                        : $character;
                }
                return $converted;
            },
            static fn(string $name, string $escape): string => $escape,
        );
    }

    /**
     * The text with its escape sequences decoded. Call this after splitting on delimiters.
     *
     * Hex escapes of non-ASCII bytes are left as they are, since their character set is not known
     * here. nonAsciiToUtf8() handles those. Sequences this does not support are also left alone.
     */
    public static function decode(string $text, string $lineBreak): string
    {
        return self::replace(
            $text,
            static fn(string $bytes, string $escape): string => mb_check_encoding($bytes, 'ASCII') ? $bytes : $escape,
            static fn(string $name, string $escape): string => match ($name) {
                'S' => '^',
                'F' => '|',
                'R' => '~',
                'T' => '&',
                'E' => '\\',
                '.br' => $lineBreak,
                default => $escape,
            },
        );
    }

    /**
     * Replace every escape sequence in one pass, so text that a sequence decodes to is never decoded again.
     *
     * @param \Closure(string, string): string $hex takes the bytes of a run of hex escapes, and the run
     * @param \Closure(string, string): string $named takes the name of any other sequence, and the sequence
     */
    private static function replace(string $text, \Closure $hex, \Closure $named): string
    {
        return Preg::replaceCallback(
            self::PATTERN,
            static function (array $match) use ($hex, $named): string {
                $escape = $match[0];
                if ($match['name'] !== null) {
                    return $named($match['name'], $escape);
                }
                return $hex(pack('H*', str_replace(['\\', 'X'], '', $escape)), $escape);
            },
            $text,
        );
    }
}
