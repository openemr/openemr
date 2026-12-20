<?php

/**
 * Writes phiMail notes through library/pnotes.inc.php addPnote(), since no note service exists.
 *
 * @package   OpenEMR
 * @author    EMR Direct <https://www.emrdirect.com/>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2013, 2021 EMR Direct <https://www.emrdirect.com/>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Common\DirectMessaging;

use OpenEMR\Services\GpRelationService;

final readonly class LegacyPhiMailNoteWriter implements PhiMailNoteWriter
{
    private const AUTHOR = 'phimail-service';
    private const TITLE = 'Unassigned';
    private const STATUS = 'New';
    // gprelations type codes
    private const RELATION_DOCUMENT = 1;
    private const RELATION_NOTE = 6;

    public function addNote(int $patientId, string $text, string $assignedTo): int
    {
        return addPnote($patientId, $text, 0, 1, self::TITLE, $assignedTo, '', self::STATUS, self::AUTHOR);
    }

    public function linkDocument(int $documentId, int $noteId): void
    {
        GpRelationService::setGpRelation(self::RELATION_DOCUMENT, $documentId, self::RELATION_NOTE, $noteId);
    }
}
