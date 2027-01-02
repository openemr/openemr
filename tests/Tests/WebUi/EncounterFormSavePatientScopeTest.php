<?php

/**
 * The Ankle Injury, Bronchitis and Eye Exam pages save only forms, and the Eye Exam pages show and
 * save only issues, of the patient open in the user's session. Given another patient's id, the
 * saved record keeps its values and stays with its patient.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md). The patients and forms it adds cannot be
 * deleted over HTTP, so they are left behind.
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class EncounterFormSavePatientScopeTest extends TestCase
{
    use SensitiveEncounterFixtureTrait;

    private const EYE_SAVE = '/interface/forms/eye_mag/save.php';

    protected function setUp(): void
    {
        $this->requireWebserver();
    }

    /**
     * @return array<string, array{string, string, string}> directory, title and a free-text field
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function simpleForms(): array
    {
        return [
            'ankle injury' => ['ankleinjury', 'Ankle Evaluation Form', 'ankle_plan'],
            'bronchitis' => ['bronchitis', 'Bronchitis Form', 'bronchitis_treatment'],
        ];
    }

    #[DataProvider('simpleForms')]
    public function testSavesOnlyTheOpenPatientsForm(string $directory, string $title, string $field): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->installForm($admin, $token, $directory, $title);
        $owner = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $text = 'Fixture ' . self::letters();
        $this->saveForm($admin, $token, $directory, ['mode' => 'new', 'id' => ''], $field, $text);
        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        $id = u($summary)->match('/id="' . $directory . '~(\d+)"/')[1] ?? null;
        self::assertIsString($id, 'the encounter lists the form');
        self::assertStringContainsString($text, $this->viewForm($admin, $directory, $id));

        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $overwrite = 'Fixture ' . self::letters();
        $refused = $this->saveForm($admin, $token, $directory, ['mode' => 'update', 'id' => $id], $field, $overwrite);
        self::assertSame(404, $refused->getStatusCode(), 'saving the form of another patient');
        $missing = $this->saveForm($admin, $token, $directory, ['mode' => 'update', 'id' => ''], $field, $overwrite);
        self::assertSame(404, $missing->getStatusCode(), 'updating without a form id');

        $this->openEncounter($admin, $token, $owner, $encounter);
        self::assertStringContainsString($text, $this->viewForm($admin, $directory, $id), 'the form keeps its text and patient');
        $changed = 'Fixture ' . self::letters();
        $this->saveForm($admin, $token, $directory, ['mode' => 'update', 'id' => $id], $field, $changed);
        self::assertStringContainsString($changed, $this->viewForm($admin, $directory, $id), "the open patient's form is saved");
    }

    public function testEyeExamSavesOnlyTheOpenPatientsFormAndIssues(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $owner = $this->addPatient($admin, $token);
        $ownerEncounter = $this->addEncounter($admin, $token, 'normal');
        $form = $this->addEyeExam($admin);
        $comment = 'Fixture ' . self::letters();
        $this->saveReviewOfSystems($admin, $ownerEncounter, $form, $comment);
        $title = 'Fixture ' . self::letters();
        $listed = $this->eyePost($admin, $ownerEncounter, $form, self::issueFields($title));
        self::assertStringContainsString($title, $listed, 'issue added');
        $ownerPage = $this->eyePage($admin, $owner, $ownerEncounter, $form);
        self::assertStringContainsString($comment, $ownerPage, 'review of systems saved');
        $issue = u($listed)->match('/"title":"' . $title . '"[^{}]*?"issue":"?(\d+)/')[1] ?? null;
        self::assertIsString($issue, 'issue id listed: ' . $listed);

        $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $overwrite = 'Fixture ' . self::letters();
        $refused = $this->saveReviewOfSystems($admin, $encounter, $form, $overwrite);
        self::assertSame(404, $refused->getStatusCode(), 'saving the eye exam of another patient');
        $locked = $admin->post($this->baseUrl . self::EYE_SAVE . '?mode=update', ['form_params' => [
            'encounter' => $encounter, 'form_id' => $form, 'acquire_lock' => '1', 'uniqueID' => '1',
        ]]);
        self::assertSame(404, $locked->getStatusCode(), 'locking the eye exam of another patient');
        $closed = $this->releaseEyeExam($admin, $encounter, $form, '2');
        self::assertSame(200, $closed->getStatusCode(), 'a page that lost the lock may close');

        $ownForm = $this->addEyeExam($admin);
        $this->eyePost($admin, $encounter, $ownForm, ['issue' => $issue] + self::issueFields($overwrite));
        $admin->post($this->baseUrl . self::EYE_SAVE . '?mode=update', ['form_params' => [
            'encounter' => $encounter, 'form_id' => $ownForm, 'uniqueID' => '1', 'LOCKEDBY' => '1', 'ownership' => '1',
            'action' => 'code_PMSFH', 'issue' => $issue, 'code' => $overwrite,
        ]]);
        // The issue popup sends no form_id when it deletes.
        $kept = $admin->post($this->baseUrl . self::EYE_SAVE . '?PMSFH_save=1&mode=update&form_save=1', [
            'form_params' => ['issue' => $issue, 'deletion' => '1', 'PMSFH' => '1'],
        ]);
        self::assertSame(404, $kept->getStatusCode(), 'deleting the issue of another patient');
        $drawn = $this->saveDrawing($admin, $token, $encounter, $form);
        self::assertSame(404, $drawn->getStatusCode(), 'saving a drawing from the eye exam of another patient');
        $drawn = $this->saveDrawing($admin, $token, $encounter, $ownForm);
        self::assertSame(200, $drawn->getStatusCode(), "saving a drawing from the open patient's eye exam");

        $this->openEncounter($admin, $token, $owner, $ownerEncounter);
        $second = ['uniqueID' => '3', 'ownership' => '3'];
        self::assertSame('Code 400', $this->eyePost($admin, $ownerEncounter, $form, $second), 'the lock stays with the page that holds it');
        $page = $this->eyePage($admin, $owner, $ownerEncounter, $form);
        self::assertStringContainsString($comment, $page, 'the exam keeps its text');
        self::assertStringContainsString($title, $page, 'the issue keeps its title');
        self::assertStringNotContainsString($overwrite, $page, 'nothing is overwritten');
        $history = (string)$this->saveReviewOfSystems($admin, $ownerEncounter, $form, $comment)->getBody();
        self::assertStringContainsString($title, $history, 'the issue is listed');
        self::assertStringNotContainsString($overwrite, $history, 'the issue keeps its diagnosis');
        $taken = $admin->post($this->baseUrl . self::EYE_SAVE . '?mode=update', ['form_params' => [
            'encounter' => $ownerEncounter, 'form_id' => $form, 'acquire_lock' => '1', 'uniqueID' => '1',
        ]]);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} [\d:]+$/', (string)$taken->getBody(), 'taking the lock returns its date');
        $code = 'Fixture ' . self::letters();
        $admin->post($this->baseUrl . self::EYE_SAVE . '?mode=update', ['form_params' => [
            'encounter' => $ownerEncounter, 'form_id' => $form, 'uniqueID' => '1', 'LOCKEDBY' => '1', 'ownership' => '1',
            'action' => 'code_PMSFH', 'issue' => $issue, 'code' => $code,
        ]]);
        $coded = (string)$this->saveReviewOfSystems($admin, $ownerEncounter, $form, $comment)->getBody();
        self::assertStringContainsString($code, $coded, "the open patient's issue is coded");
        $relisted = $this->eyePost($admin, $ownerEncounter, $form, ['issue' => $issue, 'deletion' => '1', 'form_type' => 'POH']);
        self::assertStringNotContainsString($title, $relisted, "the open patient's issue is deleted");

        $this->addPatient($admin, $token);
        $this->releaseEyeExam($admin, $this->addEncounter($admin, $token, 'normal'), $form, '1');
        $this->openEncounter($admin, $token, $owner, $ownerEncounter);
        self::assertNotSame('Code 400', $this->eyePost($admin, $ownerEncounter, $form, $second), 'a closing page releases its lock after another chart opens');
    }

    public function testEyeExamIssuePopupShowsOnlyTheOpenPatientsIssue(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $owner = $this->addPatient($admin, $token);
        $ownerEncounter = $this->addEncounter($admin, $token, 'normal');
        $form = $this->addEyeExam($admin);
        $title = 'Fixture ' . self::letters();
        $listed = $this->eyePost($admin, $ownerEncounter, $form, self::issueFields($title));
        $issue = u($listed)->match('/"title":"' . $title . '"[^{}]*?"issue":"?(\d+)/')[1] ?? null;
        self::assertIsString($issue, 'issue id listed: ' . $listed);

        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $ownForm = $this->addEyeExam($admin);
        $this->assertRefused($this->issuePopup($admin, $ownForm, $issue), 404, $title, 'the issue of another patient');
        self::assertSame(200, $this->issuePopup($admin, $ownForm, '')->getStatusCode(), 'the popup opens for a new issue');

        $this->openEncounter($admin, $token, $owner, $ownerEncounter);
        $this->assertShows($this->issuePopup($admin, $form, $issue), $title, "the open patient's issue");
    }

    public function testDispensedPrescriptionKeepsItsVisit(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $form = $this->addEyeExam($admin);
        $prescriptions = $this->baseUrl . '/interface/forms/eye_mag/SpectacleRx.php';
        $page = new Crawler((string)$admin->get($prescriptions, ['query' => [
            'REFTYPE' => 'MR', 'rx_type' => '0', 'encounter' => $encounter, 'form_id' => $form,
        ]])->getBody());
        $id = $page->filterXPath('//form[@id="Spectacle"]//input[@name="id"]')->attr('value');
        self::assertIsString($id);
        self::assertMatchesRegularExpression('/^\d+$/', $id, 'prescription dispensed');
        $history = fn(): string => (new Crawler((string)$admin->get($prescriptions, ['query' => ['dispensed' => '1']])->getBody()))
            ->filterXPath('//*[@id="RXID_' . $id . '"]')->html();
        $visitRow = '/Visit Date:\s*<\/td>\s*<td>([^<]+)</';
        $visit = u($history())->match($visitRow)[1] ?? null;
        self::assertIsString($visit, 'the history shows the visit date');

        $saved = $admin->post($prescriptions . '?mode=update', ['form_params' => [
            'csrf_token_form' => $token, 'id' => $id, 'ODSPH' => '+1.75', 'REFDATE' => '2001-02-03 00:00:00', 'encounter' => '1',
        ]]);

        self::assertSame(200, $saved->getStatusCode());
        self::assertStringContainsString('+1.75', $history(), 'the lens values are saved');
        self::assertSame($visit, u($history())->match($visitRow)[1] ?? null, 'the visit date stays');
    }

    /**
     * A link that names a patient opens that chart: the switch is logged as a chart view, and the
     * exam it leads to opens.
     */
    public function testEyeExamLinkOpensThePatientsChart(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $owner = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $form = $this->addEyeExam($admin);
        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $views = $this->chartViews($admin, $token, $owner);

        $opened = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/load_form.php', ['query' => [
            'formname' => 'eye_mag', 'pid' => $owner, 'encounter' => $encounter, 'csrf_token_form' => $token,
        ]])->getBody();

        self::assertStringContainsString('id=' . $form, $opened, 'the link leads to the existing exam');
        self::assertSame($views + 1, $this->chartViews($admin, $token, $owner), 'the chart view is logged');
        $this->eyePage($admin, $owner, $encounter, $form);
    }

    /**
     * A link opens only an encounter that the patient has and the user may open. Given another one,
     * the open chart stays open and no exam is added.
     */
    public function testEyeExamLinkOpensOnlyAnEncounterTheUserMayOpen(): void
    {
        [$admin, $adminToken] = $this->signIn('admin', 'pass');
        $clinician = $this->addClinician($admin, $adminToken);
        $openPatient = $this->addPatient($admin, $adminToken);
        $openEncounter = $this->addEncounter($admin, $adminToken, 'normal');
        $other = $this->addPatient($admin, $adminToken);
        $high = $this->addEncounter($admin, $adminToken, 'high');

        [$http, $token] = $this->signIn($clinician, self::CLINICIAN_PASSWORD);
        $this->openEncounter($http, $token, $openPatient, $openEncounter);
        $views = $this->chartViews($admin, $adminToken, $other);
        $refused = $this->eyeExamLink($http, $token, $other, $high);
        $this->assertRefused($refused, 403, 'view_form.php', 'a link to a high-sensitivity encounter');
        self::assertSame($views, $this->chartViews($admin, $adminToken, $other), 'the chart does not open');

        $this->openEncounter($admin, $adminToken, $openPatient, $openEncounter);
        $mismatched = $this->eyeExamLink($admin, $adminToken, $other, $openEncounter);
        $this->assertRefused($mismatched, 403, 'view_form.php', "a link to another patient's encounter");

        $this->openEncounter($admin, $adminToken, $other, $high);
        $summary = (string)$admin->get($this->baseUrl . '/interface/patient_file/encounter/forms.php')->getBody();
        self::assertStringContainsString('newpatient', $summary, 'the encounter summary opens');
        self::assertStringNotContainsString('eye_mag~', $summary, 'no exam is added to the encounter');
        $opened = (string)$this->eyeExamLink($admin, $adminToken, $openPatient, $openEncounter)->getBody();
        self::assertStringContainsString('view_form.php', $opened, 'a link to an encounter the user may open');
    }

    /**
     * Follows an Eye Exam link to the form's own page, without the form loader in front of it.
     */
    private function eyeExamLink(Client $http, string $token, string $pid, string $encounter): ResponseInterface
    {
        return $http->get($this->baseUrl . '/interface/forms/eye_mag/new.php', ['query' => [
            'pid' => $pid, 'encounter' => $encounter, 'csrf_token_form' => $token,
        ]]);
    }

    /**
     * Counts today's chart views of the patient in the Logs Viewer.
     */
    private function chartViews(Client $admin, string $token, string $pid): int
    {
        $log = (string)$admin->get($this->baseUrl . '/interface/logview/logview.php', ['query' => [
            'csrf_token_form' => $token, 'show' => 'show', 'sortby' => '', 'direction' => 'asc',
            'form_patient' => 'Fixture', 'form_pid' => $pid, 'eventname' => 'view', 'type_event' => '',
        ]])->getBody();
        return (new Crawler($log))->filterXPath('//tr[td[2][normalize-space()="view"] and td[7][normalize-space()="' . $pid . '"]]')->count();
    }

    private function issuePopup(Client $http, string $form, string $issue): ResponseInterface
    {
        return $http->get($this->baseUrl . '/interface/forms/eye_mag/a_issue.php', ['query' => [
            'form_type' => 'POH', 'form_id' => $form, 'uniqueID' => '1', 'issue' => $issue,
        ]]);
    }

    /**
     * Registers a form that ships unregistered and installs its tables, as the Forms Administration
     * page does, unless that has been done already.
     */
    private function installForm(Client $admin, string $token, string $directory, string $title): void
    {
        $formsAdmin = $this->baseUrl . '/interface/forms_admin/forms_admin.php';
        $row = '/<span class=.text.>(\d+)<\/span>\s*<\/td>\s*<td>\s*' . preg_quote($title, '/') . '/';
        $page = (string)$admin->get($formsAdmin)->getBody();
        if (u($page)->match($row) === []) {
            $page = (string)$admin->get($formsAdmin, ['query' => [
                'method' => 'register', 'name' => $directory, 'csrf_token_form' => $token,
            ]])->getBody();
        }
        $id = u($page)->match($row)[1] ?? null;
        self::assertIsString($id, $title . ' registered');
        if (str_contains($page, 'id=' . $id . '&method=install_db')) {
            $admin->get($formsAdmin, ['query' => ['id' => $id, 'method' => 'install_db', 'csrf_token_form' => $token]]);
        }
    }

    /**
     * Posts the form's own page with this text in one field and every other field empty.
     *
     * @param array{mode: string, id: string} $query
     */
    private function saveForm(Client $http, string $token, string $directory, array $query, string $field, string $text): ResponseInterface
    {
        $page = (string)$http->get($this->baseUrl . '/interface/forms/' . $directory . '/new.php')->getBody();
        $fields = [];
        foreach ((new Crawler($page))->filterXPath('//input[@name] | //textarea[@name] | //select[@name]')->extract(['name']) as $name) {
            self::assertIsString($name);
            $fields[$name] = '';
        }
        self::assertArrayHasKey($field, $fields, 'the form has the field');
        return $http->post($this->baseUrl . '/interface/forms/' . $directory . '/save.php', [
            'query' => $query,
            'form_params' => [$field => $text, 'csrf_token_form' => $token] + $fields,
        ]);
    }

    private function viewForm(Client $http, string $directory, string $id): string
    {
        return (string)$http->get($this->baseUrl . '/interface/forms/' . $directory . '/view.php', ['query' => ['id' => $id]])->getBody();
    }

    /**
     * Adds an eye exam to the session encounter and returns its form id.
     */
    private function addEyeExam(Client $http): string
    {
        $created = (string)$http->get($this->baseUrl . '/interface/patient_file/encounter/load_form.php', [
            'query' => ['formname' => 'eye_mag'],
        ])->getBody();
        $id = u($created)->match('/view_form\.php\?formname=eye_mag&(?:amp;)?id=(\d+)/')[1] ?? null;
        self::assertIsString($id, 'eye exam added: ' . $created);
        return $id;
    }

    private function eyePage(Client $http, string $pid, string $encounter, string $form): string
    {
        $response = $http->get($this->baseUrl . '/interface/patient_file/encounter/view_form.php', ['query' => [
            'formname' => 'eye_mag', 'id' => $form, 'pid' => $pid, 'encounter' => $encounter,
        ]]);
        self::assertSame(200, $response->getStatusCode());
        return (string)$response->getBody();
    }

    private function saveReviewOfSystems(Client $http, string $encounter, string $form, string $comment): ResponseInterface
    {
        $fields = array_fill_keys(['GENERAL', 'HEENT', 'CV', 'PULM', 'GI', 'GU', 'DERM', 'NEURO', 'PSYCH', 'MUSCULO', 'IMMUNO', 'ENDOCRINE'], '');
        $posted = ['ROSCOMMENTS' => $comment];
        foreach ($fields as $name => $value) {
            $posted['ROS' . $name] = $value;
        }
        return $http->post($this->baseUrl . self::EYE_SAVE . '?PMSFH_save=1&mode=update', [
            'form_params' => $posted + ['encounter' => $encounter, 'form_id' => $form, 'form_type' => 'ROS', 'uniqueID' => '1', 'LOCKEDBY' => '1', 'ownership' => '1'],
        ]);
    }

    /**
     * Saves a drawing the way submit_canvas() does, naming the form only in the query string.
     */
    private function saveDrawing(Client $http, string $token, string $encounter, string $form): ResponseInterface
    {
        return $http->post($this->baseUrl . self::EYE_SAVE, [
            'query' => ['id' => $form, 'canvas' => 'RETINA'],
            'form_params' => [
                'imgBase64' => 'data:image/jpeg;base64,/9j/2Q==',
                'zone' => 'RETINA',
                'encounter' => $encounter,
                'csrf_token_form' => $token,
            ],
        ]);
    }

    /**
     * Releases the eye exam the way a closing page does, sending the lock that page holds.
     */
    private function releaseEyeExam(Client $http, string $encounter, string $form, string $lock): ResponseInterface
    {
        return $http->post($this->baseUrl . self::EYE_SAVE . '?mode=update', ['form_params' => [
            'action' => 'unlock', 'unlock' => '1', 'encounter' => $encounter, 'form_id' => $form, 'LOCKEDBY' => $lock,
        ]]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function eyePost(Client $http, string $encounter, string $form, array $fields): string
    {
        $response = $http->post($this->baseUrl . self::EYE_SAVE . '?PMSFH_save=1&mode=update', [
            'form_params' => $fields + ['encounter' => $encounter, 'form_id' => $form, 'uniqueID' => '1', 'LOCKEDBY' => '1', 'ownership' => '1'],
        ]);
        self::assertSame(200, $response->getStatusCode());
        return (string)$response->getBody();
    }

    /**
     * @return array<string, string>
     */
    private static function issueFields(string $title): array
    {
        return array_fill_keys([
            'form_comments', 'form_begin', 'form_end', 'form_return', 'form_diagnosis', 'form_occur', 'form_classification',
            'form_referredby', 'form_destination', 'form_reaction',
        ], '') + ['form_type' => 'POH', 'form_title' => $title, 'form_save' => '1'];
    }
}
