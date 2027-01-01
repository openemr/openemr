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
    }

    protected function setUp(): void
    {
        $this->site = sys_get_temp_dir() . '/edih999link_' . bin2hex(random_bytes(6));
        foreach (['csv', 'log', 'f997'] as $dir) {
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
