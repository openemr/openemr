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
     * Build the document's retrieve URL from the web root and its ids.
     *
     * It leaves the result unescaped. The template escapes the whole value
     * once, with safe_href, when it writes it into an attribute.
     */
    public static function retrieve(string $webRoot, string $patientId, string $documentId, string $type): string
    {
        return $webRoot . '/controller.php?' . QueryString::build([
            'controller' => 'document',
            'action' => 'retrieve',
            'patient_id' => $patientId,
            'document_id' => $documentId,
            'as_file' => 'false',
            'type' => $type,
        ]);
    }
}
