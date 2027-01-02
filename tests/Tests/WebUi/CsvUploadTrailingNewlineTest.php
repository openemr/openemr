<?php

/**
 * The two CSV upload pages load a file that ends with a newline.
 *
 * Admin signs in and posts each upload form over HTTP. The uploads change no records on a
 * test install: the layout upload runs as a test only, and each lab file holds only a header
 * row the loader skips, aimed at a group that does not exist. The question loaders also
 * delete the questions of the vendor's lab, so the test first checks that no such lab is
 * registered.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function Symfony\Component\String\u;

final class CsvUploadTrailingNewlineTest extends TestCase
{
    private const LAYOUT_PAGE = '/interface/super/layout_service_codes.php';
    private const COMPENDIUM_PAGE = '/interface/orders/load_compendium.php';

    /** No procedure type has this ID, so no order under it is marked inactive. */
    private const NO_SUCH_GROUP = '2147483647';

    private Client $http;
    private string $baseUrl = '';
    private string $token = '';

    protected function setUp(): void
    {
        $baseUrl = getenv('OPENEMR_BASE_URL_API', true);
        $this->baseUrl = is_string($baseUrl) ? $baseUrl : 'https://localhost';
        $this->http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        $this->signIn();
    }

    #[Test]
    public function layoutServiceCodesReadsAFileThatEndsWithANewline(): void
    {
        // CVX is not a fee sheet code type, so the page reports each unused code back.
        $page = $this->upload(
            self::LAYOUT_PAGE,
            'form_file',
            "LBFCSVTEST,CVX,99999998\nLBFCSVTEST,CVX,99999999\n",
            ['bn_upload' => 'Upload and Apply', 'form_dryrun' => '1'],
        );

        $this->assertStringContainsString("No matches for 'CVX:99999998'", $page);
        $this->assertStringContainsString("No matches for 'CVX:99999999'", $page);
        // The form follows the upload, so it is missing when the upload stops part way.
        $this->assertStringContainsString("name='bn_upload'", $page);
    }

    /**
     * Each loader gets its own header row, which it skips, and the final newline.
     *
     * @return array<string, array{string, string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function compendiumLoaderProvider(): array
    {
        $orders = "Order Code,Order Name,Result Code,Result Name\n";

        return [
            'Pathgroup order definitions' => ['1235186800', '1', $orders],
            'Pathgroup order entry questions' => [
                '1235186800',
                '2',
                "OBRCode,Question Code,Question,Tips,Required,Maxchar,FieldType\n",
            ],
            'Pathgroup question options' => ['1235186800', '3', "OBXCode,OBRCode,Option1,Optioncode\n"],
            'YPMG order definitions' => ['1598760985', '1', $orders],
            'YPMG order entry questions' => [
                '1598760985',
                '2',
                "Order Code,Question Code,Question,Is Required,Field Type,Response\n",
            ],
        ];
    }

    #[Test]
    #[DataProvider('compendiumLoaderProvider')]
    public function loadCompendiumReadsAFileThatEndsWithANewline(string $vendor, string $action, string $csv): void
    {
        // A disabled vendor has no registered lab, so the loader deletes no lab's questions.
        $form = (string) $this->http->get($this->baseUrl . self::COMPENDIUM_PAGE)->getBody();
        $this->assertStringContainsString("<option value='$vendor' disabled", $form);

        $page = $this->upload(
            self::COMPENDIUM_PAGE,
            'userfile',
            $csv,
            ['form_step' => '1', 'vendor' => $vendor, 'action' => $action, 'group' => self::NO_SUCH_GROUP],
        );

        $this->assertStringContainsString('Applying...', $page);
        // The next step number follows the loader, so it is missing when the loader stops.
        $this->assertStringContainsString("name='form_step' value='2'", $page);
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
     * Posts a CSV file to an upload form and returns the page it answers with.
     *
     * @param array<string, string> $fields
     */
    private function upload(string $path, string $fileField, string $csv, array $fields): string
    {
        $multipart = [
            ['name' => 'csrf_token_form', 'contents' => $this->token],
            ['name' => $fileField, 'contents' => $csv, 'filename' => 'upload.csv'],
        ];
        foreach ($fields as $name => $value) {
            $multipart[] = ['name' => $name, 'contents' => $value];
        }
        $response = $this->http->post($this->baseUrl . $path, ['multipart' => $multipart]);
        $this->assertSame(200, $response->getStatusCode());
        return (string) $response->getBody();
    }
}
