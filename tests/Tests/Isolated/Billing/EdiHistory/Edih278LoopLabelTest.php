<?php

/**
 * Isolated test for the 278 authorization viewer loop-label assignment.
 *
 * Verifies that edih_278_text() correctly advances $loopid from '2000A' to
 * '2010A' when rendering an NM1 segment in HL loop 2000A. This catches the
 * regression where a typo (== instead of =) caused the NM1 row to display
 * the parent loop label '2000A' instead of the child loop label '2010A'.
 *
 * The test also pins blast radius by asserting that HL loops 2000B/C/D
 * still correctly produce their respective child loop labels 2010B/C/D.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EdiHistory;

use PHPUnit\Framework\TestCase;

final class Edih278LoopLabelTest extends TestCase
{
    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../../library/edihistory/edih_segments.php';
    }

    /**
     * Fixture: one ST, one BHT, then HL+NM1 pairs for each of the four
     * standard 278 loops (20=Source, 21=Receiver, 22=Subscriber, 23=Dependent).
     *
     * @return list<string>
     */
    private function buildSegments(): array
    {
        return [
            'ST*278*0001',
            'BHT*0007*13*123*20260101*1200',
            'HL*1**20*1',  // Info Source
            'NM1*X3*1*PAYER*NAME*****46*12345',
            'HL*2*1*21*0', // Info Receiver
            'NM1*PR*1*CLINIC*****46*67890',
            'HL*3*2*22*1', // Subscriber
            'NM1*IL*1*DOE*JOHN*****MI*999',
            'HL*4*3*23*0', // Dependent
            'NM1*QC*1*DOE*JANE*****MI*888',
        ];
    }

    public function testHl2000ANm1ShowsChildLoop2010A(): void
    {
        $html = edih_278_text($this->buildSegments(), '*');
        $this->assertStringContainsString(">2010A<", $html, 'NM1 in loop 2000A must show child label 2010A');
    }

    public function testHl2000ARowStillShowsParentLoop2000A(): void
    {
        $html = edih_278_text($this->buildSegments(), '*');
        $this->assertStringContainsString("title='Info Source'>2000A<", $html, 'HL row must still show parent loop 2000A');
    }

    public function testHl2000BNm1ShowsChildLoop2010B(): void
    {
        $html = edih_278_text($this->buildSegments(), '*');
        $this->assertStringContainsString(">2010B<", $html, 'NM1 in loop 2000B must show child label 2010B');
    }

    public function testHl2000CNm1ShowsChildLoop2010C(): void
    {
        $html = edih_278_text($this->buildSegments(), '*');
        $this->assertStringContainsString(">2010C<", $html, 'NM1 in loop 2000C must show child label 2010C');
    }

    public function testHl2000DNm1ShowsChildLoop2010D(): void
    {
        $html = edih_278_text($this->buildSegments(), '*');
        $this->assertStringContainsString(">2010D<", $html, 'NM1 in loop 2000D must show child label 2010D');
    }
}
