<?php

/**
 * The session's encounter, and the encounter a form loader shows, must be one whose sensitivity
 * the user holds.
 *
 * Encounter forms show the session's encounter, so a user without `sensitivities|high` may not
 * make a high-sensitivity encounter the session's: not from an encounter link
 * (encounter_top.php), not from a Billing Manager link (Misc Billing Options), not by saving the
 * encounter form, and not from a chart link (demographics.php), which opens the chart without that
 * encounter. Naming another patient with the encounter does not get past the check. The form loader
 * (load_form.php) checks every encounter the form may show, including one named in the request,
 * and refuses a form id the form would read as a different row. The same user still opens a
 * normal encounter, and an administrator opens the high one, so the refusals are not blanket.
 * With a therapy group open instead of a patient, the same holds for the group's encounters.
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
use Psr\Http\Message\ResponseInterface;

final class EncounterSessionSensitivityTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const LOAD_FORM = '/interface/patient_file/encounter/load_form.php';
    private const VIEW_FORM = '/interface/patient_file/encounter/view_form.php';
    private const CLINICAL_NOTES = '/interface/forms/clinical_notes/view.php';
    private const DEMOGRAPHICS = '/interface/patient_file/summary/demographics.php';

    private static string $pid = '';
    private static string $normalEncounter = '';
    private static string $normalNote = '';
    private static string $highEncounter = '';
    private static string $highNote = '';
    private static string $clinician = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        if (self::$pid === '') {
            $this->addFixtures();
        }
    }

    private function addFixtures(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        self::$pid = $this->addPatient($admin, $token);
        self::$normalEncounter = $this->addEncounter($admin, $token, 'normal');
        self::$normalNote = $this->addNote($admin, $token);
        self::$highEncounter = $this->addEncounter($admin, $token, 'high');
        self::$highNote = $this->addNote($admin, $token);
        self::$clinician = $this->addClinician($admin, $token);
    }

    /**
     * Signs in as the Clinicians-group user with the normal encounter open.
     *
     * @return array{Client, string}
     */
    private function clinicianInNormalEncounter(): array
    {
        [$http, $token] = $this->signIn(self::$clinician, self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $token, self::$pid, self::$normalEncounter)->getStatusCode());
        return [$http, $token];
    }

    /**
     * @param array<string, string> $query
     */
    private function loadNote(Client $http, array $query = []): ResponseInterface
    {
        return $http->get($this->baseUrl . self::LOAD_FORM, ['query' => ['formname' => 'clinical_notes'] + $query]);
    }

    /**
     * Opens the patient's chart from a link that also names an encounter.
     */
    private function openChart(Client $http, string $token, string $encounter): ResponseInterface
    {
        return $http->get($this->baseUrl . self::DEMOGRAPHICS, ['query' => [
            'set_pid' => self::$pid, 'set_encounterid' => $encounter, 'csrf_token_form' => $token,
        ]]);
    }

    #[Test]
    public function aUserWithoutHighSensitivityCannotOpenAHighSensitivityEncounter(): void
    {
        [$http, $token] = $this->clinicianInNormalEncounter();

        $this->assertRefused($this->openEncounter($http, $token, self::$pid, self::$highEncounter), 403, self::$highNote, 'opening the encounter');

        // The session still names the normal encounter, so its forms show that one.
        $notes = (string)$http->get($this->baseUrl . self::CLINICAL_NOTES)->getBody();
        $this->assertStringNotContainsString(self::$highNote, $notes, 'clinical notes after the refused switch');
        $this->assertStringContainsString(self::$normalNote, $notes, 'clinical notes of the session encounter');
    }

    #[Test]
    public function aBillingLinkCannotOpenAHighSensitivityEncounter(): void
    {
        [$http, $token] = $this->clinicianInNormalEncounter();

        $response = $http->get($this->baseUrl . '/interface/forms/misc_billing_options/new.php', ['query' => [
            'isBilling' => '1', 'pid' => self::$pid, 'enc' => self::$highEncounter, 'csrf_token_form' => $token,
        ]]);

        $this->assertRefused($response, 403, self::$highNote, 'Misc Billing Options for the encounter');
        $notes = (string)$http->get($this->baseUrl . self::CLINICAL_NOTES)->getBody();
        $this->assertStringNotContainsString(self::$highNote, $notes, 'clinical notes after the refused billing link');
    }

    #[Test]
    public function aLinkCannotPairAHighSensitivityEncounterWithAnotherPatient(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $otherPid = $this->addPatient($admin, $adminToken);
        [$http, $token] = $this->clinicianInNormalEncounter();

        $this->assertRefused($this->openEncounter($http, $token, $otherPid, self::$highEncounter), 403, self::$highNote, 'an encounter link naming another patient');
        $billing = $http->get($this->baseUrl . '/interface/forms/misc_billing_options/new.php', ['query' => [
            'isBilling' => '1', 'pid' => $otherPid, 'enc' => self::$highEncounter, 'csrf_token_form' => $token,
        ]]);
        $this->assertRefused($billing, 403, self::$highNote, 'a billing link naming another patient');

        $notes = (string)$http->get($this->baseUrl . self::CLINICAL_NOTES)->getBody();
        $this->assertStringNotContainsString(self::$highNote, $notes, 'clinical notes after the refused links');
    }

    #[Test]
    public function theFormLoaderChecksAnEncounterNamedInTheRequest(): void
    {
        [$http] = $this->clinicianInNormalEncounter();

        $response = $this->loadNote($http, ['pid' => self::$pid, 'encounter' => self::$highEncounter]);

        $this->assertRefused($response, 403, self::$highNote, 'clinical notes naming the encounter');
    }

    #[Test]
    public function theFormLoaderStillChecksTheSessionEncounterWhenTheRequestNamesAnother(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $this->openEncounter($admin, $adminToken, self::$pid, self::$normalEncounter);
        $reclassified = $this->addEncounter($admin, $adminToken, 'normal');
        $note = $this->addNote($admin, $adminToken);
        [$http, $token] = $this->signIn(self::$clinician, self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $token, self::$pid, $reclassified)->getStatusCode());

        // The encounter becomes high-sensitivity while the clinician has it open.
        $this->setSensitivity($admin, $adminToken, self::$pid, $reclassified, 'high');
        $response = $this->loadNote($http, ['pid' => self::$pid, 'encounter' => self::$normalEncounter]);

        $this->assertRefused($response, 403, $note, 'clinical notes of the session encounter, naming a normal one');
    }

    #[Test]
    public function theFormLoadersRefuseAFormIdTheFormWouldReadDifferently(): void
    {
        [$http] = $this->clinicianInNormalEncounter();

        $this->assertSame(404, $this->loadNote($http, ['id' => '01'])->getStatusCode(), 'load_form.php with id 01');
        $this->assertSame(404, $this->loadNote($http, ['id' => '1abc'])->getStatusCode(), 'load_form.php with id 1abc');
        $viewed = $http->get($this->baseUrl . self::VIEW_FORM, ['query' => ['formname' => 'clinical_notes', 'id' => '1abc']]);
        $this->assertSame(404, $viewed->getStatusCode(), 'view_form.php with id 1abc');
    }

    #[Test]
    public function aUserWithoutHighSensitivityOpensANormalEncounter(): void
    {
        [$http] = $this->clinicianInNormalEncounter();

        $this->assertShows($this->loadNote($http), self::$normalNote, 'clinical notes of the normal encounter');
    }

    #[Test]
    public function anAdministratorOpensTheHighSensitivityEncounter(): void
    {
        [$http, $token] = $this->signIn('admin', 'pass');

        $this->assertSame(200, $this->openEncounter($http, $token, self::$pid, self::$highEncounter)->getStatusCode());
        $this->assertShows($this->loadNote($http), self::$highNote, 'clinical notes of the high-sensitivity encounter');
    }

    #[Test]
    public function aChartLinkOpensTheChartWithoutAHighSensitivityEncounter(): void
    {
        [$http, $token] = $this->clinicianInNormalEncounter();

        $this->assertSame(200, $this->openChart($http, $token, self::$highEncounter)->getStatusCode(), 'the chart opens');

        $notes = (string)$http->get($this->baseUrl . self::CLINICAL_NOTES)->getBody();
        $this->assertStringNotContainsString(self::$highNote, $notes, 'clinical notes after the chart link');
        $this->assertStringContainsString(self::$normalNote, $notes, 'clinical notes of the session encounter');
    }

    #[Test]
    public function aChartLinkOpensAnEncounterTheUserMayOpen(): void
    {
        [$http, $token] = $this->signIn('admin', 'pass');
        $this->openEncounter($http, $token, self::$pid, self::$normalEncounter);

        $this->assertSame(200, $this->openChart($http, $token, self::$highEncounter)->getStatusCode(), 'the chart opens');

        $this->assertShows($this->loadNote($http), self::$highNote, 'clinical notes of the linked encounter');
    }

    /**
     * Adds a therapy group with a normal and a high-sensitivity encounter, and opens the group in
     * the clinician's session.
     *
     * @return array{Client, string, string, string} the clinician's client and token, and the
     *         normal and high group encounters
     */
    private function clinicianInGroup(): array
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $groupId = $this->addGroup($admin, $adminToken);
        $normal = $this->addGroupEncounter($admin, $adminToken, 'normal');
        $high = $this->addGroupEncounter($admin, $adminToken, 'high');
        [$http, $token] = $this->signIn(self::$clinician, self::CLINICIAN_PASSWORD);
        $this->openGroup($http, $token, $groupId);
        return [$http, $token, $normal, $high];
    }

    #[Test]
    public function aUserOpensAGroupEncounterWhoseSensitivityTheyHold(): void
    {
        [$http, $token, $normal] = $this->clinicianInGroup();

        $this->assertSame(200, $this->openEncounter($http, $token, '0', $normal)->getStatusCode(), 'opening the group encounter');
        $form = $http->get($this->baseUrl . self::LOAD_FORM, ['query' => ['formname' => 'group_attendance']]);
        $this->assertSame(200, $form->getStatusCode(), 'a group form in the group encounter: ' . $form->getBody());
    }

    #[Test]
    public function aUserWithoutHighSensitivityCannotOpenAHighSensitivityGroupEncounter(): void
    {
        [$http, $token, , $high] = $this->clinicianInGroup();

        $this->assertRefused($this->openEncounter($http, $token, '0', $high), 403, 'Fixture high group encounter', 'opening the group encounter');
    }

    #[Test]
    public function aUserWithoutHighSensitivityCannotSaveAHighSensitivityEncounter(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $this->openEncounter($admin, $adminToken, self::$pid, self::$normalEncounter);
        $encounter = $this->addEncounter($admin, $adminToken, 'high');
        $id = $this->encounterFormId($admin, $adminToken, self::$pid, $encounter);
        [$http, $token] = $this->clinicianInNormalEncounter();

        $this->assertRefused($this->saveEncounter($http, $token, $id, 'normal'), 403, 'Fixture normal encounter', 'saving the encounter');

        // The encounter kept its sensitivity, so the clinician still cannot open it.
        $this->assertSame(403, $this->openEncounter($http, $token, self::$pid, $encounter)->getStatusCode(), 'opening the encounter after the refused save');
    }
}
