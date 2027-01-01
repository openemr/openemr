<?php

/**
 * The two lab requisition pages print an order only for a user who may open the order's form:
 * one with the Procedure Order form's permission, with the order's patient open, who holds the
 * sensitivity of the order's encounter and of the open one.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md): admin adds a lab whose name has the
 * order form show its "Manual eREQ" link, then a patient with an order in a normal encounter and
 * one in a high-sensitivity encounter, and a second patient. None of it can be deleted over HTTP,
 * so it is left behind.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class RequisitionPageAccessTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const UNIVERSAL = '/interface/procedure_tools/ereqs/ereq_universal_form.php';
    private const LABCORP = '/interface/procedure_tools/labcorp/ereq_form.php';
    private const ORDER_FORM = '/interface/forms/procedure_order/new.php';
    private const ORDER_VIEW = '/interface/patient_file/encounter/view_form.php';

    private static string $pid = '';
    private static string $encounter = '';
    private static string $order = '';
    private static string $highEncounter = '';
    private static string $highOrder = '';
    private static string $otherPid = '';
    private static string $otherEncounter = '';
    private static string $clinician = '';
    private static string $frontOffice = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        if (self::$frontOffice === '') {
            $this->addFixtures();
        }
    }

    /**
     * Lab companies whose orders print on the universal page and the LabCorp page when saved.
     *
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function companyProvider(): array
    {
        return [
            'universal' => ['Universal'],
            'labcorp' => ['Labcorp'],
        ];
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function pageProvider(): array
    {
        return [
            'universal' => [self::UNIVERSAL],
            'labcorp' => [self::LABCORP],
        ];
    }

    private function addFixtures(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $lab = $this->addLab($admin, $token, 'Clarity');
        self::$pid = $this->addPatient($admin, $token);
        self::$encounter = $this->addEncounter($admin, $token, 'normal');
        self::$order = $this->addOrder($admin, $token, $lab);
        self::$highEncounter = $this->addEncounter($admin, $token, 'high');
        self::$highOrder = $this->addOrder($admin, $token, $lab);
        self::$otherPid = $this->addPatient($admin, $token);
        self::$otherEncounter = $this->addEncounter($admin, $token, 'normal');
        self::$clinician = $this->addClinician($admin, $token);
        self::$frontOffice = $this->addUser($admin, $token, 'Front Office');
    }

    /**
     * Adds a lab to the address book and the procedure providers, and returns its provider id.
     * The order form picks the requisition page by the company in the lab's name.
     *
     * @param array<string, string> $delivery how the lab receives its orders
     */
    private function addLab(Client $admin, string $token, string $company, array $delivery = []): string
    {
        $name = $company . ' Fixture ' . self::letters();
        $admin->post($this->baseUrl . '/interface/usergroup/addrbook_edit.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_save' => 'Save',
            'form_abook_type' => 'ord_lab',
            'form_organization' => $name,
        ]]);
        $providerPage = $this->baseUrl . '/interface/orders/procedure_provider_edit.php';
        $page = $admin->get($providerPage, ['query' => ['ppid' => '0', 'csrf_token_form' => $token]]);
        $admin->post($providerPage, ['form_params' => $delivery + [
            'csrf_token_form' => $token,
            'ppid' => '0',
            'form_save' => 'Save',
            'form_name' => $this->optionValue($page, 'form_name', $name),
            'form_active' => 'on',
        ]]);
        return $this->optionValue($admin->get($this->baseUrl . '/interface/orders/types_edit.php', ['query' => [
            'typeid' => '0', 'parent' => '0', 'csrf_token_form' => $token,
        ]]), 'form_lab_id', $name);
    }

    /**
     * Adds a facility with the account code that LabCorp orders need, and returns its id.
     */
    private function addFacilityWithAccount(Client $admin, string $token): string
    {
        $name = 'Fixture ' . self::letters();
        $admin->post($this->baseUrl . '/interface/usergroup/facilities.php', ['form_params' => [
            'csrf_token_form' => $token,
            'mode' => 'facility',
            'facility' => $name,
            'facility_id' => 'FIXTURE',
        ]]);
        return $this->optionValue($admin->get($this->baseUrl . self::ORDER_FORM), 'form_account_facility', $name);
    }

    /**
     * The value of the select's option with this label.
     */
    private function optionValue(ResponseInterface $page, string $select, string $label): string
    {
        $options = (new Crawler((string)$page->getBody()))
            ->filterXPath('//select[@name="' . $select . '"]/option')
            ->reduce(static fn(Crawler $option): bool => trim($option->text()) === $label);
        $this->assertCount(1, $options, $label . ' is a choice in ' . $select);
        return (string)$options->attr('value');
    }

    /**
     * Adds an order to admin's session encounter and returns its id.
     */
    private function addOrder(Client $admin, string $token, string $lab): string
    {
        $admin->post($this->baseUrl . self::ORDER_FORM, [
            'form_params' => ['bn_save' => 'Save'] + $this->orderFields($token, $lab),
        ]);
        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $order = u($summary)->match('/id="procedure_order~(\d+)"/')[1] ?? null;
        $this->assertIsString($order, 'the encounter lists the order');
        return $order;
    }

    /**
     * What the order form posts for a new order, without the button.
     *
     * @return array<string, string|list<string>>
     */
    private function orderFields(string $token, string $lab): array
    {
        return [
            'csrf_token_form' => $token,
            'id' => '0',
            'form_lab_id' => $lab,
            'form_provider_id' => '1',
            'form_date_ordered' => '2026-12-01',
            'form_date_collected' => '2026-12-01 10:00:00',
            'form_order_priority' => 'normal',
            'form_order_status' => 'pending',
            'form_billing_type' => 'P',
            'form_order_psc' => '',
            'form_clinical_hx' => 'Fixture history',
            'form_patient_instructions' => '',
            'form_history_order' => '',
            'form_order_abn' => 'not_required',
            'form_order_diagnosis' => 'ICD10:Z00.00',
            'form_account' => '',
            'form_account_facility' => '3',
            'form_collector_id' => '1',
            'procedure_type_names' => 'laboratory_test',
            'form_proc_type_diag' => ['ICD10:Z00.00'],
        ];
    }

    /**
     * Signs in and opens the patient's encounter.
     */
    private function signInTo(string $username, string $password, string $pid, string $encounter): Client
    {
        [$http, $token] = $this->signIn($username, $password);
        $this->openEncounter($http, $token, $pid, $encounter);
        return $http;
    }

    private function print(Client $http, string $page, string $order): ResponseInterface
    {
        return $http->get($this->baseUrl . $page, ['query' => ['debug' => '1', 'formid' => $order]]);
    }

    /**
     * Adds vitals with this height to the session encounter.
     */
    private function addVitals(Client $admin, string $token, string $height): void
    {
        $admin->post($this->baseUrl . '/interface/forms/vitals/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'process' => 'true',
            'id' => '',
            'date' => '2026-12-01 09:00',
            'weight' => '150',
            'height' => $height,
            'temperature' => '',
        ]]);
    }

    /**
     * Returns the PDF's content streams. mPDF compresses them and writes text as UTF-16.
     */
    private static function pdfText(ResponseInterface $response): string
    {
        $text = '';
        foreach (explode("stream\n", (string)$response->getBody()) as $part) {
            // A part that is not a compressed stream, such as an object header, does not inflate.
            $text .= str_starts_with($part, "\x78") ? (string)zlib_decode($part) : '';
        }
        return str_replace("\0", '', $text);
    }

    private function assertPrinted(ResponseInterface $response, string $what): void
    {
        $body = (string)$response->getBody();
        $this->assertSame(200, $response->getStatusCode(), $what);
        $this->assertSame('application/pdf', $response->getHeaderLine('Content-Type'), $what . ': ' . substr($body, 0, 500));
        $this->assertStringStartsWith('%PDF-', $body, $what);
    }

    private function assertNotPrinted(ResponseInterface $response, int $status, string $what): void
    {
        $this->assertSame($status, $response->getStatusCode(), $what);
        $this->assertStringNotContainsString('%PDF-', (string)$response->getBody(), $what);
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function theOrderPrintsForAUserWhoMayOpenItsForm(string $page): void
    {
        $http = $this->signInTo(self::$clinician, self::CLINICIAN_PASSWORD, self::$pid, self::$encounter);

        $this->assertPrinted($this->print($http, $page, self::$order), "the open patient's order");
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function theOrderPrintsWithTheVitalsOfItsOwnEncounter(string $page): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $lab = $this->addLab($admin, $token, 'Clarity');
        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $order = $this->addOrder($admin, $token, $lab);
        $this->addVitals($admin, $token, '61.37');
        $this->addEncounter($admin, $token, 'normal');
        $this->addVitals($admin, $token, '72.84');

        $response = $this->print($admin, $page, $order);

        $this->assertPrinted($response, 'an order of an earlier encounter');
        $text = self::pdfText($response);
        $this->assertStringContainsString('61.37', $text, "the height from the order's encounter prints");
        $this->assertStringNotContainsString('72.84', $text, 'the height from the open encounter does not print');
    }

    /**
     * Only the order form files a requisition as a document, whatever a request to the page posts.
     */
    #[Test]
    #[DataProvider('pageProvider')]
    public function thePagePrintsTheOrderAndDoesNotFileIt(string $page): void
    {
        $http = $this->signInTo(self::$clinician, self::CLINICIAN_PASSWORD, self::$pid, self::$encounter);

        $response = $http->post($this->baseUrl . $page, [
            'query' => ['debug' => '1', 'formid' => self::$order],
            'form_params' => ['debug' => '0'],
        ]);

        $this->assertPrinted($response, 'an order requested with a form post');
        $documents = $http->get($this->baseUrl . '/controller.php?controller=document&action=list&patient_id=' . self::$pid);
        $this->assertSame(200, $documents->getStatusCode(), 'the document list opens');
        $this->assertStringContainsString('Lab Report', (string)$documents->getBody(), 'the document list shows its categories');
        $this->assertStringNotContainsString('_order_' . self::$order . '.pdf', (string)$documents->getBody(), 'no requisition is filed');
    }

    #[Test]
    public function theOrderFormsManualRequisitionLinkPrintsTheOrder(): void
    {
        $http = $this->signInTo(self::$clinician, self::CLINICIAN_PASSWORD, self::$pid, self::$encounter);
        $form = $http->get($this->baseUrl . self::ORDER_VIEW, ['query' => ['formname' => 'procedure_order', 'id' => self::$order]]);
        $links = (new Crawler((string)$form->getBody()))->filterXPath('//a[contains(@href, "ereq_universal_form.php")]');
        $this->assertCount(1, $links, 'the order form links to the requisition');

        $this->assertPrinted($http->get($this->baseUrl . $links->attr('href')), "the order form's link");
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function anotherPatientsOrderDoesNotPrint(string $page): void
    {
        $http = $this->signInTo(self::$clinician, self::CLINICIAN_PASSWORD, self::$otherPid, self::$otherEncounter);

        $this->assertNotPrinted($this->print($http, $page, self::$order), 404, 'an order of a patient who is not open');
    }

    /**
     * The order form includes the requisition page when it saves with its "Manual eREQ" button.
     * The save finishes as usual, and the page's own request handling stays out of it.
     */
    #[Test]
    #[DataProvider('companyProvider')]
    public function savingAnOrderDoesNotPrintAnotherPatientsOrder(string $company): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $lab = $this->addLab($admin, $token, $company);
        $this->openEncounter($admin, $token, self::$otherPid, self::$otherEncounter);

        $saved = $admin->post($this->baseUrl . self::ORDER_FORM, [
            'query' => ['debug' => '1', 'formid' => self::$order],
            'form_params' => ['bn_save_ereq' => 'save_ereq'] + $this->orderFields($token, $lab),
        ]);

        if ($company === 'Labcorp') {
            // The fixture facility has no LabCorp account code, so this save ends with the order's own message.
            $this->assertNotPrinted($saved, 200, 'a LabCorp order without an account code');
            $this->assertStringContainsString('Missing this orders facility location account code', (string)$saved->getBody());
            return;
        }
        $this->assertPrinted($saved, 'the saved order');
        $this->assertSame(1, substr_count((string)$saved->getBody(), '%PDF-'), 'one order prints');
        $printed = u($saved->getHeaderLine('Content-Disposition'))->match('/_order_(\d+)\.pdf/')[1] ?? null;
        $this->assertIsString($printed, 'the requisition names its order');
        $this->assertGreaterThan((int)self::$order, (int)$printed, 'the order just saved prints, not the other one');
    }

    /**
     * LabCorp gets a hold order at once, and the page files the requisition with the order.
     * When it could not, the redirect after the save carries a mark that makes the page say so.
     */
    #[Test]
    public function aSentHoldOrderListsItsRequisitionAndWarnsOnlyWhenItWasNotSaved(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $lab = $this->addLab($admin, $token, 'Labcorp', ['form_protocol' => 'FS', 'form_orders_path' => '/tmp']);
        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $facility = $this->addFacilityWithAccount($admin, $token);
        $hold = ['form_order_psc' => '1', 'form_account_facility' => $facility] + $this->orderFields($token, $lab);
        $admin->post($this->baseUrl . self::ORDER_FORM, ['form_params' => ['bn_save' => 'Save'] + $hold]);
        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $order = u($summary)->match('/id="procedure_order~(\d+)"/')[1] ?? null;
        $this->assertIsString($order, 'the encounter lists the order');
        $view = ['formname' => 'procedure_order', 'id' => $order];
        $marked = ['query' => $view + ['requisition_not_saved' => '1']];
        // The page makes the order log's folder when it shows the order.
        $unsent = (string)$admin->get($this->baseUrl . self::ORDER_VIEW, $marked)->getBody();
        $this->assertStringNotContainsString('The order was sent', $unsent, 'the mark alone does not say so');

        $sent = $admin->post($this->baseUrl . self::ORDER_VIEW, [
            'query' => $view,
            'form_params' => ['bn_xmit' => 'transmit', 'id' => $order] + $hold,
            'allow_redirects' => false,
        ]);

        $this->assertStringEndsWith('id=' . $order, $sent->getHeaderLine('Location'), 'the redirect has no mark');
        $page = (string)$admin->get($this->baseUrl . self::ORDER_VIEW, ['query' => $view])->getBody();
        $this->assertStringContainsString('Order Successfully Sent', $page);
        $this->assertMatchesRegularExpression('/>eREQ_[-:\d]+</', $page, 'the order lists its requisition');
        $this->assertStringNotContainsString('its requisition was not saved', $page);
        $warned = (string)$admin->get($this->baseUrl . self::ORDER_VIEW, $marked)->getBody();
        $this->assertStringContainsString('its requisition was not saved', $warned);
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function noOrderPrintsWithoutAPatientOpen(string $page): void
    {
        [$http] = $this->signIn(self::$clinician, self::CLINICIAN_PASSWORD);

        $this->assertNotPrinted($this->print($http, $page, self::$order), 404, 'an order with no patient open');
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function anOrderDoesNotPrintWithoutTheFormPermission(string $page): void
    {
        $http = $this->signInTo(self::$frontOffice, self::CLINICIAN_PASSWORD, self::$pid, self::$encounter);

        $this->assertNotPrinted($this->print($http, $page, self::$order), 403, 'an order for a user without the form permission');
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function aMissingMalformedOrUnknownOrderIdDoesNotPrint(string $page): void
    {
        $http = $this->signInTo('admin', 'pass', self::$pid, self::$encounter);

        foreach (['', '0', self::$order . 'x', '0' . self::$order, '99999999'] as $id) {
            $this->assertNotPrinted($this->print($http, $page, $id), 404, 'order id "' . $id . '"');
        }
    }

    #[Test]
    #[DataProvider('pageProvider')]
    public function anOrderInAnEncounterTheUserMayNotSeeDoesNotPrint(string $page): void
    {
        $http = $this->signInTo(self::$clinician, self::CLINICIAN_PASSWORD, self::$pid, self::$encounter);
        $this->assertNotPrinted($this->print($http, $page, self::$highOrder), 403, 'a high-sensitivity order for a clinician');

        $admin = $this->signInTo('admin', 'pass', self::$pid, self::$highEncounter);
        $this->assertPrinted($this->print($admin, $page, self::$highOrder), 'a high-sensitivity order for an administrator');
    }
}
