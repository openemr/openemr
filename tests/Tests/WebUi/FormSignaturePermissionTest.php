<?php

/**
 * An encounter form is signed only from its own open encounter, and only by a user who may write
 * that form.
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
use Symfony\Component\DomCrawler\Crawler;

final class FormSignaturePermissionTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const ESIGN = '/interface/esign/index.php';

    private string $pid = '';
    private string $encounter = '';
    private string $form = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->pid = $this->addPatient($admin, $token);
        $this->encounter = $this->addEncounter($admin, $token, 'normal');
        $this->addNote($admin, $token);
        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $button = (new Crawler($summary))->filterXPath('//a[@data-formdir="clinical_notes" and @data-formid]');
        $this->assertCount(1, $button, 'the encounter page offers to sign the note');
        $this->form = (string)$button->attr('data-formid');
    }

    private function sign(Client $http, string $password, string $amendment, string $formDir = 'clinical_notes', ?string $encounter = null): string
    {
        $response = $http->post($this->baseUrl . self::ESIGN, ['form_params' => [
            'module' => 'form',
            'method' => 'esign_form_submit',
            'formId' => $this->form,
            'formDir' => $formDir,
            'encounterId' => $encounter ?? $this->encounter,
            'password' => $password,
            'amendment' => $amendment,
        ]]);
        $result = Json::decode((string)$response->getBody());
        $this->assertIsArray($result, 'the signature request was answered');
        $this->assertIsString($result['status'] ?? null);
        return $result['status'];
    }

    private function signatureLog(): string
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->openEncounter($admin, $token, $this->pid, $this->encounter);
        return (string)$admin->get($this->baseUrl . self::ESIGN, ['query' => [
            'module' => 'form',
            'method' => 'esign_log_view',
            'formId' => $this->form,
            'formDir' => 'clinical_notes',
            'encounterId' => $this->encounter,
        ]])->getBody();
    }

    #[Test]
    public function aFormIsSignedFromItsOwnEncounter(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->openEncounter($admin, $token, $this->pid, $this->encounter);

        $this->assertSame('success', $this->sign($admin, 'pass', 'Fixture allowed'));

        $this->assertStringContainsString('Fixture allowed', $this->signatureLog());
    }

    #[Test]
    public function aFormIsNotSignedFromAnotherPatientsChart(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addPatient($admin, $token);
        $other = $this->addEncounter($admin, $token, 'normal');

        $this->assertNotSame('success', $this->sign($admin, 'pass', 'Fixture refused'));

        // Naming the open encounter passes the session check, so the form's own encounter must refuse it.
        $this->assertNotSame('success', $this->sign($admin, 'pass', 'Fixture refused', encounter: $other));

        $this->assertStringNotContainsString('Fixture refused', $this->signatureLog());
    }

    #[Test]
    public function signingNeedsTheFormsWritePermission(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $frontOffice = $this->addUser($admin, $adminToken, 'Front Office');
        [$http, $token] = $this->signIn($frontOffice, self::CLINICIAN_PASSWORD);
        $this->openEncounter($http, $token, $this->pid, $this->encounter);

        $this->assertNotSame('success', $this->sign($http, self::CLINICIAN_PASSWORD, 'Fixture refused'));

        // Front Office may write the encounter form, so naming it must not sign the note.
        $this->assertNotSame('success', $this->sign($http, self::CLINICIAN_PASSWORD, 'Fixture refused', 'newpatient'));
        $this->assertStringNotContainsString('Fixture refused', $this->signatureLog());
    }
}
