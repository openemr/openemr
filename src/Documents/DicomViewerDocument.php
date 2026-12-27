<?php

/**
 * Decides which documents can have saved DICOM viewer settings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

final class DicomViewerDocument
{
    /** The types the document page opens in the DICOM viewer. */
    private const MIME_TYPES = ['application/dicom', 'application/dicom+zip'];

    /**
     * Whether a stored document's DICOM viewer settings can be read and saved.
     *
     * A document uploaded before its patient is known belongs to patient 0. So does a C-CDA imported
     * for review, which keeps its validation report in the column the settings are saved in, so
     * without a patient the document has to be a DICOM one that was not imported. The type alone is
     * not enough: a C-CDA with the DICOM marker in a comment is stored as a DICOM image. A document
     * that does not exist has no patient ID at all.
     *
     * @param mixed $imported the document's import status: 1 once it is imported, 0 or null before
     */
    public static function canHaveSettings(mixed $documentId, mixed $patientId, mixed $mimeType, mixed $imported): bool
    {
        if (!is_numeric($documentId) || !is_numeric($patientId)) {
            return false;
        }
        $patientId = (int) $patientId;
        if ($patientId !== 0) {
            return $patientId > 0;
        }
        return in_array($mimeType, self::MIME_TYPES, true) && in_array($imported, [null, 0, '0'], true);
    }
}
