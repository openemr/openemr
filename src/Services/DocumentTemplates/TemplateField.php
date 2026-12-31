<?php

/**
 * Formats a field and its optional group label for a document template.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jasper Chen <jasperchen925@gmail.com>
 * @copyright Copyright (c) 2026 Jasper Chen <jasperchen925@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\DocumentTemplates;

use UConverter;

final readonly class TemplateField
{
    public static function format(string $extension, string|int|float|bool|null $value, ?string $label = ''): string
    {
        $text = (string) $value;
        $prefix = $label === '' ? '' : $label . ': ';

        return match ($extension) {
            'rtf' => self::rtf($prefix . $text),
            'odt', 'ott', 'ods' => self::openDocument($prefix . $text),
            default => $prefix . str_replace(['&', '<', '>'], ['[and]', '[less]', '[greater]'], $text),
        };
    }

    private static function openDocument(string $text): string
    {
        $xml = htmlspecialchars($text, ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE | ENT_DISALLOWED, 'UTF-8');
        return str_replace(["\r\n", "\n", "\r"], '<text:line-break />', $xml);
    }

    private static function rtf(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        // RTF uses one signed 16-bit number per UTF-16 code unit, including each half of a surrogate pair.
        $bytes = UConverter::transcode($text, 'UTF-16BE', 'UTF-8');
        $result = '';
        $inUnicode = false;
        for ($i = 0, $length = strlen($bytes); $i < $length; $i += 2) {
            $unit = (ord($bytes[$i]) << 8) | ord($bytes[$i + 1]);
            if (($unit < 32 && $unit !== 9 && $unit !== 10) || $unit >= 0xFFFE) {
                $unit = 0xFFFD;
            }
            if ($unit >= 127) {
                if (!$inUnicode) {
                    $result .= '{\uc1';
                    $inUnicode = true;
                }
                $result .= sprintf('\u%d?', $unit >= 32768 ? $unit - 65536 : $unit);
                continue;
            }

            if ($inUnicode) {
                $result .= '}';
                $inUnicode = false;
            }
            $result .= match (true) {
                $unit === ord("\n") => '\line ',
                $unit === ord("\t") => '\tab ',
                $unit === ord('\\'), $unit === ord('{'), $unit === ord('}') => '\\' . chr($unit),
                default => chr($unit),
            };
        }

        return $inUnicode ? $result . '}' : $result;
    }
}
