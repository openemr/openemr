<?php

/**
 * Reading patient records through a module needs the permission the core pages need: the patient
 * validation search takes demographics, and creating a chart from a fax takes demographics at write
 * or addonly.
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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DomCrawler\Crawler;

final class PatientModulePermissionTest extends TestCase
{
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const MODULES = '/interface/modules/zend_modules/public';
    private const FAX_TO_PATIENT = '/interface/modules/custom_modules/oe-module-faxsms/library/utility.php';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';

    /**
     * IDs of the modules this test enabled.
     *
     * @var list<string>
     */
    private array $enabledModules = [];

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    protected function tearDown(): void
    {
        try {
            if ($this->enabledModules !== []) {
                [$admin] = $this->signIn('admin', 'pass');
                foreach ($this->enabledModules as $module) {
                    $this->manageModule($admin, $module, 'disable');
                }
            }
        } finally {
            $this->removePermissionGroups();
        }
    }

    private function manageModule(Client $admin, string $module, string $action): void
    {
        $response = $admin->post($this->baseUrl . self::MODULES . '/Installer/manage', ['form_params' => [
            'modId' => $module, 'modAction' => $action, 'mod_enc_menu' => '', 'mod_nick_name' => '',
        ]]);
        $this->assertStringContainsStringIgnoringCase('success', (string)$response->getBody(), $action . ' module');
    }

    /**
     * Turns a module on, unless this page of it already answers.
     */
    private function enableModule(Client $admin, string $name, string $page): void
    {
        if ($admin->get($this->baseUrl . $page)->getStatusCode() === 200) {
            // @codeCoverageIgnoreStart
            // Defensive — only a site that already has the module on gets here.
            return;
            // @codeCoverageIgnoreEnd
        }
        $manager = new Crawler((string)$admin->get($this->baseUrl . self::MODULES . '/Installer/index')->getBody());
        $row = $manager->filterXPath(sprintf('//tr[@id and .//*[contains(normalize-space(text()), "%s")]]', $name));
        $this->assertGreaterThan(0, $row->count(), 'module listed');
        $module = (string)$row->first()->attr('id');
        $this->manageModule($admin, $module, 'install');
        $this->manageModule($admin, $module, 'enable');
        $this->enabledModules[] = $module;
    }

    #[Test]
    public function patientValidationTakesDemographics(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $this->enableModule($admin, 'Patientvalidation', self::MODULES . '/patientvalidation');
        $search = $this->baseUrl . self::MODULES . '/patientvalidation';
        $everyone = ['query' => ['mf_fname' => '', 'mf_lname' => '%', 'mf_DOB' => '', 'mf_pubpid' => '']];

        $other = $this->addUserHolding($admin, $adminToken, 'write', ['Appointments (write,wsome optional)']);
        [$http] = $this->signIn($other, self::CLINICIAN_PASSWORD);
        $this->assertSame(403, $http->get($search, $everyone)->getStatusCode(), 'without demographics');

        $viewer = $this->addUserHolding($admin, $adminToken, 'view', [self::DEMOGRAPHICS]);
        [$http] = $this->signIn($viewer, self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $http->get($search, $everyone)->getStatusCode(), 'with demographics');
    }

    #[Test]
    public function creatingAChartFromAFaxTakesMoreThanReadPermission(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $this->enableModule($admin, 'Fax SMS Email Voice Module', self::FAX_TO_PATIENT);
        $viewer = $this->addUserHolding($admin, $adminToken, 'view', [self::DEMOGRAPHICS]);
        [$http, $token] = $this->signIn($viewer, self::CLINICIAN_PASSWORD);

        $response = $http->post($this->baseUrl . self::FAX_TO_PATIENT, ['form_params' => [
            'csrf_token_form' => $token, 'form_create' => 'save', 'fname' => 'Fixture', 'lname' => 'Fax', 'sex' => 'Female',
        ]]);

        $this->assertSame(403, $response->getStatusCode());
    }
}
