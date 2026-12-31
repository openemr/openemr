<?php

/**
 * A patient save that cannot store the additional addresses or related persons says so.
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): the tests make their own patients through
 * the new-patient form and don't remove them, because deleting a patient over HTTP needs the
 * allow_pat_delete global.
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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class UnsavedPatientContactNoticeTest extends TestCase
{
    private const ADDRESS_NOTICE = 'additional addresses were saved';
    private const RELATION_NOTICE = 'related persons were saved';

    /** No record has this id, so the save refuses it. */
    private const UNKNOWN_ID = '999999999';

    private string $baseUrl = '';
    private Client $http;

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        $this->http = new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
        if ($this->http->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The patient save test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
        $this->http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $this->http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
    }

    #[Test]
    public function aNewPatientWhoseAddressIsRefusedIsCreatedWithANotice(): void
    {
        $page = $this->createPatient(['form_additional_addresses' => [$this->refusedAddress()]]);

        $this->assertMatchesRegularExpression('/set_pid=\d+/', $page, 'the patient is created');
        $this->assertStringContainsString(self::ADDRESS_NOTICE, $page);
    }

    #[Test]
    public function theChartNamesEachPartThatWasNotSaved(): void
    {
        $this->createPatient([]);

        $chart = $this->saveDemographics([
            'form_additional_addresses' => [$this->refusedAddress()],
            'form_related_persons' => [
                ['data_action' => 'UPDATE', 'owner_contact_relation_id' => self::UNKNOWN_ID],
            ],
        ]);

        $this->assertStringContainsString(self::ADDRESS_NOTICE, $chart);
        $this->assertStringContainsString(self::RELATION_NOTICE, $chart);
    }

    #[Test]
    public function aSaveThatStoresEverythingShowsNoNotice(): void
    {
        $created = $this->createPatient([]);
        $this->assertStringNotContainsString(self::ADDRESS_NOTICE, $created);

        $chart = $this->saveDemographics([
            'form_additional_addresses' => [
                ['data_action' => 'ADD', 'line_1' => '1 Main St', 'city' => 'Springfield', 'status' => 'A'],
            ],
        ]);

        $this->assertStringNotContainsString(self::ADDRESS_NOTICE, $chart);
        $this->assertStringNotContainsString(self::RELATION_NOTICE, $chart);
    }

    /**
     * @return array<string, string>
     */
    private function refusedAddress(): array
    {
        return ['data_action' => 'UPDATE', 'contact_address_id' => self::UNKNOWN_ID, 'line_1' => '1 Main St'];
    }

    /**
     * Creates a patient, which also makes it the session's patient.
     *
     * @param array<string, list<array<string, string>>> $contactFields
     */
    private function createPatient(array $contactFields): string
    {
        $form = (string)$this->http->get($this->baseUrl . '/interface/new/new_comprehensive.php')->getBody();
        $response = $this->http->post($this->baseUrl . '/interface/new/new_comprehensive_save.php', [
            'allow_redirects' => false,
            'form_params' => [
                'csrf_token_form' => $this->inputValue($form, 'csrf_token_form'),
                'form_fname' => 'UnsavedContact',
                'form_lname' => 'Test' . bin2hex(random_bytes(3)),
                'form_DOB' => '1950-01-02',
                'form_sex' => 'Male',
                ...$contactFields,
            ],
        ]);
        $this->assertSame(200, $response->getStatusCode(), 'the new-patient save answers');
        return (string)$response->getBody();
    }

    /**
     * @param array<string, list<array<string, string>>> $contactFields
     */
    private function saveDemographics(array $contactFields): string
    {
        $form = (string)$this->http->get($this->baseUrl . '/interface/patient_file/summary/demographics_full.php')->getBody();
        $response = $this->http->post($this->baseUrl . '/interface/patient_file/summary/demographics_save.php', [
            'form_params' => [
                'csrf_token_form' => $this->inputValue($form, 'csrf_token_form'),
                'db_id' => $this->inputValue($form, 'db_id'),
                'form_fname' => 'UnsavedContactEdited',
                ...$contactFields,
            ],
        ]);
        $chart = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), 'the demographics save answers');
        $this->assertStringContainsString('UnsavedContactEdited', $chart, 'the rest of the save goes through and the chart opens');
        return $chart;
    }

    private function inputValue(string $html, string $name): string
    {
        $input = (new Crawler($html))->filterXPath('//input[@name="' . $name . '"]');
        $this->assertGreaterThan(0, $input->count(), "the form has the $name field");
        return (string)$input->first()->attr('value');
    }
}
