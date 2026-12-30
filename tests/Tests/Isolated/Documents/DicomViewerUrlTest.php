<?php

/**
 * Isolated tests for the DICOM viewer document URL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Documents\DicomViewerUrl;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class DicomViewerUrlTest extends TestCase
{
    public function testAppendsRetrieveQueryToControllerUrl(): void
    {
        $this->assertSame(
            '/openemr/controller.php?controller=document&action=retrieve&patient_id=12&document_id=34&as_file=false&type=.dcm',
            DicomViewerUrl::retrieve('/openemr/controller.php?controller=document', '12', '34', '.dcm'),
        );
    }

    public function testUrlEncodesTheIdsAndType(): void
    {
        $this->assertSame(
            '/controller.php?controller=document&action=retrieve&patient_id=1%262&document_id=a+b&as_file=false&type=%22.zip',
            DicomViewerUrl::retrieve('/controller.php?controller=document', '1&2', 'a b', '".zip'),
        );
    }

    public function testLeavesTheResultUnescapedForTheTemplate(): void
    {
        $this->assertSame(
            '/controller.php?controller=document&x="y"&action=retrieve&patient_id=&document_id=&as_file=false&type=.dcm',
            DicomViewerUrl::retrieve('/controller.php?controller=document&x="y"', '', '', '.dcm'),
        );
    }
}
