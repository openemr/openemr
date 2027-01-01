<?php

/**
 * The EOB Posting page keeps an uploaded ERA only when it unpacks and parses without error.
 *
 * Admin signs in and posts the upload form over HTTP, then the test looks in documents/era and in
 * EDI History, which gets a copy of every ERA the page keeps. The ERA Payments page takes the same
 * upload and passes the user's Without Update choice on to the page that processes it, also when
 * the user first has to confirm overwriting an earlier upload.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;

use function Symfony\Component\String\u;

final class EraUploadStorageTest extends TestCase
{
    private const ERA_PAGE = '/interface/billing/sl_eob_search.php';
    private const PAYMENTS_PAGE = '/interface/billing/era_payments.php';
    private const HISTORY_PAGE = '/interface/billing/edih_main.php';

    /** The posting form, which the page shows only for an ERA it kept. */
    private const POSTING_FORM = 'Process ERA File';

    private Filesystem $files;
    private Client $http;
    private string $baseUrl = '';
    private string $token = '';
    private string $controlNumber = '';
    private string $eraPath = '';
    private string $pendingPath = '';
    private string $historyPath = '';

    protected function setUp(): void
    {
        $this->files = new Filesystem();
        // A new interchange number per test, so the file is this test's own.
        $this->controlNumber = (string) random_int(100_000_000, 999_999_999);
        $documents = dirname(__DIR__, 3) . '/sites/default/documents';
        $this->eraPath = "$documents/era/20260101_{$this->controlNumber}_60054.edi";
        $this->pendingPath = "$documents/era/.pending_20260101_{$this->controlNumber}_60054.edi";
        $this->historyPath = "$documents/edi/history/f835/20260101_{$this->controlNumber}_60054.835";

        if (self::env('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            // @codeCoverageIgnoreStart
            // Defensive — no webui job sets this variable.
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
            // @codeCoverageIgnoreEnd
        }
        $this->baseUrl = self::env('OPENEMR_BASE_URL_API') ?? 'https://localhost';
        $this->http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        if ($this->http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            // @codeCoverageIgnoreStart
            // Defensive — the webui jobs that run this test sit behind Apache or nginx, which
            // always send a Server header.
            $message = 'The ERA upload test needs a real webserver (Apache/nginx)';
            if (self::env('CI') !== null) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }
        $this->signIn();
        // The first visit to EDI History creates its folders, and the upload page copies an ERA
        // there only once they exist.
        $this->http->get($this->baseUrl . self::HISTORY_PAGE);
        $this->assertDirectoryExists(dirname($this->historyPath), 'EDI History is set up');
    }

    protected function tearDown(): void
    {
        $this->files->remove([$this->eraPath, $this->pendingPath, $this->historyPath]);
    }

    #[Test]
    public function anEraThatFailsToParseAfterItsFirstClaimIsNotStored(): void
    {
        $page = $this->upload('remit.edi', $this->era(trailerControlNumber: '1'));

        $this->assertStringContainsString('Ending interchange control number mismatch', $page);
        $this->assertStringNotContainsString(self::POSTING_FORM, $page);
        $this->assertFileDoesNotExist($this->eraPath);
        $this->assertFileDoesNotExist($this->historyPath);
    }

    #[Test]
    public function aCorruptZipIsRefused(): void
    {
        $page = $this->upload('remit.zip', $this->era());

        $this->assertStringContainsString('Unable to open ZIP archive', $page);
        $this->assertStringNotContainsString(self::POSTING_FORM, $page);
        $this->assertFileDoesNotExist($this->eraPath);
        $this->assertFileDoesNotExist($this->historyPath);
    }

    #[Test]
    public function aGoodEraIsStoredAndOfferedForPosting(): void
    {
        $page = $this->upload('remit.edi', $this->era());

        $this->assertStringContainsString(self::POSTING_FORM, $page);
        $this->assertStringEqualsFile($this->eraPath, $this->era());
        $this->assertStringEqualsFile($this->historyPath, $this->era());
    }

    #[Test]
    public function aGoodEraInAZipIsStoredUnpacked(): void
    {
        $page = $this->upload('remit.zip', $this->zipped($this->era()));

        $this->assertStringContainsString(self::POSTING_FORM, $page);
        $this->assertStringEqualsFile($this->eraPath, $this->era());
        $this->assertStringEqualsFile($this->historyPath, $this->era());
    }

    /**
     * @return array<string, array{array<string, string>, string}> posted fields and the flag passed on
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function withoutUpdateChoices(): array
    {
        return [
            'unchecked' => [[], '0'],
            'checked' => [['form_without' => '1'], '1'],
            'not a checkbox value' => [['form_without' => '1e400'], '0'],
        ];
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('withoutUpdateChoices')]
    public function theEraPaymentsPagePassesOnTheWithoutUpdateChoice(array $fields, string $flag): void
    {
        $page = $this->upload('remit.edi', $this->era(), self::PAYMENTS_PAGE, $fields);

        $this->assertStringContainsString("var debug = $flag;", $page);
        $this->assertStringContainsString('</html>', $page, 'the whole page renders');
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('withoutUpdateChoices')]
    public function confirmingAnOverwriteKeepsTheWithoutUpdateChoice(array $fields, string $flag): void
    {
        $this->upload('remit.edi', $this->era(), self::PAYMENTS_PAGE);
        $prompt = $this->upload('remit.edi', $this->era(), self::PAYMENTS_PAGE, $fields);
        $this->assertFileExists($this->pendingPath, 'the second upload waits for confirmation');

        // Submit what a browser would: the form as the page rendered it, with the answer filled in.
        $form = (new Crawler($prompt, $this->baseUrl . self::PAYMENTS_PAGE))
            ->selectButton('Process ERA File')
            ->form(['confirm_overwrite' => 'yes']);
        $response = $this->http->post($form->getUri(), ['form_params' => $form->getPhpValues()]);

        $this->assertStringContainsString("var debug = $flag;", (string) $response->getBody());
        $this->assertFileDoesNotExist($this->pendingPath);
    }

    /**
     * Reads an environment variable, with null for one that is not set.
     */
    private static function env(string $name): ?string
    {
        $value = getenv($name, true);
        return is_string($value) ? $value : null;
    }

    private function signIn(): void
    {
        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $token = u((string) $main->getBody())->match('/var csrf_token_js = "([0-9a-f]+)"/')[1] ?? null;
        $this->assertIsString($token, 'admin signed in');
        $this->token = $token;
    }

    /**
     * Posts the upload form and returns the page it answers with.
     *
     * @param array<string, string> $fields
     */
    private function upload(string $filename, string $contents, string $page = self::ERA_PAGE, array $fields = []): string
    {
        $extra = [];
        foreach ($fields as $name => $value) {
            $extra[] = ['name' => $name, 'contents' => $value];
        }
        $response = $this->http->post($this->baseUrl . $page, [
            'multipart' => [
                ...$extra,
                ['name' => 'form_search', 'contents' => 'Upload'],
                ['name' => 'csrf_token_form', 'contents' => $this->token],
                ['name' => 'form_erafile', 'contents' => $contents, 'filename' => $filename],
            ],
        ]);
        $this->assertSame(200, $response->getStatusCode());
        return (string) $response->getBody();
    }

    private function zipped(string $contents): string
    {
        $path = $this->files->tempnam(sys_get_temp_dir(), 'era_zip_');
        try {
            $zip = new \ZipArchive();
            $this->assertTrue($zip->open($path, \ZipArchive::OVERWRITE));
            $zip->addFromString('remit.edi', $contents);
            $zip->close();
            return $this->files->readFile($path);
        } finally {
            $this->files->remove($path);
        }
    }

    /**
     * An 835 with one claim. The parser reports a claim at its SE segment, before it checks the
     * control number in the IEA trailer.
     */
    private function era(?string $trailerControlNumber = null): string
    {
        $trailer = $trailerControlNumber ?? $this->controlNumber;
        return <<<X12
            ISA*00*          *00*          *ZZ*PAYER          *ZZ*RECEIVER       *260101*1200*^*00501*{$this->controlNumber}*0*P*:~
            GS*HP*PAYER*RECEIVER*20260101*1200*1*X*005010X221A1~
            ST*835*0001~
            BPR*I*0*C*NON************20260101~
            TRN*1*12345*1234567890~
            DTM*405*20260101~
            N1*PR*TEST PAYER~
            REF*2U*60054~
            N1*PE*TEST PROVIDER*XX*1234567890~
            LX*1~
            CLP*CLAIM001*1*100.00*0*0*MC*12345~
            NM1*QC*1*DOE*JOHN****MI*123456789~
            SVC*HC:99213*100.00*0~
            DTM*472*20260101~
            CAS*OA*96*100.00~
            SE*14*0001~
            GE*1*1~
            IEA*1*$trailer~
            X12;
    }
}
