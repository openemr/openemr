<?php

/**
 * Checkout and Record Payment charge sales tax on a taxable service. Both pages find a service's
 * tax rates through the code types, so they drop the tax when the code types are not loaded.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds a tax rate, a taxable CPT4 code,
 * a patient, an encounter and a fee sheet line. The rate is removed afterward. The code, patient and
 * encounter stay: the code is unique to the run, and the others cannot be deleted over HTTP.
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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class CheckoutSalesTaxTest extends TestCase
{
    private const CPT4_CODE_TYPE_ID = '1';

    private string $baseUrl = '';
    private ?Client $http = null;
    private string $token = '';
    private string $rateId = '';
    private string $pid = '';

    protected function setUp(): void
    {
        if (self::env('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            // @codeCoverageIgnoreStart
            // Defensive — no webui job sets this variable.
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
            // @codeCoverageIgnoreEnd
        }
        $this->baseUrl = self::env('OPENEMR_BASE_URL_API') ?: 'https://localhost';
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
            $message = 'The checkout sales tax test needs a real webserver (Apache/nginx)';
            if (self::env('CI') !== null) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
            // @codeCoverageIgnoreEnd
        }

        $this->signIn();
        $suffix = bin2hex(random_bytes(3));
        $this->rateId = 'TAX' . $suffix;
        $this->saveTaxRate($this->rateId, 'Tax ' . $suffix);
        $code = 'T' . $suffix;
        $this->post('/interface/patient_file/encounter/superbill_custom_full.php', [
            'mode' => 'add',
            'code_id' => '',
            'code' => $code,
            'code_type' => self::CPT4_CODE_TYPE_ID,
            'code_text' => 'Taxable service',
            'modifier' => '',
            'form_superbill' => '',
            'related_code' => '',
            'cyp_factor' => '',
            'active' => '1',
            'fee' => ['standard' => '100.00'],
            'taxrate' => [$this->rateId => '1'],
        ]);
        $this->pid = $this->addPatient('Tax' . $suffix);
        $this->get('/interface/patient_file/summary/demographics.php', ['set_pid' => $this->pid]);
        $this->post('/interface/forms/newpatient/save.php', [
            'mode' => 'new',
            'form_date' => date('Y-m-d'),
            'pc_catid' => '5',
            'facility_id' => '3',
            'billing_facility' => '3',
            'reason' => 'Sales tax fixture',
        ]);
        $this->post('/interface/forms/fee_sheet/new.php', [
            'bn_save' => 'Save',
            'ProviderID' => '0',
            'SupervisorID' => '0',
            'bill' => [['code_type' => 'CPT4', 'code' => $code, 'units' => '1', 'price' => '100.00']],
        ]);
    }

    protected function tearDown(): void
    {
        if ($this->rateId !== '') {
            // The list editor deletes the entry named by real_id when its new id and title are blank.
            $this->saveTaxRate('', '');
        }
        parent::tearDown();
    }

    #[Test]
    public function checkoutAddsATaxLineForATaxableService(): void
    {
        $page = $this->get('/interface/patient_file/pos_checkout.php', ['ptid' => $this->pid]);

        $values = static fn(string $field): array => $page
            ->filterXPath(sprintf(
                '//input[starts-with(@name, "line[") and contains(@name, "][%s]")]',
                $field
            ))
            ->each(static fn(Crawler $input): string => (string) $input->attr('value'));
        $this->assertSame(['CPT4', 'TAX'], $values('code_type'));
        // The service line lists its rate ids, each followed by a colon, and the tax line carries the rate itself.
        $this->assertSame([$this->rateId . ':', '0.1'], $values('taxrates'));
    }

    #[Test]
    public function recordPaymentIncludesTheTaxInTheCharge(): void
    {
        $page = $this->get('/interface/patient_file/front_payment.php', ['patient' => $this->pid]);

        $this->assertStringContainsString('110.00', $page->filterXPath('//body')->text());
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
     * @param array<string, string> $query
     */
    private function get(string $path, array $query): Crawler
    {
        $response = $this->client()->get($this->baseUrl . $path, [
            'query' => $query + ['csrf_token_form' => $this->token],
        ]);
        $this->assertSame(200, $response->getStatusCode(), $path);
        return new Crawler((string) $response->getBody());
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function post(string $path, array $fields): void
    {
        $response = $this->client()->post($this->baseUrl . $path, [
            'form_params' => $fields + ['csrf_token_form' => $this->token],
        ]);
        $this->assertSame(200, $response->getStatusCode(), $path);
    }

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

    private function saveTaxRate(string $id, string $title): void
    {
        $this->post('/interface/super/edit_list.php', [
            'formaction' => 'save',
            'list_id' => 'taxrate',
            'opt' => [
                '1' => [
                    'id' => $id,
                    'real_id' => $this->rateId,
                    'title' => $title,
                    'seq' => '1',
                    'value' => '0.1',
                    'codes' => '',
                    'activity' => '1',
                ],
            ],
        ]);
    }

    private function addPatient(string $lastName): string
    {
        $this->post('/interface/new/new_patient_save.php', [
            'form_create' => '1',
            'fname' => 'Sales',
            'lname' => $lastName,
            'mname' => '',
            'sex' => 'Female',
            'DOB' => '1980-01-01',
            'regdate' => '',
            'db_id' => '',
            'title' => '',
        ]);
        $found = $this->client()->get($this->baseUrl . '/interface/main/finder/multi_patients_finder_ajax.php', [
            'query' => ['csrf_token_form' => $this->token, 'type' => 'by-name', 'search' => $lastName],
        ]);
        $results = Json::decode((string) $found->getBody());
        $this->assertIsArray($results, 'patient search answered');
        $this->assertIsArray($results['results'] ?? null);
        $first = $results['results'][0] ?? null;
        $this->assertIsArray($first, 'patient added');
        $this->assertIsString($first['id'] ?? null);
        return $first['id'];
    }
}
