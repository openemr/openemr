<?php

/**
 * Isolated tests for the patient report image URL.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Documents;

use OpenEMR\Documents\ReportImageUrl;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('isolated')]
final class ReportImageUrlTest extends TestCase
{
    public function testOriginalCarriesThePatientId(): void
    {
        $this->assertSame(
            '/openemr/controller.php?controller=document&action=retrieve&patient_id=12&document_id=34&as_file=false'
                . '&original_file=true&disable_exit=false&show_original=true',
            ReportImageUrl::original('/openemr', 12, '34'),
        );
    }

    public function testConvertedCarriesThePatientId(): void
    {
        $this->assertSame(
            '/controller.php?controller=document&action=retrieve&patient_id=12&document_id=34&as_file=false&original_file=false',
            ReportImageUrl::converted('', '12', '34'),
        );
    }

    public function testLeavesOutAPatientIdThatIsNotANumber(): void
    {
        foreach ([null, '', '1&2', ['12']] as $patientId) {
            $this->assertStringContainsString('&patient_id=&', ReportImageUrl::converted('', $patientId, '34'));
        }
    }

    public function testUrlEncodesTheDocumentId(): void
    {
        $this->assertStringContainsString('&document_id=3%264&', ReportImageUrl::original('', 12, '3&4'));
    }
}
