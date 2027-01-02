<?php

/**
 * Follows the 999 rejected claim links through to the highlighted submitted file.
 *
 * @package OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Isolated\Billing\EdiHistory;

use Composer\Pcre\Preg;
use OpenEMR\Billing\EdiHistory\X12File;
use OpenEMR\Common\Http\CurrentRequest;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\IgnoreDeprecations;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;

final class Edih999ClaimLinkTest extends TestCase
{
    private const ISA = 'ISA*00*          *00*          *ZZ*SENDER         *ZZ*RECEIVER       *240101*1200*^*00501*';

    private string $site = '';

    private bool $hadSite = false;

    private mixed $oldSite = null;

    /** @var array<mixed> */
    private array $oldGet = [];

    public static function setUpBeforeClass(): void
    {
        $library = __DIR__ . '/../../../../../library';
        require_once $library . '/htmlspecialchars.inc.php';
        require_once $library . '/edihistory/edih_x12file_class.php';
        require_once $library . '/edihistory/edih_csv_inc.php';
        require_once $library . '/edihistory/edih_segments.php';
        require_once $library . '/edihistory/edih_csv_parse.php';
        require_once $library . '/edihistory/edih_csv_data.php';
        require_once $library . '/edihistory/edih_io.php';
        require_once $library . '/edihistory/edih_997_error.php';
    }

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/edih999link_' . bin2hex(random_bytes(6));
        foreach (['csv', 'log', 'f997', 'f270', 'f276', 'f278'] as $dir) {
            mkdir($this->site . '/documents/edi/history/' . $dir, 0777, true);
        }

        $bag = OEGlobalsBag::getInstance();
        $this->hadSite = array_key_exists('OE_SITE_DIR', $GLOBALS);
        $this->oldSite = $bag->get('OE_SITE_DIR');
        $bag->set('OE_SITE_DIR', $this->site);
        $this->oldGet = $_GET;

        $storage = new MockArraySessionStorage();
        $session = new Session($storage);
        $session->set('csrf_private_key', 'test-key');
        SessionWrapperFactory::getInstance()->setActiveSession($session, $storage);
    }

    protected function tearDown(): void
    {
        $bag = OEGlobalsBag::getInstance();
        if ($this->hadSite) {
            $bag->set('OE_SITE_DIR', $this->oldSite);
        } else {
            $bag->remove('OE_SITE_DIR');
        }

        $_GET = $this->oldGet;
        CurrentRequest::reset();
        (new \ReflectionProperty(SessionWrapperFactory::class, 'activeSession'))
            ->setValue(SessionWrapperFactory::getInstance(), null);

        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->site, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo) {
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
        }

        rmdir($this->site);
    }

    /**
     * GS01, ST01, submitted file name and the BHT03 of the submitted transaction.
     * A 278 claim row keeps the BHT03 of the file, not the ISA13 plus ST02 key.
     *
     * @return array<array-key, array{string, string, string, string}>
     */
    public static function typeProvider(): array
    {
        return [
            '837' => ['HC', '837', '2024-01-01-1200-batch.txt', '0123'],
            '270' => ['HS', '270', 'request.270', '987654321' . '0001'],
            '276' => ['HR', '276', 'request.276', '987654321' . '0001'],
            '278' => ['HI', '278', 'request.278', 'AUTHREF278'],
            '837 with a 13 character BHT03' => ['HC', '837', '2024-01-01-1200-batch.txt', 'REFERENCE0013'],
        ];
    }

    #[IgnoreDeprecations]
    #[DataProvider('typeProvider')]
    public function testRejectedRowNamesThePatientOfTheSubmittedFile(string $gs, string $type, string $file, string $bht03): void
    {
        $this->writeSubmitted($gs, $type, $file, $bht03, '987654321');

        $data = $this->acknowledge($gs, $type, 'TA1*987654321*240101*1200*A*000~');

        self::assertSame('PATIENT, RIGHT', $this->firstClaim($data)['PtName']);
    }

    #[IgnoreDeprecations]
    #[DataProvider('typeProvider')]
    public function testPatientIsUnknownWithoutTheSubmittedControlNumber(string $gs, string $type, string $file, string $bht03): void
    {
        $this->writeSubmitted($gs, $type, $file, $bht03, '987654321');

        foreach (['', 'TA1**240101*1200*A*000~', 'TA1*         *240101*1200*A*000~'] as $ta1) {
            self::assertSame('Unknown', $this->firstClaim($this->acknowledge($gs, $type, $ta1))['PtName'], $ta1);
        }
    }

    /** @return array<string, array{string}> */
    public static function controlNumberProvider(): array
    {
        return [
            'leading zeros' => ['000012345'],
            'same as the acknowledgment' => ['123456789'],
        ];
    }

    #[IgnoreDeprecations]
    #[DataProvider('controlNumberProvider')]
    public function testSubmittedControlNumberIsUsedAsWritten(string $icn): void
    {
        $this->writeSubmitted('HC', '837', '2024-01-01-1200-batch.txt', '0123', $icn);

        $data = $this->acknowledge('HC', '837', "TA1*$icn*240101*1200*A*000~");

        self::assertSame('PATIENT, RIGHT', $this->firstClaim($data)['PtName']);
    }

    #[IgnoreDeprecations]
    public function testRejectionWithoutSegmentDetailNamesThePatientAndLinksTheSubmittedFile(): void
    {
        $this->writeSubmitted('HC', '837', '2024-01-01-1200-batch.txt', '0123', '987654321');

        $data = $this->acknowledge('HC', '837', 'TA1*987654321*240101*1200*A*000~', '');

        $claim = $this->firstClaim($data);
        self::assertSame('PATIENT, RIGHT', $claim['PtName']);
        $html = $this->follow($this->claimLink('table', $data));
        self::assertStringNotContainsString('Did not find', $html);
        self::assertStringContainsString('BHT*0019*00*0123', $html);
        self::assertStringNotContainsString('bterr', $html);
    }

    #[IgnoreDeprecations]
    public function testRejectionWithoutSegmentDetailOrTa1SaysTheSubmittedFileIsUnknown(): void
    {
        $this->writeSubmitted('HC', '837', '2024-01-01-1200-batch.txt', '0123', '987654321');

        $data = $this->acknowledge('HC', '837', '', '');

        self::assertSame('Unknown', $this->firstClaim($data)['PtName']);
        self::assertStringContainsString('no TA1 segment', $this->follow($this->claimLink('table', $data)));
    }

    #[IgnoreDeprecations]
    #[DataProvider('typeProvider')]
    public function testErrorReportNamesThePatientOfTheSubmittedFile(string $gs, string $type, string $file, string $bht03): void
    {
        $this->writeSubmitted($gs, $type, $file, $bht03, '987654321');
        $this->acknowledge($gs, $type, 'TA1*987654321*240101*1200*A*000~');

        $html = edih_997_error('ack.999');

        self::assertStringContainsString('PATIENT, RIGHT', $html);
    }

    #[IgnoreDeprecations]
    public function testErrorReportUsesTheSubmittedControlNumberOfEachError(): void
    {
        $this->submit('837', [
            'first.txt' => ['987654321', ['1' => [['0001', 'FIRST', 'CLM1']]]],
            'second.txt' => ['987654322', ['1' => [['0001', 'SECOND', 'CLM2']]]],
        ], [
            ['PATIENT, ONE', '9876543210001', 'first.txt', 'CLM1'],
            ['PATIENT, TWO', '9876543220001', 'second.txt', 'CLM2'],
        ]);
        $this->writeAck(
            $this->interchange('123456789', 'TA1*987654321*240101*1200*A*000~')
            . $this->interchange('123456780', 'TA1*987654322*240101*1200*A*000~')
        );

        $html = edih_997_error('ack.999');

        self::assertStringContainsString('PATIENT, ONE', $html);
        self::assertStringContainsString('PATIENT, TWO', $html);
    }

    #[IgnoreDeprecations]
    public function testErrorReportDoesNotCarryTheControlNumberToAnInterchangeWithoutTa1(): void
    {
        $this->submit('837', ['first.txt' => ['987654321', ['1' => [['0001', 'FIRST', 'CLM1']]]]], [
            ['PATIENT, ONE', '9876543210001', 'first.txt', 'CLM1'],
        ]);
        $this->writeAck(
            $this->interchange('123456789', 'TA1*987654321*240101*1200*A*000~')
            . $this->interchange('123456780', '')
        );

        $html = edih_997_error('ack.999');

        self::assertSame(1, substr_count($html, 'PATIENT, ONE'));
    }

    #[IgnoreDeprecations]
    #[RunInSeparateProcess]
    public function testEachSubmittedFileIsParsedOncePerImportAndPerReport(): void
    {
        require_once __DIR__ . '/Fixtures/count-x12-reads.php';
        require_once __DIR__ . '/../../../../../library/edihistory/codes/edih_997_codes.php';
        $sets = static fn (string $file): array => ['1' => [
            ['0001', $file . '-A', 'CLM1'],
            ['0002', $file . '-B', 'CLM2'],
            ['0003', $file . '-C', 'CLM3'],
        ]];
        $rows = [];
        $names = [];
        foreach (['first' => '987654321', 'second' => '987654322'] as $file => $icn) {
            foreach ([1, 2, 3] as $n) {
                $name = strtoupper($file) . ", PATIENT$n";
                $rows[] = [$name, $icn . "000$n", "$file.txt", "CLM$n"];
                $names[] = $name;
            }
        }

        $this->submit('837', [
            'first.txt' => ['987654321', $sets('first')],
            'second.txt' => ['987654322', $sets('second')],
        ], $rows);
        $rejected = static fn (string $icn, string $ta1): string => self::ISA . "$icn*0*T*:~TA1*$ta1*240101*1200*A*000~"
            . 'GS*FA*S*R*20240101*1200*1*X*005010X231A1~ST*999*0001~AK1*HC*1~'
            . 'AK2*837*0001~IK3*BHT*2**8~IK5*R~AK2*837*0002~IK3*BHT*2**8~IK5*R~AK2*837*0003~IK3*BHT*2**8~IK5*R~'
            . "AK9*R*3*3*0~SE*13*0001~GE*1*1~IEA*1*$icn~";
        $this->writeAck($rejected('123456789', '987654321') . $rejected('123456780', '987654322'));

        $GLOBALS['x12Reads'] = [];
        $data = edih_997_csv_data(new X12File($this->site . '/documents/edi/history/f997/ack.999'));

        $found = [];
        foreach ($data as $interchange) {
            self::assertIsArray($interchange);
            self::assertIsArray($interchange['claim']);
            array_push($found, ...array_column($interchange['claim'], 'PtName'));
        }

        self::assertSame($names, $found);
        self::assertSame(['ack.999' => 1, 'first.txt' => 1, 'second.txt' => 1], $GLOBALS['x12Reads']);

        $GLOBALS['x12Reads'] = [];
        $html = edih_997_error('ack.999');

        foreach ($names as $name) {
            self::assertSame(1, substr_count($html, $name), $name);
        }

        self::assertSame(['ack.999' => 1, 'first.txt' => 1, 'second.txt' => 1], $GLOBALS['x12Reads']);

        // a later operation reads the file again, so nothing outlives the call
        file_put_contents(
            $this->site . '/documents/edi/first.txt',
            self::ISA . '987654321*0*T*:~GS*HC*S*R*20240101*1200*1*X*005010~'
                . 'ST*837*0001*005010~BHT*0019*00*Z*20240101*1200~CLM*OTHER*1~SE*4*0001~GE*1*1~IEA*1*987654321~'
        );
        self::assertStringNotContainsString('FIRST, PATIENT1', edih_997_error('ack.999'));
    }

    /**
     * Transaction sets by functional group, claim rows as name, key, file and
     * CLM01, then the AK102 and AK202 of the rejection and the expected name.
     *
     * @return array<string, array{string, array<string, array{string, array<int|string, list<array{string, string, string}>>}>, list<array{string, string, string, string}>, string, string, string}>
     */
    public static function ambiguityProvider(): array
    {
        $icn = '987654321';
        $one = static fn (string $bht03): array => [$icn, ['1' => [['0001', $bht03, 'CLM1']]]];
        $twoSets = static fn (string $first, string $second, string $clm = 'CLM2'): array
            => [$icn, ['1' => [['0001', $first, 'CLM1'], ['0002', $second, $clm]]]];
        $shared = static fn (string $second): array => [
            ['WRONG, PATIENT', 'REFERENCE0013', 'a.txt', 'CLM1'],
            ['PATIENT, RIGHT', 'REFERENCE0013', 'a.txt', $second],
        ];
        $groups = [$icn, ['1' => [['0001', 'GROUPONE', '']], '2' => [['0001', 'GROUPTWO', '']]]];
        $groupRows = [['WRONG, PATIENT', 'GROUPONE', 'a.txt', ''], ['PATIENT, RIGHT', 'GROUPTWO', 'a.txt', '']];
        $long = [$icn, ['1' => [['10001', 'LONG', 'CLM1'], ['0001', 'SHORT', 'CLM2']]]];
        $longRows = [
            ['PATIENT, LONG', $icn . '10001', 'a.txt', 'CLM1'],
            ['PATIENT, SHORT', $icn . '0001', 'a.txt', 'CLM2'],
        ];

        return [
            'two files share the ISA13' => [
                '837',
                ['a.txt' => $one('FIRST'), 'b.txt' => $one('SECOND')],
                [['WRONG, PATIENT', $icn . '0001', 'a.txt', 'CLM1']],
                '1', '0001', 'Unknown',
            ],
            'two 837 sets share the BHT03' => [
                '837', ['a.txt' => $twoSets('REFERENCE0013', 'REFERENCE0013')], $shared('CLM2'),
                '1', '0002', 'PATIENT, RIGHT',
            ],
            'two 837 sets share the BHT03 and the CLM01' => [
                '837', ['a.txt' => $twoSets('REFERENCE0013', 'REFERENCE0013', 'CLM1')], $shared('CLM1'),
                '1', '0002', 'Unknown',
            ],
            'BHT03 1E3 is not 1000' => [
                '278', ['a.txt' => $twoSets('1000', '1E3')],
                [['WRONG, PATIENT', '1000', 'a.txt', ''], ['PATIENT, RIGHT', '1E3', 'a.txt', '']],
                '1', '0002', 'PATIENT, RIGHT',
            ],
            'literal BHT03 of another file equals the key' => [
                '278', ['a.txt' => $one('AUTHREF278')],
                [['WRONG, PATIENT', $icn . '0001', 'other.txt', ''], ['PATIENT, RIGHT', 'AUTHREF278', 'a.txt', '']],
                '1', '0001', 'PATIENT, RIGHT',
            ],
            'literal BHT03 of another set equals the key' => [
                '278', ['a.txt' => $twoSets($icn . '0002', 'AUTHREF278')],
                [['WRONG, PATIENT', $icn . '0002', 'a.txt', ''], ['PATIENT, RIGHT', 'AUTHREF278', 'a.txt', '']],
                '1', '0002', 'PATIENT, RIGHT',
            ],
            'second functional group' => ['278', ['a.txt' => $groups], $groupRows, '2', '0001', 'PATIENT, RIGHT'],
            'functional group not in the file' => ['278', ['a.txt' => $groups], $groupRows, '3', '0001', 'Unknown'],
            'ST02 0001 after ST02 10001' => ['837', ['a.txt' => $long], $longRows, '1', '0001', 'PATIENT, SHORT'],
            'literal BHT03 with ST02 0001 after 10001' => [
                '278', ['a.txt' => [$icn, ['1' => [['10001', 'LONGREF', ''], ['0001', 'SHORTREF', '']]]]],
                [['WRONG, PATIENT', 'LONGREF', 'a.txt', ''], ['PATIENT, RIGHT', 'SHORTREF', 'a.txt', '']],
                '1', '0001', 'PATIENT, RIGHT',
            ],
            'ST02 10001' => ['837', ['a.txt' => $long], $longRows, '1', '10001', 'PATIENT, LONG'],
        ];
    }

    /**
     * @param array<string, array{string, array<int|string, list<array{string, string, string}>>}> $files
     * @param list<array{string, string, string, string}> $rows
     */
    #[IgnoreDeprecations]
    #[DataProvider('ambiguityProvider')]
    public function testRejectionNamesTheRightPatientOrNone(
        string $type,
        array $files,
        array $rows,
        string $gsn,
        string $stn,
        string $expected
    ): void {
        $this->submit($type, $files, $rows);
        $gs = $type === '837' ? 'HC' : 'HI';
        $this->writeAck($this->interchange('123456789', 'TA1*987654321*240101*1200*A*000~', $gs, $type, $gsn, $stn));

        $data = edih_997_csv_data(new X12File($this->site . '/documents/edi/history/f997/ack.999'));
        $html = edih_997_error('ack.999');

        self::assertSame($expected, $this->firstClaim($data)['PtName']);
        self::assertStringNotContainsString('WRONG', $html);
        if ($expected !== 'Unknown') {
            self::assertStringContainsString($expected, $html);
        }
    }

    #[IgnoreDeprecations]
    public function testTransactionWithoutBhtDoesNotBorrowTheNextOne(): void
    {
        file_put_contents(
            $this->site . '/documents/edi/a.txt',
            self::ISA . '987654321*0*T*:~GS*HC*S*R*20240101*1200*1*X*005010~'
                . 'ST*837*0001*005010~SE*5*0001~ST*837*0002*005010~BHT*0019*00*REFERENCE0013*20240101*1200~'
                . 'CLM*CLM2*1~SE*4*0002~GE*2*1~IEA*1*987654321~'
        );
        $this->writeTables('837', ['a.txt' => '987654321'], [['WRONG, PATIENT', 'REFERENCE0013', 'a.txt', 'CLM2']]);
        $this->writeAck($this->interchange('123456789', 'TA1*987654321*240101*1200*A*000~'));

        $data = edih_997_csv_data(new X12File($this->site . '/documents/edi/history/f997/ack.999'));

        self::assertSame('Unknown', $this->firstClaim($data)['PtName']);
    }

    #[IgnoreDeprecations]
    public function testPatientIsUnknownWhenTheSubmittedFileIsGone(): void
    {
        $this->writeTables('837', ['gone.txt' => '987654321'], [['WRONG, PATIENT', '9876543210001', 'gone.txt', '']]);

        self::assertSame([], edih_rsp_st_match('9876543210001', 'f837'));
    }

    public function testAFileWithoutEnvelopesHasNoSubmittedTransaction(): void
    {
        self::assertNull((new X12File())->edih_submitted_transaction('987654321', '0001'));
    }

    /** @return array<string, array{string, string, string, string, string, string}> */
    public static function reportLinkProvider(): array
    {
        return [
            '278 by bht03' => ['HI', '278', '', 'bht03', 'AUTHREF278', 'OTHERREF'],
            '837 by pid' => ['HC', '837', 'CLAIM1', 'pid', 'CLAIM1', 'CLAIM2'],
        ];
    }

    // The existing CSV reader uses the deprecated default fgetcsv escape argument.
    #[IgnoreDeprecations]
    #[DataProvider('reportLinkProvider')]
    public function testErrorReportLinkOpensOnlyTheRejectedTransaction(
        string $gs,
        string $type,
        string $clm,
        string $parameter,
        string $rejected,
        string $other
    ): void {
        $this->submit(
            $type,
            ['a.txt' => ['987654321', ['1' => [
                ['0001', 'AUTHREF278', $clm],
                ['0002', 'OTHERREF', $clm === '' ? '' : $other],
            ]]]],
            [['PATIENT, RIGHT', $type === '837' ? '9876543210001' : 'AUTHREF278', 'a.txt', $clm]]
        );
        $this->acknowledge($gs, $type, 'TA1*987654321*240101*1200*A*000~');

        $report = edih_997_error('ack.999');
        self::assertTrue(Preg::isMatch('/href=\'(edih_main\.php\?[^\']*)\'/', $report, $match), $report);
        $link = html_entity_decode((string) $match[1], ENT_QUOTES);
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);

        self::assertSame($rejected, $query[$parameter] ?? null);
        $html = $this->follow($link);
        self::assertStringContainsString($rejected, $html);
        self::assertStringNotContainsString($other, $html);
    }

    // The existing CSV reader uses the deprecated default fgetcsv escape argument.
    #[IgnoreDeprecations]
    public function testErrorReportLinkKeepsTheEnvelopeWhenAnotherSetSharesTheReference(): void
    {
        file_put_contents(
            $this->site . '/documents/edi/history/f278/a.txt',
            self::ISA . '987654321*0*T*:~GS*HI*S*R*20240101*1200*1*X*005010~'
                . 'ST*278*0001*005010~BHT*0007*13*OTHERREF*20240101*1200~HL*1**PT~TRN*1*AUTHREF278~REF*EJ*AUTHREF278~SE*6*0001~'
                . 'ST*278*0002*005010~BHT*0007*13*AUTHREF278*20240101*1200~SE*3*0002~'
                . 'GE*2*1~IEA*1*987654321~'
        );
        $this->writeTables('278', ['a.txt' => '987654321'], [['PATIENT, RIGHT', 'AUTHREF278', 'a.txt', '']]);
        $this->writeAck($this->interchange('123456789', 'TA1*987654321*240101*1200*A*000~', 'HI', '278', '1', '0002'));

        $report = edih_997_error('ack.999');
        self::assertTrue(Preg::isMatch('/href=\'(edih_main\.php\?[^\']*)\'/', $report, $match), $report);
        $html = $this->follow(html_entity_decode((string) $match[1], ENT_QUOTES));

        self::assertStringContainsString('BHT*0007*13*AUTHREF278', $html);
        self::assertStringNotContainsString('OTHERREF', $html);
    }

    /**
     * @param array<string, array{string, array<int|string, list<array{string, string, string}>>}> $files
     * @param list<array{string, string, string, string}> $rows
     */
    private function submit(string $type, array $files, array $rows): void
    {
        $gs = $type === '837' ? 'HC' : 'HI';
        $dir = $this->site . '/documents/edi/' . ($type === '837' ? '' : "history/f$type/");
        $controls = [];
        foreach ($files as $name => [$icn, $groups]) {
            $body = '';
            foreach ($groups as $gsn => $sets) {
                $body .= "GS*$gs*S*R*20240101*1200*$gsn*X*005010~";
                foreach ($sets as [$stn, $bht03, $clm]) {
                    $claim = $clm === '' ? '' : "CLM*$clm*1~";
                    $count = $clm === '' ? 3 : 4;
                    $body .= "ST*$type*$stn*005010~BHT*0019*00*$bht03*20240101*1200~{$claim}SE*$count*$stn~";
                }

                $body .= 'GE*' . count($sets) . "*$gsn~";
            }

            file_put_contents($dir . $name, self::ISA . "$icn*0*T*:~{$body}IEA*" . count($groups) . "*$icn~");
            $controls[$name] = $icn;
        }

        $this->writeTables($type, $controls, $rows);
    }

    /**
     * @param array<string, string> $controls ISA13 by file name
     * @param list<array{string, string, string, string}> $rows
     */
    private function writeTables(string $type, array $controls, array $rows): void
    {
        $files = [['Date', 'FileName', 'Control', 'Claim_ct', 'x12Partner']];
        foreach ($controls as $name => $icn) {
            $files[] = ['20240101', $name, $icn, '1', 'PARTNER'];
        }

        $this->writeCsv("files_f$type", $files);
        $header = csv_table_header("f$type", 'claim');
        $claims = [$header];
        foreach ($rows as [$name, $key, $file, $clm]) {
            $claims[] = array_map(static fn (mixed $column): string => match ($column) {
                'PtName' => $name,
                'BHT03' => $key,
                'FileName' => $file,
                'CLM01' => $clm,
                default => '',
            }, array_values($header));
        }

        $this->writeCsv("claims_f$type", $claims);
    }

    private function interchange(
        string $icn,
        string $ta1,
        string $gs = 'HC',
        string $type = '837',
        string $gsn = '1',
        string $stn = '0001'
    ): string {
        return self::ISA . "$icn*0*T*:~{$ta1}GS*FA*S*R*20240101*1200*1*X*005010X231A1~"
            . "ST*999*0001~AK1*$gs*$gsn~AK2*$type*$stn~IK3*BHT*2**8~IK5*R~AK9*R*1*1*0~SE*7*0001~"
            . "GE*1*1~IEA*1*$icn~";
    }

    private function writeAck(string $content): void
    {
        file_put_contents($this->site . '/documents/edi/history/f997/ack.999', $content);
    }

    /**
     * Write a submitted file and its claim table. The other rows use the
     * acknowledgment ISA13 as a key, or the same BHT03 in another file.
     */
    private function writeSubmitted(string $gs, string $type, string $file, string $bht03, string $icn): void
    {
        $base = $this->site . '/documents/edi/';
        $dir = $type === '837' ? $base : $base . "history/f$type/";
        file_put_contents(
            $dir . $file,
            self::ISA . "$icn*0*T*:~GS*$gs*S*R*20240101*1200*1*X*005010~"
                . "ST*$type*0001*005010~BHT*0019*00*$bht03*20240101*1200~SE*3*0001~GE*1*1~IEA*1*$icn~"
        );
        $this->writeCsv("files_f$type", [
            ['Date', 'FileName', 'Control', 'Claim_ct', 'x12Partner'],
            ['20240101', $file, $icn, '1', 'PARTNER'],
        ]);
        $header = csv_table_header("f$type", 'claim');
        $row = static fn (string $name, string $key, string $fileName): array => array_map(
            static fn (mixed $column): string => match ($column) {
                'PtName' => $name,
                'BHT03' => $key,
                'FileName' => $fileName,
                default => '',
            },
            array_values($header)
        );
        $rows = [$header];
        if ($icn !== '123456789') {
            $rows[] = $row('WRONG, ACKNOWLEDGMENT', '123456789' . '0001', 'other-file');
        }

        if ($bht03 !== $icn . '0001') {
            $rows[] = $row('WRONG, OTHERFILE', $bht03, 'other-file');
        }

        $rows[] = $row('PATIENT, RIGHT', $bht03 === '0123' ? $icn . '0001' : $bht03, $file);
        $this->writeCsv("claims_f$type", $rows);
    }

    /** @return array<mixed> */
    private function acknowledge(string $gs, string $type, string $ta1, string $ik3 = 'IK3*BHT*2**8~'): array
    {
        $ack = $this->site . '/documents/edi/history/f997/ack.999';
        file_put_contents(
            $ack,
            self::ISA . '123456789*0*T*:~' . $ta1 . 'GS*FA*S*R*20240101*1200*1*X*005010X231A1~'
                . "ST*999*0001~AK1*$gs*1~AK2*$type*0001~{$ik3}IK5*R~AK9*R*1*1*0~SE*" . ($ik3 === '' ? 6 : 7)
                . '*0001~GE*1*1~IEA*1*123456789~'
        );

        return edih_997_csv_data(new X12File($ack));
    }

    /**
     * @param array<mixed> $data
     * @return array<mixed>
     */
    private function firstClaim(array $data): array
    {
        $interchange = $data['123456789'];
        self::assertIsArray($interchange);
        self::assertIsArray($interchange['claim']);
        $claim = $interchange['claim'][0];
        self::assertIsArray($claim);

        return $claim;
    }

    /** @return array<string, array{string}> */
    public static function linkProvider(): array
    {
        return ['processing summary' => ['summary'], 'acknowledgment table' => ['table']];
    }

    // The existing CSV reader uses the deprecated default fgetcsv escape argument.
    #[IgnoreDeprecations]
    #[DataProvider('linkProvider')]
    public function testRejectedClaimLinkHighlightsTheSubmittedSegment(string $source): void
    {
        $data = $this->importAcknowledgment('TA1*987654321*240101*1200*A*000~');

        $html = $this->follow($this->claimLink($source, $data));

        self::assertStringContainsString("class='bterr'>BHT*0019*00*FIRST", $html);
        self::assertStringNotContainsString("class='bterr'>BHT*0019*00*SECOND", $html);
    }

    // The existing CSV reader uses the deprecated default fgetcsv escape argument.
    #[IgnoreDeprecations]
    public function testLinkWithoutTa1SaysTheSubmittedFileIsUnknown(): void
    {
        $data = $this->importAcknowledgment('');

        $html = $this->follow($this->claimLink('table', $data));

        self::assertStringContainsString('no TA1 segment', $html);
        self::assertStringNotContainsString('bterr', $html);
    }

    /**
     * Write the submitted 837 and its 999 to the site, then run the 999 producer.
     *
     * @return array<mixed>
     */
    private function importAcknowledgment(string $ta1): array
    {
        $claim = static fn (string $stn, string $ref): string
            => "ST*837*$stn*005010X222A1~BHT*0019*00*$ref*20240101*1200*CH~SE*3*$stn~";
        $batch = '2024-01-01-1200-batch.txt';
        file_put_contents(
            $this->site . '/documents/edi/' . $batch,
            self::ISA . '987654321*0*T*:~GS*HC*S*R*20240101*1200*1*X*005010X222A1~'
                . $claim('0001', 'FIRST') . $claim('0002', 'SECOND') . 'GE*2*1~IEA*1*987654321~'
        );
        $ack = $this->site . '/documents/edi/history/f997/ack.999';
        file_put_contents(
            $ack,
            self::ISA . '123456789*0*T*:~' . $ta1 . 'GS*FA*S*R*20240101*1200*1*X*005010X231A1~'
                . 'ST*999*0001~AK1*HC*1~AK2*837*0001~IK3*BHT*2**8~IK5*R~AK9*R*2*2*1~SE*7*0001~'
                . 'GE*1*1~IEA*1*123456789~'
        );
        $this->writeCsv('files_f837', [
            ['Date', 'FileName', 'Control', 'Claim_ct', 'x12Partner'],
            ['20240101', $batch, '987654321', '2', 'PARTNER'],
        ]);
        $this->writeCsv('claims_f837', [
            ['PtName', 'SvcDate', 'CLM01', 'InsLevel', 'BHT03', 'FileName', 'Fee', 'PtPaid', 'Provider'],
        ]);

        return edih_997_csv_data(new X12File($ack));
    }

    /** @param array<mixed> $data */
    private function claimLink(string $source, array $data): string
    {
        $interchange = $data['123456789'];
        self::assertIsArray($interchange);
        self::assertIsArray($interchange['claim']);
        if ($source === 'summary') {
            $interchange['type'] = 'f997';
            $html = edih_csv_process_html(['123456789' => $interchange]);
        } else {
            $rows = [['PtName', 'RspDate', 'Trace', 'Status', 'Control', 'FileName', 'RspType', 'err_seg']];
            foreach ($interchange['claim'] as $claim) {
                self::assertIsArray($claim);
                $rows[] = array_values($claim);
            }

            $this->writeCsv('claims_f997', $rows);
            $html = (string) edih_csv_to_html('f997', 'claim');
        }

        self::assertTrue(Preg::isMatch('/href=([\'"])(edih_main\.php\?gtbl=claim[^\'"]*)\1/', $html, $match), $html);

        return html_entity_decode((string) $match[2], ENT_QUOTES);
    }

    private function follow(string $link): string
    {
        parse_str((string) parse_url($link, PHP_URL_QUERY), $query);
        $_GET = $query;
        CurrentRequest::reset();

        return edih_disp_x12trans();
    }

    /** @param list<array<mixed>> $rows */
    private function writeCsv(string $name, array $rows): void
    {
        $handle = fopen($this->site . '/documents/edi/history/csv/' . $name . '.csv', 'w');
        self::assertIsResource($handle);
        foreach ($rows as $row) {
            fputcsv($handle, array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $row), escape: '\\');
        }

        fclose($handle);
    }
}
