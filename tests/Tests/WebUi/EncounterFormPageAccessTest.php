<?php

/**
 * An encounter form's own pages ask for the same access as the encounter page that links to them:
 * the form's permission, at the level that adds or edits a form, and the sensitivity of the
 * session's encounter and of the form's own.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md). The forms that ship unregistered are
 * registered first, because an unregistered form asks for no permission.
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
use OpenEMR\Common\Http\QueryString;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

use function Symfony\Component\String\u;

final class EncounterFormPageAccessTest extends TestCase
{
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const FORMS = '/interface/forms/';
    private const FORMS_ADMIN = '/interface/forms_admin/forms_admin.php';
    private const SUMMARY = '/interface/patient_file/encounter/forms.php';
    private const PERMISSIONS = ['Demographics (write,addonly optional)', 'Notes - my encounters (write,addonly optional)'];

    /** Forms that ship unregistered, with the names Forms Administration lists. */
    private const UNREGISTERED = [
        'aftercare_plan' => 'Aftercare Plan',
        'ankleinjury' => 'Ankle Evaluation Form',
        'bronchitis' => 'Bronchitis Form',
        'gad7' => 'GAD-7',
        'note' => 'Work/School Note',
        'phq9' => 'PHQ-9',
        'transfer_summary' => 'Transfer Summary',
        'treatment_plan' => 'Treatment Plan',
    ];

    /** Each form's pages that show it, blank or saved. */
    private const PAGES = [
        'aftercare_plan' => ['new.php', 'view.php'],
        'ankleinjury' => ['new.php', 'view.php'],
        'bronchitis' => ['new.php', 'view.php'],
        'clinical_instructions' => ['new.php', 'view.php'],
        'clinical_notes' => ['new.php', 'view.php'],
        'dictation' => ['new.php', 'view.php'],
        'functional_cognitive_status' => ['new.php', 'view.php'],
        'gad7' => ['new.php', 'view.php'],
        'note' => ['new.php', 'view.php', 'print.php'],
        'phq9' => ['new.php', 'view.php'],
        'reviewofs' => ['new.php', 'view.php'],
        'transfer_summary' => ['new.php', 'view.php'],
        'treatment_plan' => ['new.php', 'view.php'],
    ];

    private static bool $registered = false;

    protected function setUp(): void
    {
        $this->requireWebserver();
        if (!self::$registered) {
            [$admin, $token] = $this->signIn('admin', 'pass');
            foreach (self::UNREGISTERED as $directory => $name) {
                $this->registerForm($admin, $token, $directory, $name);
            }
            self::$registered = true;
        }
    }

    protected function tearDown(): void
    {
        $this->removePermissionGroups();
    }

    /**
     * Registers a form and installs its tables, as Forms Administration does, unless that is done.
     */
    private function registerForm(Client $admin, string $token, string $directory, string $name): void
    {
        $row = '/<span class=.text.>(\d+)<\/span>\s*<\/td>\s*<td>\s*' . preg_quote($name, '/') . '/';
        $page = (string)$admin->get($this->baseUrl . self::FORMS_ADMIN)->getBody();
        if (u($page)->match($row) === []) {
            $page = (string)$admin->get($this->baseUrl . self::FORMS_ADMIN, ['query' => [
                'method' => 'register', 'name' => $directory, 'csrf_token_form' => $token,
            ]])->getBody();
        }
        $id = u($page)->match($row)[1] ?? null;
        $this->assertIsString($id, $name . ' registered');
        if (str_contains($page, 'id=' . $id . '&method=install_db')) {
            $admin->get($this->baseUrl . self::FORMS_ADMIN, ['query' => [
                'id' => $id, 'method' => 'install_db', 'csrf_token_form' => $token,
            ]]);
        }
    }

    /**
     * Saves a dictation: a new one when the id is '', else over that one.
     */
    private function saveDictation(Client $http, string $token, string $id, string $text): ResponseInterface
    {
        return $http->post($this->baseUrl . self::FORMS . 'dictation/save.php', [
            'query' => $id === '' ? ['mode' => 'new'] : ['mode' => 'update', 'id' => $id],
            'form_params' => ['csrf_token_form' => $token, 'dictation' => $text, 'additional_notes' => ''],
        ]);
    }

    /**
     * Adds a dictation to admin's session encounter and returns its id.
     */
    private function addDictation(Client $admin, string $token, string $text): string
    {
        $this->assertSame(200, $this->saveDictation($admin, $token, '', $text)->getStatusCode(), 'dictation saved');
        return $this->dictationId($admin);
    }

    private function dictationId(Client $admin): string
    {
        return $this->formId($admin, 'dictation');
    }

    /**
     * Reads the id of admin's session encounter's form of this kind from the encounter page.
     */
    private function formId(Client $admin, string $form): string
    {
        $summary = (string)$admin->get($this->baseUrl . self::SUMMARY)->getBody();
        $id = u($summary)->match('/id="' . $form . '~(\d+)"/')[1] ?? null;
        $this->assertIsString($id, 'the encounter lists the ' . $form . ' form');
        return $id;
    }

    /**
     * Saves one functional status row: on a new form when the id is '', else on that one.
     */
    private function saveFunctionalStatus(Client $http, string $token, string $id, string $text): ResponseInterface
    {
        return $http->post($this->baseUrl . self::FORMS . 'functional_cognitive_status/save.php', [
            'query' => $id === '' ? [] : ['id' => $id],
            'form_params' => [
                'csrf_token_form' => $token,
                'code' => [''],
                'codetext' => [$text],
                'code_date' => ['2026-12-01'],
                'description' => [$text],
                'activity1' => ['1'],
            ],
        ]);
    }

    private function saveNote(Client $http, string $token, string $id, string $text): ResponseInterface
    {
        return $http->post($this->baseUrl . self::FORMS . 'clinical_notes/save.php', [
            'query' => ['id' => $id],
            'form_params' => [
                'csrf_token_form' => $token,
                'count' => ['1'],
                'code' => [''],
                'codetext' => [''],
                'code_date' => ['2026-12-01'],
                'description' => [$text],
                'clinical_notes_type' => [''],
                'clinical_notes_category' => [''],
            ],
        ]);
    }

    /**
     * Expects 403 from every page and save page of the session's encounter.
     */
    private function assertEveryPageRefuses(Client $http, string $token): void
    {
        foreach (self::PAGES as $form => $pages) {
            foreach ($pages as $page) {
                $opened = $http->get($this->baseUrl . self::FORMS . $form . '/' . $page);
                self::assertSame(403, $opened->getStatusCode(), $form . '/' . $page);
            }
            $saved = $http->post($this->baseUrl . self::FORMS . $form . '/save.php', [
                'query' => ['mode' => 'new'],
                'form_params' => ['csrf_token_form' => $token],
            ]);
            self::assertSame(403, $saved->getStatusCode(), $form . '/save.php');
        }
    }

    #[Test]
    public function aUserWithoutTheFormPermissionOpensAndSavesNoForm(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, '');
        $text = 'Fixture dictation ' . self::letters();
        $dictation = $this->addDictation($admin, $token, $text);

        [$http, $userToken] = $this->signIn($this->addUser($admin, $token, 'Front Office'), self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $encounter)->getStatusCode(), 'the encounter opens');

        $this->assertEveryPageRefuses($http, $userToken);
        $this->assertRefused($http->get($this->baseUrl . self::FORMS . 'dictation/view.php', ['query' => ['id' => $dictation]]), 403, $text, 'dictation/view.php');
        $overwrite = 'Fixture overwrite ' . self::letters();
        $this->assertRefused($this->saveDictation($http, $userToken, $dictation, $overwrite), 403, $text, 'dictation/save.php');
        $this->assertShows($admin->get($this->baseUrl . self::FORMS . 'dictation/view.php', ['query' => ['id' => $dictation]]), $text, 'the dictation keeps its text');
    }

    #[Test]
    public function aUserWithoutTheSensitivityOpensAndSavesNoForm(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $normal = $this->addEncounter($admin, $token, 'normal');
        $high = $this->addEncounter($admin, $token, 'normal');
        $text = 'Fixture dictation ' . self::letters();
        $dictation = $this->addDictation($admin, $token, $text);

        // The clinician's session stays on the encounter that becomes high-sensitivity.
        [$http, $userToken] = $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $high)->getStatusCode(), 'the encounter opens');
        $this->setSensitivity($admin, $token, $pid, $high, 'high');
        $this->assertEveryPageRefuses($http, $userToken);

        // A form keeps its own encounter's sensitivity while another encounter is open.
        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $normal)->getStatusCode(), 'the normal encounter opens');
        $this->assertRefused($http->get($this->baseUrl . self::FORMS . 'dictation/view.php', ['query' => ['id' => $dictation]]), 403, $text, 'dictation/view.php');
        $this->assertRefused($this->saveDictation($http, $userToken, $dictation, 'Fixture overwrite'), 403, $text, 'dictation/save.php');
        $this->assertShows($admin->get($this->baseUrl . self::FORMS . 'dictation/view.php', ['query' => ['id' => $dictation]]), $text, 'the dictation keeps its text');
    }

    #[Test]
    public function anAddOnlyUserAddsAFormButCannotChangeIt(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, '');
        [$http, $userToken] = $this->signIn($this->addUserHolding($admin, $token, 'addonly', self::PERMISSIONS), self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $encounter)->getStatusCode(), 'the encounter opens');

        $text = 'Fixture dictation ' . self::letters();
        $this->assertSame(200, $this->saveDictation($http, $userToken, '', $text)->getStatusCode(), 'an add-only user adds a dictation');
        $dictation = $this->dictationId($admin);
        $this->assertShows($http->get($this->baseUrl . self::FORMS . 'dictation/view.php', ['query' => ['id' => $dictation]]), $text, 'an add-only user reads it');

        $this->assertRefused($this->saveDictation($http, $userToken, $dictation, 'Fixture overwrite'), 403, $text, 'dictation/save.php');
        $this->assertShows($admin->get($this->baseUrl . self::FORMS . 'dictation/view.php', ['query' => ['id' => $dictation]]), $text, 'the dictation keeps its text');
    }

    /**
     * Clinical Notes opens the encounter's existing form, which only a user who may change it can save.
     */
    #[Test]
    public function anAddOnlyUserAddsAClinicalNoteBesideAnExistingOne(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, '');
        $first = $this->addNote($admin, $token);
        $page = $this->baseUrl . self::FORMS . 'clinical_notes/new.php';
        $this->assertShows($admin->get($page), $first, 'a user who may change the form gets the existing one');

        [$http, $userToken] = $this->signIn($this->addUserHolding($admin, $token, 'addonly', self::PERMISSIONS), self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $encounter)->getStatusCode(), 'the encounter opens');
        $blank = (string)$http->get($page)->getBody();
        $this->assertStringNotContainsString($first, $blank, 'an add-only user gets a blank form');
        $id = u($blank)->match('/clinical_notes\/save\.php\?id=(\d*)/')[1] ?? null;
        $this->assertIsString($id, 'the blank form names its save page');

        $second = 'Fixture second note ' . self::letters();
        $this->assertSame(200, $this->saveNote($http, $userToken, $id, $second)->getStatusCode(), 'an add-only user adds a note');
        $summary = $admin->get($this->baseUrl . self::SUMMARY);
        $this->assertShows($summary, $first, 'the encounter keeps the first note');
        $this->assertShows($summary, $second, 'the encounter shows the second note');
    }

    /**
     * A form saved without notes keeps its id, so the next form's notes stay out of it.
     */
    #[Test]
    public function aNewClinicalNotesFormTakesAnUnusedId(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, '');
        $empty = $admin->post($this->baseUrl . self::FORMS . 'clinical_notes/save.php', ['form_params' => [
            'csrf_token_form' => $token,
            'count' => [''],
            'code' => [''],
            'codetext' => [''],
            'code_date' => [''],
            'description' => [''],
            'clinical_notes_type' => [''],
            'clinical_notes_category' => [''],
        ]]);
        $this->assertSame(200, $empty->getStatusCode(), 'a form without notes is saved');
        $first = $this->formId($admin, 'clinical_notes');

        $note = $this->addNote($admin, $token);
        $page = $this->baseUrl . self::FORMS . 'clinical_notes/new.php';
        $reopened = $admin->get($page, ['query' => ['id' => $first]]);
        $this->assertShows($reopened, 'clinical_notes/save.php?' . QueryString::build(['id' => $first]) . "'", 'the first form opens');
        $this->assertStringNotContainsString($note, (string)$reopened->getBody(), 'the first form stays without notes');
        $this->assertShows($admin->get($this->baseUrl . self::SUMMARY), $note, 'the encounter shows the note');
    }

    #[Test]
    public function aClinicianOpensEveryFormAndEditsADictation(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        [$http, $userToken] = $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $encounter)->getStatusCode(), 'the encounter opens');

        foreach (self::PAGES as $form => $pages) {
            foreach ($pages as $page) {
                self::assertSame(200, $http->get($this->baseUrl . self::FORMS . $form . '/' . $page)->getStatusCode(), $form . '/' . $page);
            }
            $menu = $http->get($this->baseUrl . '/interface/patient_file/encounter/load_form.php', ['query' => ['formname' => $form]]);
            self::assertSame(200, $menu->getStatusCode(), $form . ' from the encounter menu');
        }

        $this->assertSame(200, $this->saveDictation($http, $userToken, '', 'Fixture first draft')->getStatusCode(), 'a clinician adds a dictation');
        $dictation = $this->dictationId($admin);
        $text = 'Fixture dictation ' . self::letters();
        $this->assertSame(200, $this->saveDictation($http, $userToken, $dictation, $text)->getStatusCode(), 'a clinician changes it');
        $this->assertShows($http->get($this->baseUrl . self::FORMS . 'dictation/view.php', ['query' => ['id' => $dictation]]), $text, 'the change is saved');
    }

    /**
     * These two forms store rows under the open encounter, so a save has to name a form in it.
     */
    #[Test]
    public function aFormWithRowsSavesOnlyInItsOwnEncounter(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $other = $this->addEncounter($admin, $token, 'normal');
        $own = $this->addEncounter($admin, $token, 'normal');
        $text = 'Fixture status ' . self::letters();
        $this->assertSame(200, $this->saveFunctionalStatus($admin, $token, '', $text)->getStatusCode(), 'functional status added');
        $note = $this->addNote($admin, $token);
        $status = $this->formId($admin, 'functional_cognitive_status');
        $notes = $this->formId($admin, 'clinical_notes');

        [$http, $userToken] = $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $other)->getStatusCode(), 'the other encounter opens');
        $this->assertRefused($this->saveFunctionalStatus($http, $userToken, $status, 'Fixture stray'), 404, $text, 'functional_cognitive_status/save.php');
        $this->assertRefused($this->saveNote($http, $userToken, $notes, 'Fixture stray'), 404, $note, 'clinical_notes/save.php');

        $this->assertSame(200, $this->openEncounter($http, $userToken, $pid, $own)->getStatusCode(), 'their own encounter opens');
        $changed = 'Fixture change ' . self::letters();
        $this->assertSame(200, $this->saveFunctionalStatus($http, $userToken, $status, $changed)->getStatusCode(), 'functional status changed');
        $this->assertSame(200, $this->saveNote($http, $userToken, $notes, $changed)->getStatusCode(), 'clinical note changed');
        foreach (['functional_cognitive_status' => $status, 'clinical_notes' => $notes] as $form => $id) {
            $this->assertShows($http->get($this->baseUrl . self::FORMS . $form . '/new.php', ['query' => ['id' => $id]]), $changed, $form . ' shows the change');
        }
    }
}
