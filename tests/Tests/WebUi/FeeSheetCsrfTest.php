<?php

/**
 * Fee sheet saves and reopens need the session's CSRF token (GHSA-cg8c-2v5q-29g7).
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds a patient once, then each
 * test opens a new encounter for it and posts a billing line to
 * interface/forms/fee_sheet/new.php. The patient and its encounters stay, because neither can
 * be deleted over HTTP.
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
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class FeeSheetCsrfTest extends TestCase
{
    private const FEE_SHEET = '/interface/forms/fee_sheet/new.php';
    private const CODE = '99213';

    /** Id of the patient added this run. */
    private static string $pid = '';

    private string $baseUrl = '';
    private ?Client $http = null;
    private string $token = '';

    protected function setUp(): void
    {
        if (self::env('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            // @codeCoverageIgnoreStart
            // Defensive — no webui job sets this variable.
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
            // @codeCoverageIgnoreEnd
        }
        $this->baseUrl = self::env('OPENEMR_BASE_URL_API') ?: 'https://localhost';
        $http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        $this->http = $http;
        if ($http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            // @codeCoverageIgnoreStart
            // Defensive — the webui jobs that run this test sit behind Apache or nginx, which
            // always send a Server header.
            $message = 'The fee sheet CSRF test needs a real webserver (Apache/nginx)';
            if (self::env('CI') !== null) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }

        $this->signIn();
        if (self::$pid === '') {
            $this->addPatient();
        }
        $http->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => self::$pid,
            'csrf_token_form' => $this->token,
        ]]);
        $encounter = $http->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $this->token,
            'mode' => 'new',
            'form_date' => date('Y-m-d'),
            'pc_catid' => '5',
            'facility_id' => '3',
            'billing_facility' => '3',
            'reason' => 'Fee sheet CSRF regression fixture',
        ]]);
        $this->assertSame(200, $encounter->getStatusCode(), 'encounter added');
        $this->assertSame(0, $this->billingLines(), 'new encounter has no billing lines');
    }

    /**
     * Reads an environment variable, with null for one that is not set.
     */
    private static function env(string $name): ?string
    {
        $value = getenv($name, true);
        return is_string($value) ? $value : null;
    }

    private function client(): Client
    {
        $this->assertInstanceOf(Client::class, $this->http);
        return $this->http;
    }

    /**
     * Signs admin in and keeps the session's token, as the tabbed page has it.
     */
    private function signIn(): void
    {
        $http = $this->client();
        $http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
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

    private function addPatient(): void
    {
        $lastName = 'Fixture' . bin2hex(random_bytes(4));
        $this->client()->post($this->baseUrl . '/interface/new/new_patient_save.php', ['form_params' => [
            'csrf_token_form' => $this->token,
            'form_create' => '1',
            'fname' => 'Fee',
            'lname' => $lastName,
            'mname' => '',
            'sex' => 'Female',
            'DOB' => '1980-01-01',
            'regdate' => '',
            'db_id' => '',
            'title' => '',
        ]]);
        $found = $this->client()->get($this->baseUrl . '/interface/main/finder/multi_patients_finder_ajax.php', [
            'query' => ['csrf_token_form' => $this->token, 'type' => 'by-name', 'search' => $lastName],
        ]);
        $results = Json::decode((string) $found->getBody());
        $this->assertIsArray($results, 'patient search answered');
        $this->assertIsArray($results['results'] ?? null);
        $first = $results['results'][0] ?? null;
        $this->assertIsArray($first, 'patient added');
        $this->assertIsString($first['id'] ?? null);
        self::$pid = $first['id'];
    }

    /**
     * Posts one new CPT4 line to the fee sheet, with the given action fields.
     *
     * @param array<string, mixed> $fields
     */
    private function postFeeSheet(array $fields): ResponseInterface
    {
        return $this->client()->post($this->baseUrl . self::FEE_SHEET, ['form_params' => $fields + [
            'ProviderID' => '0',
            'SupervisorID' => '0',
            'bill' => [
                ['code_type' => 'CPT4', 'code' => self::CODE, 'units' => '1', 'price' => '50.00'],
            ],
        ]]);
    }

    /**
     * Counts the saved billing lines the fee sheet lists for the session's encounter.
     */
    private function billingLines(): int
    {
        $page = (string) $this->client()->get($this->baseUrl . self::FEE_SHEET)->getBody();
        return (new Crawler($page))
            ->filterXPath(<<<'XPATH'
                //input[starts-with(@name, "bill[")
                    and substring(@name, string-length(@name) - 6) = "][code]"]
                XPATH)
            ->count();
    }

    #[Test]
    public function refreshingAnUnsavedDiagnosisRetainsTheCodeWithoutCreatingACharge(): void
    {
        $response = $this->client()->post($this->baseUrl . self::FEE_SHEET, ['form_params' => [
            'bn_refresh' => 'Refresh',
            'csrf_token_form' => $this->token,
            'bill' => [['code_type' => 'ICD10', 'code' => 'Z00.00', 'provid' => '0']],
        ]]);
        self::assertSame(200, $response->getStatusCode());
        $page = new Crawler((string) $response->getBody());
        self::assertSame('Z00.00', $page->filterXPath('//input[starts-with(@name, "bill[") and substring(@name, string-length(@name) - 6) = "][code]"]')->attr('value'));
        self::assertCount(0, $page->filterXPath('//input[starts-with(@name, "bill[") and substring(@name, string-length(@name) - 7) = "][price]"]'));
        self::assertSame(0, $this->billingLines());
    }

    /**
     * @param array<string, string> $action
     */
    #[Test]
    #[DataProvider('stateChangingPosts')]
    public function aStateChangingPostWithoutTheTokenIsRefused(array $action): void
    {
        $response = $this->postFeeSheet($action);

        $body = (string) $response->getBody();
        $this->assertSame(403, $response->getStatusCode(), 'fee sheet post: ' . $body);
        $this->assertStringContainsString('Authentication Error', $body);
        $this->assertSame(0, $this->billingLines(), 'no billing line saved');
    }

    #[Test]
    public function aSaveWithTheTokenAddsTheBillingLine(): void
    {
        $response = $this->postFeeSheet(['bn_save' => 'Save', 'csrf_token_form' => $this->token]);

        $body = (string) $response->getBody();
        $this->assertSame(200, $response->getStatusCode(), 'fee sheet save: ' . $body);
        $this->assertSame(1, $this->billingLines(), 'billing line saved');
    }

    #[Test]
    public function refreshingAnUnsavedDrugPreservesItsNationalDrugCode(): void
    {
        $response = $this->client()->post($this->baseUrl . self::FEE_SHEET, ['form_params' => [
            'bn_refresh' => 'Refresh',
            'csrf_token_form' => $this->token,
            'bill' => [[
                'code_type' => 'HCPCS', 'code' => 'J3490', 'units' => '1', 'price' => '10.00',
                'provid' => '0', 'ndcnum' => '12345-6789-01', 'ndcuom' => 'ML', 'ndcqty' => '2',
            ]],
        ]]);
        self::assertSame(200, $response->getStatusCode());
        $page = new Crawler((string) $response->getBody());
        self::assertSame('12345-6789-01', $page->filterXPath('//input[substring(@name, string-length(@name) - 7) = "[ndcnum]"]')->attr('value'));
        self::assertSame('ML', $page->filterXPath('//select[substring(@name, string-length(@name) - 7) = "[ndcuom]"]/option[@selected]')->attr('value'));
        self::assertSame('2', $page->filterXPath('//input[substring(@name, string-length(@name) - 7) = "[ndcqty]"]')->attr('value'));
        self::assertSame(0, $this->billingLines());
    }

    #[Test]
    public function invalidPricePreventsSavingAnyLine(): void
    {
        $line = ['code_type' => 'CPT4', 'code' => self::CODE, 'units' => '1'];
        $response = $this->postFeeSheet([
            'bn_save_stay' => '1', 'csrf_token_form' => $this->token,
            'bill' => [$line + ['price' => '12'], $line + ['price' => 'abc']],
        ]);
        self::assertSame(200, $response->getStatusCode());
        $page = new Crawler((string) $response->getBody());
        self::assertSame('Enter a numeric price.', $page->filterXPath('//input[@name="form_alertmsg"]')->attr('value'));
        self::assertSame(0, $this->billingLines());
    }

    #[Test]
    public function deletedUnsavedServiceIgnoresAnInvalidPrice(): void
    {
        $response = $this->postFeeSheet([
            'bn_save_stay' => '1', 'csrf_token_form' => $this->token,
            'bill' => [['code_type' => 'CPT4', 'code' => self::CODE, 'price' => 'abc', 'del' => '1']],
        ]);
        self::assertSame(200, $response->getStatusCode());
        $page = new Crawler((string) $response->getBody());
        self::assertSame('', $page->filterXPath('//input[@name="form_alertmsg"]')->attr('value'));
        self::assertSame(0, $this->billingLines());
    }

    #[Test]
    public function staleJustificationDoesNotSavePendingServices(): void
    {
        $response = $this->postFeeSheet([
            'running_as_ajax' => '1',
            'dx_update' => '1',
            'csrf_token_form' => $this->token,
            'form_checksum' => 'stale',
        ]);
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Someone else has just changed this visit', (string) $response->getBody());
        self::assertSame(0, $this->billingLines());
    }

    /**
     * Each way the fee sheet page changes the visit, posted without a valid token.
     *
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function stateChangingPosts(): array
    {
        return [
            'save' => [['bn_save' => 'Save']],
            'save and close' => [['bn_save_close' => 'Save and Close']],
            'save and stay' => [['bn_save_stay' => 'Save']],
            'AJAX save before justifying' => [['running_as_ajax' => '1', 'dx_update' => '1']],
            'reopen' => [['bn_reopen' => 'Re-Open']],
            'reopen from the checkout prompt' => [['form_reopen' => '1']],
            'save with a forged token' => [['bn_save' => 'Save', 'csrf_token_form' => str_repeat('0', 40)]],
        ];
    }
}
