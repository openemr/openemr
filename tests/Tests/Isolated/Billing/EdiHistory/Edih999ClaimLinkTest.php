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
