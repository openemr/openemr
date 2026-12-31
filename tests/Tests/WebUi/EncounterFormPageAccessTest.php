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
        $summary = (string)$admin->get($this->baseUrl . self::SUMMARY)->getBody();
        $id = u($summary)->match('/id="dictation~(\d+)"/')[1] ?? null;
        $this->assertIsString($id, 'the encounter lists the dictation');
        return $id;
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
}
