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
    use PermissionGroupFixtureTrait;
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
        $this->form = $this->offeredForm($admin, 'clinical_notes');
    }

    /**
     * The ID of the open encounter's form of this kind, from its sign button.
     */
    private function offeredForm(Client $http, string $formDir): string
    {
        $summary = (string)$http->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $button = (new Crawler($summary))->filterXPath(sprintf('//a[@data-formdir="%s" and @data-formid]', $formDir));
        $this->assertCount(1, $button, 'the encounter page offers to sign ' . $formDir);
        return (string)$button->attr('data-formid');
    }

    protected function tearDown(): void
    {
        $this->removePermissionGroups();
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

    /**
     * Opens the fixture's encounter as a new user who may see it and holds one more permission.
     */
    private function openAsUserHolding(string $permission): Client
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $username = $this->addUserHolding($admin, $adminToken, 'write', ['Normal', $permission]);
        [$http, $token] = $this->signIn($username, self::CLINICIAN_PASSWORD);
        $opened = $this->openEncounter($http, $token, $this->pid, $this->encounter);
        $this->assertSame(200, $opened->getStatusCode(), 'the user may open the encounter');
        return $http;
    }

    #[Test]
    public function signingANoteNeedsEncounterNotes(): void
    {
        $scheduler = $this->openAsUserHolding('Appointments (write,wsome optional)');

        $this->assertNotSame('success', $this->sign($scheduler, self::CLINICIAN_PASSWORD, 'Fixture refused'));
        $this->assertStringNotContainsString('Fixture refused', $this->signatureLog());

        $author = $this->openAsUserHolding('Notes - my encounters (write,addonly optional)');

        $this->assertSame('success', $this->sign($author, self::CLINICIAN_PASSWORD, 'Fixture allowed'));
    }

    #[Test]
    public function signingTheEncounterFormNeedsAppointments(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->openEncounter($admin, $token, $this->pid, $this->encounter);
        $this->form = $this->offeredForm($admin, 'newpatient');
        $author = $this->openAsUserHolding('Notes - my encounters (write,addonly optional)');

        $this->assertNotSame('success', $this->sign($author, self::CLINICIAN_PASSWORD, 'Fixture refused', 'newpatient'));

        // The user may sign notes, so calling the encounter form a note must not sign it.
        $this->assertNotSame('success', $this->sign($author, self::CLINICIAN_PASSWORD, 'Fixture refused'));

        $this->assertSame('success', $this->sign($admin, 'pass', 'Fixture allowed', 'newpatient'));
    }
}
