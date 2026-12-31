<?php

/**
 * Builds the URL the patient report shows a document image from.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

use OpenEMR\Common\Http\QueryString;

final class ReportImageUrl
{
    /**
     * Build the retrieve URL for a document of the patient whose report it is.
     *
     * The document opens only with its patient's ID. The result is unescaped, so the caller escapes
     * the whole value once when it writes it into an attribute.
     *
     * @param mixed $patientId the report's patient ID; one that is not a number is left empty
     */
    public static function original(string $webRoot, mixed $patientId, string $documentId): string
    {
        return self::retrieve($webRoot, $patientId, $documentId)
            . '&original_file=true&disable_exit=false&show_original=true';
    }

    /**
     * Build the same URL for a file the server converts to an image first.
     *
     * @param mixed $patientId the report's patient ID; one that is not a number is left empty
     */
    public static function converted(string $webRoot, mixed $patientId, string $documentId): string
    {
        return self::retrieve($webRoot, $patientId, $documentId) . '&original_file=false';
    }

    private static function retrieve(string $webRoot, mixed $patientId, string $documentId): string
    {
        // The bare "document" and "retrieve" keys select the controller action, so they have no value.
        return $webRoot . '/controller.php?document&retrieve&' . QueryString::build([
            'patient_id' => is_numeric($patientId) ? (string) $patientId : '',
            'document_id' => $documentId,
            'as_file' => 'false',
        ]);
    }
}
