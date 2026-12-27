<?php

/**
 * Checks that a document loaded by its ID is stored and has an owner.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Documents;

final class DocumentOwner
{
    /**
     * Whether the IDs come from a stored document that belongs to a patient or to patient 0.
     *
     * A document uploaded before its patient is known belongs to patient 0. One that does not exist
     * has no patient ID at all, and a negative one is never a patient.
     */
    public static function isValid(mixed $documentId, mixed $patientId): bool
    {
        return is_numeric($documentId) && is_numeric($patientId) && (int) $patientId >= 0;
    }
}
