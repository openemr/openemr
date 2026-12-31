<?php

/**
 * Tells the patient report what kind of file a document really is.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

/**
 * The report picks how to print a document by its extension, but a document's
 * name is whatever staff typed and often has no extension. A PDF printed as an
 * unknown type is converted to one tall image, which a long PDF is too big for.
 */
final class ReportDocumentExtension
{
    private const EXTENSION_BY_TYPE = [
        'application/pdf' => '.pdf',
        'image/png' => '.png',
        'image/jpeg' => '.jpeg',
        'image/gif' => '.gif',
        'image/tiff' => '.tiff',
        'image/webp' => '.webp',
        'image/bmp' => '.bmp',
    ];

    /**
     * @param string $nameExtension the extension taken from the document's name, kept when nothing better is known
     * @param mixed $storedType the MIME type recorded at upload, used only without content
     * @param mixed $content the document's bytes; anything but a non-empty string counts as not read
     */
    public static function resolve(string $nameExtension, mixed $storedType, mixed $content): string
    {
        if (!is_string($content) || $content === '') {
            return $storedType === 'application/pdf' ? '.pdf' : $nameExtension;
        }

        $type = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content);

        return is_string($type) ? self::EXTENSION_BY_TYPE[$type] ?? $nameExtension : $nameExtension;
    }
}
