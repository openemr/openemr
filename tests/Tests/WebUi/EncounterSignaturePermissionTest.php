<?php

/**
 * An encounter is signed only by a user who may authorize it: any encounter with
 * `encounters|auth_a`, the user's own with `encounters|auth`.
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
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class EncounterSignaturePermissionTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const ESIGN = '/interface/esign/index.php';

    private Client $admin;
    private string $adminToken = '';
    private string $pid = '';
    private string $encounter = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        [$this->admin, $this->adminToken] = $this->signIn('admin', 'pass');
        $this->pid = $this->addPatient($this->admin, $this->adminToken);
        $this->encounter = $this->addEncounter($this->admin, $this->adminToken, 'normal');
    }

    private function sign(Client $http, string $password, string $encounter, string $amendment): string
    {
        $response = $http->post($this->baseUrl . self::ESIGN, ['form_params' => [
            'module' => 'encounter',
            'method' => 'esign_form_submit',
            'encounterId' => $encounter,
            'password' => $password,
            'amendment' => $amendment,
        ]]);
        $result = Json::decode((string)$response->getBody());
        $this->assertIsArray($result, 'the signature request was answered');
        $this->assertIsString($result['status'] ?? null);
        return $result['status'];
    }

    private function signatureLog(string $encounter): string
    {
        return (string)$this->admin->get($this->baseUrl . self::ESIGN, ['query' => [
            'module' => 'encounter',
            'method' => 'esign_log_view',
            'encounterId' => $encounter,
        ]])->getBody();
    }

    #[Test]
    public function authorizeAnySignsAnyEncounter(): void
    {
        $clinician = $this->addClinician($this->admin, $this->adminToken);
        [$http, $token] = $this->signIn($clinician, self::CLINICIAN_PASSWORD);
        $this->openEncounter($http, $token, $this->pid, $this->encounter);
        $cliniciansEncounter = $this->addEncounter($http, $token, 'normal');

        $this->assertSame('success', $this->sign($this->admin, 'pass', $cliniciansEncounter, 'Fixture allowed'));

        $this->assertStringContainsString('Fixture allowed', $this->signatureLog($cliniciansEncounter));
    }

    #[Test]
    public function signingNeedsAnAuthorizePermission(): void
    {
        $frontOffice = $this->addUser($this->admin, $this->adminToken, 'Front Office');
        [$http] = $this->signIn($frontOffice, self::CLINICIAN_PASSWORD);

        $this->assertNotSame('success', $this->sign($http, self::CLINICIAN_PASSWORD, $this->encounter, 'Fixture refused'));

        $this->assertStringNotContainsString('Fixture refused', $this->signatureLog($this->encounter));
    }

    #[Test]
    public function authorizeOwnSignsOnlyTheUsersOwnEncounter(): void
    {
        $clinician = $this->addClinician($this->admin, $this->adminToken);
        [$http, $token] = $this->signIn($clinician, self::CLINICIAN_PASSWORD);

        $this->assertNotSame('success', $this->sign($http, self::CLINICIAN_PASSWORD, $this->encounter, 'Fixture refused'));
        $this->assertStringNotContainsString('Fixture refused', $this->signatureLog($this->encounter));

        $this->openEncounter($http, $token, $this->pid, $this->encounter);
        $own = $this->addEncounter($http, $token, 'normal');
        $this->assertSame('success', $this->sign($http, self::CLINICIAN_PASSWORD, $own, 'Fixture allowed'));
        $this->assertStringContainsString('Fixture allowed', $this->signatureLog($own));
    }

    /**
     * The tabbed page asks this before it opens an encounter's forms.
     */
    #[Test]
    public function theLockCheckIsAnswered(): void
    {
        $response = $this->admin->post($this->baseUrl . self::ESIGN, ['form_params' => [
            'module' => 'encounter',
            'method' => 'esign_is_encounter_locked',
            'encounterId' => $this->encounter,
        ]]);

        $this->assertSame('false', (string)$response->getBody());
    }
}
