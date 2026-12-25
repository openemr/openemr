<?php

/**
 * The drug screen checkbox on the Patient Flow Board needs the appointments permission, as the board does.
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

final class DrugScreenPermissionTest extends TestCase
{
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    protected function tearDown(): void
    {
        $this->removePermissionGroups();
    }

    /**
     * Saves the checkbox for a tracker that does not exist, as a user holding one permission.
     *
     * @return int the response's status
     */
    private function saveAsUserHolding(string $permission): int
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $username = $this->addUserHolding($admin, $adminToken, 'write', [$permission]);
        [$http, $token] = $this->signIn($username, self::CLINICIAN_PASSWORD);

        return $http->post($this->baseUrl . '/library/ajax/drug_screen_completed.php', ['form_params' => [
            'csrf_token_form' => $token, 'trackerid' => '0', 'testcomplete' => 'true',
        ]])->getStatusCode();
    }

    #[Test]
    public function aUserWithoutAppointmentsIsRefused(): void
    {
        $this->assertSame(403, $this->saveAsUserHolding('Demographics (write,addonly optional)'));
    }

    #[Test]
    public function appointmentsIsEnough(): void
    {
        $this->assertSame(200, $this->saveAsUserHolding('Appointments (write,wsome optional)'));
    }
}
