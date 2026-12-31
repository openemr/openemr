<?php

/**
 * Builds the document URL the DICOM viewer fetches its image from.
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

final class DicomViewerUrl
{
    /**
     * Append the retrieve query to the controller URL the viewer was given.
     *
     * It leaves the result unescaped. The template escapes the whole value
     * once, with safe_href, when it writes it into an attribute.
     */
    public static function retrieve(string $webPath, string $patientId, string $documentId, string $type): string
    {
        // The bare "retrieve" key selects the controller action, so it has no value.
        return $webPath . '&retrieve&' . QueryString::build([
            'patient_id' => $patientId,
            'document_id' => $documentId,
            'as_file' => 'false',
            'type' => $type,
        ]);
    }
}
