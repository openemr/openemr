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
     * A document uploaded before its patient is known belongs to patient 0. So does a C-CDA waiting
     * to be imported, which keeps its validation report in the column the settings are saved in, so
     * without a patient the document has to be a DICOM one. A document that does not exist has no
     * patient ID at all.
     */
    public static function canHaveSettings(mixed $documentId, mixed $patientId, mixed $mimeType): bool
    {
        if (!is_numeric($documentId) || !is_numeric($patientId)) {
            return false;
        }
        $patientId = (int) $patientId;
        return $patientId > 0 || ($patientId === 0 && in_array($mimeType, self::MIME_TYPES, true));
    }
}
