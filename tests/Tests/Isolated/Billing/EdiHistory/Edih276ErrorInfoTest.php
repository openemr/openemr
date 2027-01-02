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
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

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
    private string $site;
    private string $fixturePath;
    private bool $hadSiteDir;
    private mixed $priorSiteDir;

    public static function setUpBeforeClass(): void
    {
        require_once __DIR__ . '/../../../../../library/edihistory/edih_x12file_class.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_csv_inc.php';
        require_once __DIR__ . '/../../../../../library/edihistory/edih_segments.php';
    }

    protected function setUp(): void
    {
        // the viewer opens files in the site's EDI directory only
        $globals = OEGlobalsBag::getInstance();
        $this->hadSiteDir = $globals->has('OE_SITE_DIR');
        $this->priorSiteDir = $globals->get('OE_SITE_DIR');
        $this->site = sys_get_temp_dir() . '/edisite-' . bin2hex(random_bytes(6));
        $globals->set('OE_SITE_DIR', $this->site);
        $this->fixturePath = $this->site . '/documents/edi/history/f276/status.276';
        $fs = new Filesystem();
        $fs->mkdir($this->site . '/documents/edi/history/log');
        $fs->dumpFile($this->fixturePath, $this->build276());
    }

    protected function tearDown(): void
    {
        $globals = OEGlobalsBag::getInstance();
        if ($this->hadSiteDir) {
            $globals->set('OE_SITE_DIR', $this->priorSiteDir);
        } else {
            // a null value would still count as set for the tests that run after this one
            $globals->remove('OE_SITE_DIR');
        }
        (new Filesystem())->remove($this->site);
    }

    /**
     * Invented 276 interchange: one ST/BHT, payer, provider, patient and
     * claim HL loops, with one TRN and one AMT. Identifiers are fake.
     */
    private function build276(string $isa13 = '000000001', string $st02 = '0001', string $bht03 = 'REFTEST1'): string
    {
        $isa = 'ISA*00*          *00*          '
            . '*ZZ*SENDERTEST     *ZZ*RECEIVERTEST   '
            . '*240101*1200*^*00501*' . $isa13 . '*0*T*:~';
        $body = 'GS*HR*SENDERTEST*RECEIVERTEST*20240101*1200*1*X*005010X212~'
            . 'ST*276*' . $st02 . '*005010X212~'
            . 'BHT*0010*13*' . $bht03 . '*20240101*1200~'
            . 'HL*1**20*1~'
            . 'NM1*PR*2*PAYERTEST*****PI*99999~'
            . 'HL*2*1*19*1~'
            . 'NM1*41*2*PROVTEST*****XX*1234567890~'
            . 'HL*3*2*22*0~'
            . 'NM1*IL*1*TESTPATIENT*FAKE****MI*000000001~'
            . 'TRN*1*CLAIMTEST1~'
            . 'AMT*T3*100~'
            . 'SE*11*' . $st02 . '~'
            . 'GE*1*1~'
            . 'IEA*1*' . $isa13 . '~';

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

    public function testTheTableIdKeepsOnlyIdCharacters(): void
    {
        $bht03 = "REF'1 title=\"x\"";
        file_put_contents($this->fixturePath, $this->build276(bht03: $bht03));

        $html = edih_display_text($this->fixturePath, 'HR', $bht03);

        self::assertStringContainsString("<table id='REF1titlex' cols=3 class='segtxt'>", $html);
        self::assertStringContainsString('TESTPATIENT', $html);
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
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function longSt02Provider(): array
    {
        return [
            'five digits' => ['12345'],
            'nine digits' => ['123456789'],
            'zero padded' => ['000012345'],
        ];
    }

    #[DataProvider('longSt02Provider')]
    public function testHr276HighlightsTransactionWithLongSt02(string $st02): void
    {
        file_put_contents($this->fixturePath, $this->build276(st02: $st02));

        $html = edih_display_text($this->fixturePath, 'HR', '', false, $this->errorInfo('000000001', $st02));

        self::assertSame(['BHT*0010*13*REFTEST1*20240101*1200'], $this->rejectedSegments($html));
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function interchangeProvider(): array
    {
        return [
            'first interchange' => ['000000001', 'REFTEST1'],
            'second interchange' => ['000000002', 'REFTEST2'],
        ];
    }

    #[DataProvider('interchangeProvider')]
    public function testHr276HighlightsOnlyTheInterchangeNamedByTheTrace(string $isa13, string $bht03): void
    {
        $this->writeTwoInterchanges('0001');

        $html = edih_display_text($this->fixturePath, 'HR', '', false, $this->errorInfo($isa13, '0001'));

        self::assertSame(['BHT*0010*13*' . $bht03 . '*20240101*1200'], $this->rejectedSegments($html));
    }

    /**
     * Position 14 is past the 11 segments of the transaction. Counted on from
     * the first interchange it would be the ISA of the second one.
     */
    public function testHr276DoesNotCarrySt02IntoTheNextInterchange(): void
    {
        $this->writeTwoInterchanges('0001');

        $html = edih_display_text($this->fixturePath, 'HR', '', false, '0000000020001*IK3*ISA*14');

        self::assertSame([], $this->rejectedSegments($html));
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function sliceSt02Provider(): array
    {
        return [
            'four digits' => ['0001'],
            'five digits' => ['12345'],
        ];
    }

    /**
     * Asking for one BHT03 renders the ST to SE slice, which has no ISA.
     */
    #[DataProvider('sliceSt02Provider')]
    public function testHr276HighlightsATransactionSlice(string $st02): void
    {
        $this->writeTwoInterchanges($st02);

        $html = edih_display_text($this->fixturePath, 'HR', 'REFTEST2', false, $this->errorInfo('000000002', $st02));

        self::assertStringNotContainsString('ISA*', $html);
        self::assertSame(['BHT*0010*13*REFTEST2*20240101*1200'], $this->rejectedSegments($html));
    }

    /**
     * Rows after SE are GE and IEA, not part of the transaction. Position 12
     * and 13 of an 11-segment transaction must not mark them.
     */
    public function testHighlightDoesNotReachEnvelopeRowsAfterSe(): void
    {
        $segments = [
            'ST*276*0001',
            'BHT*0010*13*FIRST',
            'HL*1**20*1',
            'NM1*PR*2*PAYERTEST',
            'HL*2*1*19*1',
            'NM1*41*2*PROVTEST',
            'HL*3*2*22*0',
            'NM1*IL*1*TESTPATIENT',
            'TRN*1*CLAIMTEST1',
            'AMT*T3*100',
            'SE*11*0001',
            'GE*1*1',
            'IEA*1*000000001',
        ];

        $html = edih_277_text($segments, '*', '', '0000000010001*IK3*SE*11*GE*12*IEA*13');

        self::assertSame(['SE*11*0001'], $this->rejectedSegments($html));
    }

    /**
     * The trace names ST02 12345. The producer strips leading zeros, so
     * 000012345 would match numerically, but the exact ST02 is in the same
     * interchange and must win.
     */
    public function testExactSt02WinsOverNumericMatchInSameInterchange(): void
    {
        $segments = [
            'ST*276*12345',
            'BHT*0010*13*FIRST',
            'SE*2*12345',
            'ST*276*000012345',
            'BHT*0010*13*SECOND',
            'SE*2*000012345',
        ];

        $html = edih_277_text($segments, '*', '', '00000000112345*IK3*BHT*2');

        self::assertSame(['BHT*0010*13*FIRST'], $this->rejectedSegments($html));
    }

    /**
     * Two concatenated interchanges that use the same ST02.
     */
    private function writeTwoInterchanges(string $st02): void
    {
        file_put_contents(
            $this->fixturePath,
            $this->build276('000000001', $st02, 'REFTEST1') . $this->build276('000000002', $st02, 'REFTEST2')
        );
    }

    /**
     * Error info rejecting the BHT (position 2), with the trace formatted as
     * edih_997_csv_data() formats it.
     */
    private function errorInfo(string $isa13, string $st02): string
    {
        return sprintf('%s%04d*IK3*BHT*2', $isa13, $st02);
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
