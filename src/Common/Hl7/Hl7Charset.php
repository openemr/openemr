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
     * The mbstring encoding for an MSH-18 character set, or null when it declares none this maps.
     *
     * Only the first repetition counts: it is the message's default character set. ASCII and an
     * empty MSH-18 map to null, since labs that declare ASCII still send other bytes.
     */
    public static function fromMsh18(string $msh18, string $repetitionDelimiter): ?string
    {
        $declared = $repetitionDelimiter === '' ? $msh18 : explode($repetitionDelimiter, $msh18)[0];
        $declared = strtoupper(trim($declared));
        if ($declared === 'UNICODE UTF-8') {
            return 'UTF-8';
        }
        $part = str_starts_with($declared, '8859/') ? substr($declared, 5) : '';
        if (!ctype_digit($part)) {
            return null;
        }
        $encoding = 'ISO-8859-' . $part;
        return in_array($encoding, mb_list_encodings(), true) ? $encoding : null;
    }

    /**
     * The string fields as UTF-8, read in the given encoding; other fields pass through.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>
     */
    public static function fieldsToUtf8(array $fields, ?string $encoding): array
    {
        return array_map(
            static fn(mixed $field): mixed => is_string($field) ? self::toUtf8($field, $encoding) : $field,
            $fields,
        );
    }

    /**
     * The text as UTF-8, read in the given encoding.
     *
     * With no encoding, or UTF-8 that the bytes break, valid UTF-8 is kept as it is and anything
     * else is read as ISO-8859-1. That maps each byte to its own character, so no two strings read
     * that way come out the same.
     */
    public static function toUtf8(string $text, ?string $encoding): string
    {
        if ($encoding !== null && $encoding !== 'UTF-8') {
            return self::convert($text, $encoding);
        }
        if (mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }
        return self::convert($text, 'ISO-8859-1');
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
