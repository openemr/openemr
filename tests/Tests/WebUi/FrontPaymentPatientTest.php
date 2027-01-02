<?php

/**
 * The payment page saves a payment for a patient whose payment page was opened in the session,
 * also after another chart is opened, only against that patient's visits, and a prepayment must
 * be more than zero.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds two patients and a visit for
 * each through the usual pages. They are not removed, because they cannot be deleted over HTTP.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use Composer\Pcre\Preg;
use GuzzleHttp\Client;
use GuzzleHttp\Cookie\CookieJar;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class FrontPaymentPatientTest extends TestCase
{
    private const FRONT_PAYMENT = '/interface/patient_file/front_payment.php';
    private const RECEIPT = 'Receipt for Payment';

    private string $baseUrl = '';

    protected function setUp(): void
    {
        if (getenv('OPENEMR_ALLOW_OAUTH_HTTPS_SKIP') === '1') {
            $this->markTestSkipped('Skipping per OPENEMR_ALLOW_OAUTH_HTTPS_SKIP=1');
        }
        $this->baseUrl = getenv('OPENEMR_BASE_URL_API', true) ?: 'https://localhost';
        if (self::client()->get($this->baseUrl . '/')->getHeaderLine('Server') === '') {
            $message = 'The front payment test needs a real webserver (Apache/nginx)';
            if (getenv('CI') !== false) {
                self::fail($message . ' — hard failure in CI');
            }
            $this->markTestSkipped($message);
        }
    }

    private static function client(): Client
    {
        return new Client([
            'verify' => false,
            'http_errors' => false,
            'cookies' => new CookieJar(),
            'allow_redirects' => true,
            'timeout' => 30,
        ]);
    }

    /**
     * Signs in as admin and returns the client with the session's token.
     *
     * @return array{Client, string}
     */
    private function admin(): array
    {
        $http = self::client();
        $http->get($this->baseUrl . '/interface/login/login.php?site=default');
        $main = $http->post($this->baseUrl . '/interface/main/main_screen.php?auth=login&site=default', [
            'form_params' => [
                'authUser' => 'admin',
                'clearPass' => 'pass',
                'languageChoice' => '1',
                'new_login_session_management' => '1',
            ],
        ]);
        $token = Preg::match('/var csrf_token_js = "([0-9a-f]+)"/', (string)$main->getBody(), $match) === 1 ? ($match[1] ?? null) : null;
        $this->assertIsString($token, 'admin signed in');
        return [$http, $token];
    }

    private static function letters(): string
    {
        $letters = '';
        for ($i = 0; $i < 8; $i++) {
            $letters .= chr(random_int(97, 122)); // a to z
        }
        return $letters;
    }

    /**
     * Adds a patient, opens its chart in admin's session and returns its pid.
     */
    private function addPatient(Client $admin, string $token, string $firstName = 'Payment'): string
    {
        $lastName = 'Fixture' . self::letters();
        $admin->post($this->baseUrl . '/interface/new/new_patient_save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_create' => '1',
            'fname' => $firstName,
            'lname' => $lastName,
            'mname' => '',
            'sex' => 'Female',
            'DOB' => '',
            'regdate' => '',
            'db_id' => '',
            'title' => '',
        ]]);
        $found = $admin->get($this->baseUrl . '/interface/main/finder/multi_patients_finder_ajax.php', ['query' => [
            'csrf_token_form' => $token, 'type' => 'by-name', 'search' => $lastName,
        ]]);
        $results = Json::decode((string)$found->getBody());
        $this->assertIsArray($results, 'patient search answered');
        $this->assertIsArray($results['results'] ?? null);
        $first = $results['results'][0] ?? null;
        $this->assertIsArray($first, 'patient added');
        $this->assertIsString($first['id'] ?? null);
        $this->openPatient($admin, $token, $first['id']);
        return $first['id'];
    }

    private function openPatient(Client $admin, string $token, string $pid): void
    {
        $admin->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $pid, 'csrf_token_form' => $token,
        ]]);
    }

    /**
     * Adds a visit for admin's session patient and returns its encounter number.
     */
    private function addVisit(Client $admin, string $token): string
    {
        $saved = (string)$admin->post($this->baseUrl . '/interface/forms/newpatient/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'new',
            'form_date' => '2026-12-01',
            'form_sensitivity' => 'normal',
            'facility_id' => '3',
            'billing_facility' => '3',
            'pc_catid' => '5',
            'reason' => 'Fixture payment visit',
        ]])->getBody();
        $encounter = Preg::match('/setEncounter\([^,]+,\s*"?(\d+)"?/', $saved, $match) === 1 ? ($match[1] ?? null) : null;
        $this->assertIsString($encounter, 'visit added: ' . $saved);
        return $encounter;
    }

    /**
     * Posts the payment form.
     *
     * @param array<array-key, string> $visits amount by encounter number
     */
    private function pay(Client $http, string $token, string $pid, array $visits, string $type = 'cash', string $prepayment = ''): ResponseInterface
    {
        return $http->post($this->baseUrl . self::FRONT_PAYMENT, ['form_params' => [
            'csrf_token_form' => $token,
            'form_save' => 'Save',
            'form_pid' => $pid,
            'form_method' => 'cash',
            'form_source' => '',
            'radio_type_of_payment' => $type,
            'form_prepayment' => $prepayment,
            'form_upay' => $visits + ['0' => ''], // the page's row for today
        ]]);
    }

    /**
     * Returns the total of each payment the front office receipts report lists for the patient.
     *
     * @return list<string>
     */
    private function receipts(Client $admin, string $token, string $pid): array
    {
        $report = (string)$admin->post($this->baseUrl . '/interface/reports/front_receipts_report.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_refresh' => 'true',
            'form_from_date' => date('Y-m-d', strtotime('-1 day')),
            'form_to_date' => date('Y-m-d', strtotime('+1 day')),
        ]])->getBody();
        $this->assertStringContainsString('id="report_results"', $report, 'receipts report ran');
        $totals = [];
        foreach (explode('<tr', $report) as $row) {
            if (Preg::isMatch('/show_receipt\((?:"|&quot;)?' . $pid . '(?:"|&quot;)?,/', $row)) {
                Preg::matchAll('/-?[\d,]+\.\d{2}/', $row, $amounts);
                $totals[] = (string)end($amounts[0]);
            }
        }
        return $totals;
    }

    private function assertRefused(ResponseInterface $response, string $what): void
    {
        $body = (string)$response->getBody();
        $this->assertSame(403, $response->getStatusCode(), $what . ': ' . $body);
        $this->assertStringNotContainsString(self::RECEIPT, $body, $what);
    }

    /**
     * Opens the payment page for admin's session patient and returns the patient it is for.
     */
    private function openPaymentPage(Client $admin): string
    {
        $page = (string)$admin->get($this->baseUrl . self::FRONT_PAYMENT)->getBody();
        $pid = Preg::match("/name='form_pid' type='hidden' value='(\\d+)'/", $page, $match) === 1 ? ($match[1] ?? null) : null;
        $this->assertIsString($pid, 'payment page opened');
        return $pid;
    }

    #[Test]
    public function aPaymentIsForAPatientWhosePageWasOpened(): void
    {
        [$admin, $token] = $this->admin();
        $first = $this->addPatient($admin, $token);
        $firstVisit = $this->addVisit($admin, $token);
        $second = $this->addPatient($admin, $token);
        $secondVisit = $this->addVisit($admin, $token);
        $this->assertSame($second, $this->openPaymentPage($admin));

        $this->assertRefused($this->pay($admin, $token, $first, [$firstVisit => '5.00']), 'payment for a patient whose page was not opened');
        $this->assertRefused($this->pay($admin, $token, $second, [$firstVisit => '5.00']), "payment against another patient's visit");
        $this->assertRefused($this->pay($admin, $token, $second, [$secondVisit . 'x' => '5.00']), 'payment against a visit that is not a number');

        // A card was charged for the second patient, and another chart was opened before the save.
        $this->openPatient($admin, $token, $first);
        $paid = (string)$this->pay($admin, $token, $second, [$secondVisit => '5.00'])->getBody();
        $this->assertStringContainsString(self::RECEIPT, $paid, 'payment after another chart was opened');
        $this->assertSame(['5.00'], $this->receipts($admin, $token, $second), 'paid by the patient of the form');
        $this->assertSame([], $this->receipts($admin, $token, $first), 'not by the patient open now');

        $this->assertSame($first, $this->openPaymentPage($admin));
        $paid = (string)$this->pay($admin, $token, $first, [$firstVisit => '5.00'])->getBody();
        $this->assertStringContainsString(self::RECEIPT, $paid, "payment after opening the first patient's page");
    }

    /**
     * The visits the page lists are posted too, blank, and one can be deleted by then.
     */
    #[Test]
    public function aVisitDeletedWhileThePageIsOpenDoesNotStopThePayment(): void
    {
        [$admin, $token] = $this->admin();
        $pid = $this->addPatient($admin, $token);
        $visit = $this->addVisit($admin, $token);
        $deleted = $this->addVisit($admin, $token);
        $this->openPaymentPage($admin);
        $admin->post($this->baseUrl . '/interface/patient_file/deleter.php?' . http_build_query([
            'encounterid' => $deleted, 'csrf_token_form' => $token,
        ]), ['form_params' => ['csrf_token_form' => $token, 'form_submit' => 'delete']]);
        $page = (string)$admin->get($this->baseUrl . self::FRONT_PAYMENT)->getBody();
        $this->assertStringContainsString('form_upay[' . $visit . ']', $page);
        $this->assertStringNotContainsString('form_upay[' . $deleted . ']', $page, 'visit deleted');

        $paid = (string)$this->pay($admin, $token, $pid, [$visit => '7.00', $deleted => ''])->getBody();
        $this->assertStringContainsString(self::RECEIPT, $paid, 'payment of the other visit');
        $paid = (string)$this->pay($admin, $token, $pid, [$visit => '', $deleted => ''], 'pre_payment', '7.00')->getBody();
        $this->assertStringContainsString(self::RECEIPT, $paid, 'prepayment');
        $paid = (string)$this->pay($admin, $token, $pid, [$deleted => '7.00'])->getBody();
        $this->assertStringContainsString(self::RECEIPT, $paid, 'payment of the deleted visit, its card already charged');
    }

    #[Test]
    public function aRefundIsANegativePaymentOfAVisit(): void
    {
        [$admin, $token] = $this->admin();
        $pid = $this->addPatient($admin, $token);
        $visit = $this->addVisit($admin, $token);
        $this->openPaymentPage($admin);

        $paid = (string)$this->pay($admin, $token, $pid, [$visit => '-5.00'])->getBody();
        $this->assertStringContainsString(self::RECEIPT, $paid);
    }

    #[Test]
    public function thePageNeedsAPatient(): void
    {
        [$admin] = $this->admin();

        $response = $admin->get($this->baseUrl . self::FRONT_PAYMENT);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringNotContainsString('form_pid', (string)$response->getBody());
    }

    #[Test]
    public function aRefusedSaveShowsThePaymentPageOfTheSamePatient(): void
    {
        [$admin, $token] = $this->admin();
        $pid = $this->addPatient($admin, $token);
        $this->openPaymentPage($admin);
        $this->addPatient($admin, $token, 'Otherchart');

        $body = (string)$this->pay($admin, $token, $pid, [], 'pre_payment', '0')->getBody();
        $this->assertStringContainsString("name='form_pid' type='hidden' value='" . $pid . "'", $body);
        $this->assertStringNotContainsString('Otherchart', $body, 'headed with the patient of the form');
    }

    #[Test]
    public function aPrepaymentIsMoreThanZero(): void
    {
        [$admin, $token] = $this->admin();
        $pid = $this->addPatient($admin, $token);
        $this->openPaymentPage($admin);

        foreach (['-5.00', '0', '0.001', '1e2', '1,000.00', 'abc'] as $amount) {
            $body = (string)$this->pay($admin, $token, $pid, [], 'pre_payment', $amount)->getBody();
            $this->assertStringContainsString('Enter a prepayment amount greater than zero.', $body, 'prepayment of ' . $amount);
            $this->assertStringNotContainsString(self::RECEIPT, $body, 'prepayment of ' . $amount);
        }

        $body = (string)$this->pay($admin, $token, $pid, [], 'pre_payment', '10.00')->getBody();
        $this->assertStringContainsString(self::RECEIPT, $body, 'prepayment of 10.00');
    }
}
