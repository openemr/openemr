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
    /**
     * The mbstring encoding for an MSH-18 character set, or null when it declares none.
     *
     * Only the first repetition counts: it is the message's default character set. ASCII maps
     * to null, since labs that declare ASCII still send other bytes.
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
        if ($declared === 'UNICODE UTF-8') {
            return 'UTF-8';
        }
        $part = str_starts_with($declared, '8859/') ? substr($declared, 5) : '';
        $encoding = 'ISO-8859-' . $part;
        if (ctype_digit($part) && in_array($encoding, mb_list_encodings(), true)) {
            return $encoding;
        }
        throw new UnsupportedCharsetException('MSH-18 names a character set that cannot be read');
    }

    /**
     * The fields as UTF-8, each read in the given encoding.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    public static function fieldsToUtf8(array $fields, ?string $encoding): array
    {
        return array_map(
            static fn(string $field): string => self::toUtf8($field, $encoding),
            $fields,
        );
    }

    /**
     * The text as UTF-8, read in the given encoding.
     *
     * Valid UTF-8 is kept as it is whatever the encoding, since labs often declare a single-byte
     * character set and send UTF-8. Other bytes are read in the given single-byte encoding, or as
     * ISO-8859-1 when there is none.
     */
    public static function toUtf8(string $text, ?string $encoding): string
    {
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        return self::convert($text, $encoding === null || $encoding === 'UTF-8' ? 'ISO-8859-1' : $encoding);
    }

    /**
     * The only call to mb_convert_encoding(), which signals failure with false.
     *
     * @throws \UnexpectedValueException when mbstring cannot convert the text
     */
    private static function convert(string $text, string $from): string
    {
        $converted = mb_convert_encoding($text, 'UTF-8', $from);
        if ($converted === false) {
            throw new \UnexpectedValueException('mbstring could not convert the text to UTF-8');
        }
        return $converted;
    }
}
