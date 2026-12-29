<?php

/**
 * Isolated regression test for the 276 (claim status request) viewer.
 *
 * edih_display_text() renders an HR (276) file through edih_277_text(). When
 * the caller passes error information ($err_info), that value used to be
 * forwarded as the third argument of edih_277_text(), which is the segment
 * position offset ($stpos). The offset is then used as `$idx - $stpos`, and
 * a non-numeric error string throws a TypeError, so the view never opens.
 * It now goes to the $err_seg argument, which marks the rejected segments.
 *
 * The fixture is invented: fake names, fake identifiers, no patient data.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EdiHistory;

use Composer\Pcre\Preg;
use PHPUnit\Framework\TestCase;

// edih_display_text() reports some errors through the global text() helper
// from library/htmlspecialchars.inc.php. Stub it so the isolated test does
// not need the legacy bootstrap, as X12FileIsolatedTest does.
// @codeCoverageIgnoreStart
if (!function_exists('text')) {
    function text(?string $value): string
    {
        return htmlspecialchars($value ?? '', ENT_NOQUOTES);
    }
}
// @codeCoverageIgnoreEnd

final class Edih276ErrorInfoTest extends TestCase
{
    private string $fixturePath = '';

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../../library/edihistory/edih_x12file_class.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_csv_inc.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_segments.php';
    }

    protected function setUp(): void
    {
        $this->fixturePath = (string) tempnam(sys_get_temp_dir(), 'edih276_test_');
        file_put_contents($this->fixturePath, $this->build276());
    }

    protected function tearDown(): void
    {
        if ($this->fixturePath !== '' && is_file($this->fixturePath)) {
            unlink($this->fixturePath);
        }
    }

    /**
     * Invented 276 interchange: one ST/BHT, payer, provider, patient and
     * claim HL loops, with one TRN and one AMT. Identifiers are fake.
     */
    private function build276(): string
    {
        $isa = 'ISA*00*          *00*          '
            . '*ZZ*SENDERTEST     *ZZ*RECEIVERTEST   '
            . '*240101*1200*^*00501*000000001*0*T*:~';
        $body = 'GS*HR*SENDERTEST*RECEIVERTEST*20240101*1200*1*X*005010X212~'
            . 'ST*276*0001*005010X212~'
            . 'BHT*0010*13*REFTEST1*20240101*1200~'
            . 'HL*1**20*1~'
            . 'NM1*PR*2*PAYERTEST*****PI*99999~'
            . 'HL*2*1*19*1~'
            . 'NM1*41*2*PROVTEST*****XX*1234567890~'
            . 'HL*3*2*22*0~'
            . 'NM1*IL*1*TESTPATIENT*FAKE****MI*000000001~'
            . 'TRN*1*CLAIMTEST1~'
            . 'AMT*T3*100~'
            . 'SE*11*0001~'
            . 'GE*1*1~'
            . 'IEA*1*000000001~';

        return $isa . $body;
    }

    public function testHr276RendersWhenErrorInfoIsPassed(): void
    {
        $html = edih_display_text($this->fixturePath, 'HR', '', false, '|IK3*NM1*16*2010*8');

        self::assertStringContainsString('Status Query', $html);
        self::assertStringContainsString('TESTPATIENT', $html);
    }

    public function testHr276RendersWithoutErrorInfo(): void
    {
        $html = edih_display_text($this->fixturePath, 'HR');

        self::assertStringContainsString('Status Query', $html);
        self::assertStringContainsString('TESTPATIENT', $html);
        self::assertSame([], $this->rejectedSegments($html));
    }

    /**
     * Error info is `ISA13+ST02*IK3*segmentId*position[*segmentId*position]`,
     * the form edih_errseg_parse() reads. Positions count from ST = 1.
     */
    public function testHr276HighlightsRejectedSegments(): void
    {
        $html = edih_display_text($this->fixturePath, 'HR', '', false, '0000000010001*IK3*NM1*8*TRN*9');

        self::assertSame(
            ['NM1*IL*1*TESTPATIENT*FAKE****MI*000000001', 'TRN*1*CLAIMTEST1'],
            $this->rejectedSegments($html)
        );
    }

    public function testHr276DoesNotHighlightForAnotherTransaction(): void
    {
        $html = edih_display_text($this->fixturePath, 'HR', '', false, '0000000010002*IK3*NM1*8');

        self::assertSame([], $this->rejectedSegments($html));
    }

    public function testHighlightPositionsRestartAtEachTransaction(): void
    {
        $segments = [
            'ST*276*0001',
            'BHT*0010*13*FIRST',
            'HL*1**20*1',
            'SE*4*0001',
            'ST*276*0002',
            'BHT*0010*13*SECOND',
            'HL*2**20*1',
            'SE*4*0002',
        ];

        $html = edih_277_text($segments, '*', '', '0000000010002*IK3*ST*1*HL*3');

        self::assertSame(['ST*276*0002', 'HL*2**20*1'], $this->rejectedSegments($html));
    }

    /**
     * Text of every segment cell rendered with the error class.
     *
     * @return list<string>
     */
    private function rejectedSegments(string $html): array
    {
        Preg::matchAllStrictGroups("#<td class='bterr'>([^<]*)</td>#", $html, $matches);

        return $matches[1];
    }
}
