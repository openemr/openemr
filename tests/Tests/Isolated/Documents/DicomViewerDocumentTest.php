<?php

/**
 * Isolated tests for which documents can have saved DICOM viewer settings.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Documents\DicomViewerDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class DicomViewerDocumentTest extends TestCase
{
    /**
     * @return array<string, array{mixed, mixed, mixed, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function documents(): array
    {
        return [
            'a patient' => ['34', '12', 'application/dicom', true],
            'a patient, another type' => ['34', '12', 'application/octet-stream', true],
            'patient 0, DICOM' => ['34', '0', 'application/dicom', true],
            'patient 0, a zip of DICOM images' => ['34', '0', 'application/dicom+zip', true],
            'patient 0, IDs as integers' => [34, 0, 'application/dicom', true],
            'patient 0, a C-CDA' => ['34', '0', 'text/xml', false],
            'patient 0, no type' => ['34', '0', null, false],
            'a negative patient ID' => ['34', '-1', 'application/dicom', false],
            'no patient ID' => ['34', null, 'application/dicom', false],
            'an empty patient ID' => ['34', '', 'application/dicom', false],
            'a patient ID that is not a number' => ['34', 'x', 'application/dicom', false],
            'no document ID' => [null, '12', 'application/dicom', false],
        ];
    }

    #[DataProvider('documents')]
    public function testCanHaveSettings(mixed $documentId, mixed $patientId, mixed $mimeType, bool $expected): void
    {
        $this->assertSame($expected, DicomViewerDocument::canHaveSettings($documentId, $patientId, $mimeType));
    }
}
