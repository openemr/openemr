<?php

/**
 * The practice settings pages behind controller.php take the Practice Settings permission when they
 * are opened directly as well as through Practice Settings. The patient search of the document move
 * form takes document access at write.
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

final class ControllerAccessTest extends TestCase
{
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const CONTROLLER = '/controller.php';

    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';
    private const DOCUMENTS = 'Documents (write,addonly optional)';
    private const PRACTICE_SETTINGS = 'Practice Settings';

    private Client $admin;
    private string $adminToken = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        [$this->admin, $this->adminToken] = $this->signIn('admin', 'pass');
    }

    protected function tearDown(): void
    {
        $this->removePermissionGroups();
    }

    /**
     * Signs in a new user whose only permission is this one.
     */
    private function signInHolding(string $permission, string $returnValue): Client
    {
        $username = $this->addUserHolding($this->admin, $this->adminToken, $returnValue, [$permission]);
        return $this->signIn($username, self::CLINICIAN_PASSWORD)[0];
    }

    private function search(Client $http, string $name): ResponseInterface
    {
        return $http->post(
            $this->baseUrl . self::CONTROLLER . '?controller=patient_finder&action=find&form_id=id&form_name=name',
            ['form_params' => ['searchstring' => $name, 'process' => 'true', 'pid' => '']],
        );
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function settingsPages(): array
    {
        return [
            'document categories' => ['document_category', 'list'],
            'HL7 viewer' => ['hl7', 'default'],
            'insurance companies' => ['insurance_company', 'list'],
            'insurance numbers' => ['insurance_numbers', 'list'],
            'pharmacies' => ['pharmacy', 'list'],
            'X12 partners' => ['x12_partner', 'list'],
        ];
    }

    #[Test]
    #[DataProvider('settingsPages')]
    public function aSettingsPageTakesThePracticeSettingsPermission(string $controller, string $action): void
    {
        $without = $this->signInHolding(self::DEMOGRAPHICS, 'write');
        $with = $this->signInHolding(self::PRACTICE_SETTINGS, 'write');

        $address = "?controller=$controller&action=$action";
        $refused = $without->get($this->baseUrl . self::CONTROLLER . $address);
        $this->assertSame(403, $refused->getStatusCode(), $address . ' without the permission');
        $opened = $with->get($this->baseUrl . self::CONTROLLER . $address);
        $this->assertSame(200, $opened->getStatusCode(), $address . ' with the permission');

        $address = "?controller=practice_settings&action=$controller&sub_action=$action";
        $nested = $with->get($this->baseUrl . self::CONTROLLER . $address);
        $this->assertSame(200, $nested->getStatusCode(), $address . ' through Practice Settings');
    }

    #[Test]
    public function savingAnX12PartnerTakesThePracticeSettingsPermission(): void
    {
        $list = fn(): string => (string)$this->admin->get(
            $this->baseUrl . self::CONTROLLER . '?controller=practice_settings&action=x12_partner&sub_action=list',
        )->getBody();
        $save = fn(Client $http, string $name): ResponseInterface => $http->post(
            $this->baseUrl . self::CONTROLLER . '?controller=x12_partner&action=edit',
            ['form_params' => ['name' => $name, 'id' => '', 'process' => 'true']],
        );
        $refused = 'Fixture ' . self::letters();
        $saved = 'Fixture ' . self::letters();

        $response = $save($this->signInHolding(self::DEMOGRAPHICS, 'write'), $refused);
        $save($this->signInHolding(self::PRACTICE_SETTINGS, 'write'), $saved);

        $this->assertSame(403, $response->getStatusCode(), 'save without the permission');
        $partners = $list();
        $this->assertStringNotContainsString($refused, $partners, 'the partner saved without the permission');
        $this->assertStringContainsString($saved, $partners, 'the partner saved with the permission');
    }

    #[Test]
    public function thePatientSearchTakesDocumentAccessAtWrite(): void
    {
        $this->addPatient($this->admin, $this->adminToken);
        // addPatient() gives every patient a last name that starts with this.
        $name = 'Fixture';

        foreach ([[self::DEMOGRAPHICS, 'write'], [self::DOCUMENTS, 'view']] as [$permission, $returnValue]) {
            $response = $this->search($this->signInHolding($permission, $returnValue), $name);
            $this->assertRefused($response, 403, 'Sensitive', "$permission at $returnValue");
        }
        $response = $this->search($this->signInHolding(self::DOCUMENTS, 'write'), $name);
        $this->assertShows($response, 'Sensitive', 'documents at write');
    }
}
