<?php

/**
 * An encounter form's own scripts must refuse an encounter whose sensitivity the user lacks,
 * as the form loader does.
 *
 * The Clinical Notes and Care Plan scripts are reachable at their own URLs, not only through
 * load_form.php, and they show and save the session's encounter. A Clinicians-group user, who
 * holds only `sensitivities|normal`, has an encounter open when it becomes high-sensitivity;
 * reading or saving either form through its own script must then be refused, and the save must
 * change nothing. The same user still reads a normal encounter's forms, and an administrator
 * reads the high one, so the refusals are not blanket.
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

final class EncounterFormScriptSensitivityTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const NOTES_NEW = '/interface/forms/clinical_notes/new.php';
    private const NOTES_VIEW = '/interface/forms/clinical_notes/view.php';
    private const NOTES_SAVE = '/interface/forms/clinical_notes/save.php';
    private const PLAN_NEW = '/interface/forms/care_plan/new.php';
    private const PLAN_VIEW = '/interface/forms/care_plan/view.php';
    private const PLAN_SAVE = '/interface/forms/care_plan/save.php';
    private const SUMMARY = '/interface/patient_file/encounter/forms.php';

    private static string $pid = '';
    private static string $normalEncounter = '';
    private static string $normalNote = '';
    private static string $normalPlan = '';
    private static string $highEncounter = '';
    private static string $highNote = '';
    private static string $highPlan = '';
    private static string $clinician = '';
    private static ?Client $clinicianHttp = null;
    private static string $clinicianToken = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        if (self::$pid === '') {
            $this->addFixtures();
        }
    }

    /**
     * Leaves the clinician's session on an encounter that became high-sensitivity after the
     * clinician opened it, which needs no way around the encounter switch.
     */
    private function addFixtures(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        self::$pid = $this->addPatient($admin, $token);
        self::$normalEncounter = $this->addEncounter($admin, $token, 'normal');
        self::$normalNote = $this->addNote($admin, $token);
        self::$normalPlan = $this->addCarePlan($admin, $token);
        self::$highEncounter = $this->addEncounter($admin, $token, 'normal');
        self::$highNote = $this->addNote($admin, $token);
        self::$highPlan = $this->addCarePlan($admin, $token);
        self::$clinician = $this->addClinician($admin, $token);

        [self::$clinicianHttp, self::$clinicianToken] = $this->signIn(self::$clinician, self::CLINICIAN_PASSWORD);
        $opened = $this->openEncounter(self::$clinicianHttp, self::$clinicianToken, self::$pid, self::$highEncounter);
        $this->assertSame(200, $opened->getStatusCode(), 'clinician opens the encounter while it is normal');
        $this->setSensitivity($admin, $token, self::$pid, self::$highEncounter, 'high');
    }

    /**
     * Adds a care plan entry to admin's session encounter and returns its text.
     */
    private function addCarePlan(Client $admin, string $token): string
    {
        $plan = 'Fixture plan ' . self::letters();
        $this->postCarePlan($admin, $token, $plan);
        return $plan;
    }

    private function postCarePlan(Client $http, string $token, string $plan): ResponseInterface
    {
        return $http->post($this->baseUrl . self::PLAN_SAVE, ['form_params' => [
            'csrf_token_form' => $token,
            'count' => ['1'],
            'code' => [''],
            'codetext' => [''],
            'code_date' => ['2026-12-01'],
            'description' => [$plan],
            'care_plan_type' => ['plan_of_care'],
        ]]);
    }

    private function postNote(Client $http, string $token, string $note): ResponseInterface
    {
        return $http->post($this->baseUrl . self::NOTES_SAVE, ['form_params' => [
            'csrf_token_form' => $token,
            'count' => ['1'],
            'code' => [''],
            'codetext' => [''],
            'code_date' => ['2026-12-01'],
            'description' => [$note],
            'clinical_notes_type' => [''],
            'clinical_notes_category' => [''],
        ]]);
    }

    private function clinician(): Client
    {
        $this->assertInstanceOf(Client::class, self::$clinicianHttp);
        return self::$clinicianHttp;
    }

    /**
     * Returns what a page about the encounter shows administrators. The encounter summary
     * lists every form, including one a refused save might have added.
     */
    private function adminReads(string $encounter, string $script): string
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->assertSame(200, $this->openEncounter($admin, $token, self::$pid, $encounter)->getStatusCode());
        return (string)$admin->get($this->baseUrl . $script)->getBody();
    }

    #[Test]
    public function theClinicalNotesScriptsRefuseToShowTheEncounter(): void
    {
        $http = $this->clinician();

        $this->assertRefused($http->get($this->baseUrl . self::NOTES_NEW), 403, self::$highNote, 'clinical_notes/new.php');
        $this->assertRefused($http->get($this->baseUrl . self::NOTES_VIEW), 403, self::$highNote, 'clinical_notes/view.php');
    }

    #[Test]
    public function theClinicalNotesScriptRefusesToSaveToTheEncounter(): void
    {
        $note = 'Fixture refused note ' . self::letters();

        $response = $this->postNote($this->clinician(), self::$clinicianToken, $note);

        $this->assertRefused($response, 403, self::$highNote, 'clinical_notes/save.php');
        $this->assertStringNotContainsString($note, $this->adminReads(self::$highEncounter, self::SUMMARY), 'the refused note was not saved');
    }

    #[Test]
    public function theCarePlanScriptsRefuseToShowTheEncounter(): void
    {
        $http = $this->clinician();

        $this->assertRefused($http->get($this->baseUrl . self::PLAN_NEW), 403, self::$highPlan, 'care_plan/new.php');
        $this->assertRefused($http->get($this->baseUrl . self::PLAN_VIEW), 403, self::$highPlan, 'care_plan/view.php');
    }

    #[Test]
    public function theCarePlanScriptRefusesToSaveToTheEncounter(): void
    {
        $plan = 'Fixture refused plan ' . self::letters();

        $response = $this->postCarePlan($this->clinician(), self::$clinicianToken, $plan);

        $this->assertRefused($response, 403, self::$highPlan, 'care_plan/save.php');
        $this->assertStringNotContainsString($plan, $this->adminReads(self::$highEncounter, self::SUMMARY), 'the refused plan was not saved');
    }

    #[Test]
    public function aUserWithoutHighSensitivityReadsANormalEncounter(): void
    {
        [$http, $token] = $this->signIn(self::$clinician, self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $token, self::$pid, self::$normalEncounter)->getStatusCode());

        $this->assertShows($http->get($this->baseUrl . self::NOTES_VIEW), self::$normalNote, 'clinical notes of the normal encounter');
        $this->assertShows($http->get($this->baseUrl . self::PLAN_VIEW), self::$normalPlan, 'care plan of the normal encounter');
    }

    #[Test]
    public function anAdministratorReadsTheHighSensitivityEncounter(): void
    {
        $this->assertStringContainsString(self::$highNote, $this->adminReads(self::$highEncounter, self::NOTES_VIEW), 'clinical notes');
        $this->assertStringContainsString(self::$highPlan, $this->adminReads(self::$highEncounter, self::PLAN_VIEW), 'care plan');
    }
}
