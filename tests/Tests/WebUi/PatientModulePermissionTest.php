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

use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PatientModulePermissionTest extends TestCase
{
    use ModuleFixtureTrait;
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const FAX_TO_PATIENT = '/interface/modules/custom_modules/oe-module-faxsms/library/utility.php';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    protected function tearDown(): void
    {
        try {
            $this->disableEnabledModules();
        } finally {
            $this->removePermissionGroups();
        }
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
