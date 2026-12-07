<?php

/**
 * Text from an HL7 v2 message as UTF-8, read in the character set its MSH-18 declares.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\Hl7;

final class Hl7Charset
{
    private const UTF8_NAMES = ['UNICODE UTF-8', 'UTF-8', 'UTF8'];
    private const ISO_8859_PREFIXES = ['8859/', 'ISO-8859-', 'ISO8859-'];

    /**
     * The mbstring encoding for an MSH-18 character set, or null when it declares none.
     *
     * Only the first repetition counts: it is the message's default character set. ASCII maps
     * to null, since labs that declare ASCII still send other bytes. Common spellings such as
     * UTF8 and ISO-8859-1 are accepted alongside the table 0211 names. A declared 8859/1 is
     * read as Windows-1252, as browsers do, so the curly quotes and dashes labs paste in survive.
     *
     * @throws UnsupportedCharsetException when MSH-18 names a character set this cannot read
     */
    public static function fromMsh18(string $msh18, string $repetitionDelimiter): ?string
    {
        $declared = $repetitionDelimiter === '' ? $msh18 : explode($repetitionDelimiter, $msh18)[0];
        $declared = strtoupper(trim($declared));
        if ($declared === '' || $declared === 'ASCII') {
            return null;
        }
        if (in_array($declared, self::UTF8_NAMES, true)) {
            return 'UTF-8';
        }
        foreach (self::ISO_8859_PREFIXES as $prefix) {
            if (!str_starts_with($declared, $prefix)) {
                continue;
            }
            $part = substr($declared, strlen($prefix));
            if ($part === '1') {
                return 'Windows-1252';
            }
            $encoding = 'ISO-8859-' . $part;
            if (ctype_digit($part) && in_array($encoding, mb_list_encodings(), true)) {
                return $encoding;
            }
        }
        throw new UnsupportedCharsetException('MSH-18 names a character set that cannot be read');
    }

    /**
     * The encoding to read every field of a message in, decided once for the whole message.
     *
     * A message that is valid UTF-8 as a whole is kept as it is, whatever it declares, since labs
     * often declare a single-byte character set and send UTF-8. Deciding per field instead would
     * misread single-byte text whose bytes happen to form UTF-8, such as all-caps Cyrillic in
     * 8859/5. Otherwise the message is read in its declared encoding, or as Windows-1252 when it
     * declares none.
     *
     * @param list<string> $segments the segments of a file, split on the segment separator
     * @param int $mshIndex where the message's MSH segment is; the message runs to the next MSH
     */
    public static function forMessage(array $segments, int $mshIndex, ?string $declared): string
    {
        $message = [];
        $count = count($segments);
        for ($i = $mshIndex; $i < $count; $i++) {
            if ($i > $mshIndex && str_starts_with($segments[$i], 'MSH')) {
                break;
            }
            $message[] = $segments[$i];
        }
        if (mb_check_encoding(implode('', $message), 'UTF-8')) {
            return 'UTF-8';
        }
        return $declared ?? 'Windows-1252';
    }

    /**
     * The fields as UTF-8, each read in the given encoding.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    public static function fieldsToUtf8(array $fields, string $encoding): array
    {
        return array_map(
            static fn(string $field): string => self::toUtf8($field, $encoding),
            $fields,
        );
    }

    /**
     * The text as UTF-8, read in the given encoding.
     *
     * Text read as UTF-8 keeps every valid character, and each byte that breaks it becomes a
     * question mark, so a field cut in the middle of a character loses only that character.
     *
     * @throws \UnexpectedValueException when mbstring cannot convert the text
     */
    public static function toUtf8(string $text, string $encoding): string
    {
        if ($encoding === 'UTF-8') {
            return mb_scrub($text, 'UTF-8');
        }
        $converted = mb_convert_encoding($text, 'UTF-8', $encoding);
        if ($converted === false) {
            throw new \UnexpectedValueException('mbstring could not convert the text to UTF-8');
        }
        return $converted;
    }
}
