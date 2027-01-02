<?php

/**
 * The layout-based form page opens and saves a form in its own patient's chart, wherever the
 * request says it came from, and a portal document's form from the Portal Dashboard.
 *
 * Setup is HTTP-only (see tests/Tests/WebUi/README.md). The layout and the portal documents are
 * removed after each test.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\WebUi;

use GuzzleHttp\Client;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Utils\Json;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class LayoutFormPageTest extends TestCase
{
    use RegisteredFormFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const PAGE = '/interface/forms/LBF/new.php';
    private const LAYOUT_EDITOR = '/interface/super/edit_layout.php';
    private const DOCUMENTS = '/portal/patient/api/onsitedocument';
    private const FIRST = 'Fixture first text';
    private const CHANGE = 'Fixture changed text';

    private string $layout = '';

    /** @var list<array{string, string}> the patient and id of each portal document added */
    private array $documents = [];

    protected function setUp(): void
    {
        $this->requireWebserver();
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addLayout($admin, $token, 'LBF' . self::letters());
    }

    protected function tearDown(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        foreach ($this->documents as [$pid, $id]) {
            $this->sendDocument($admin, $pid, 'DELETE', '/' . $id);
        }
        if ($this->layout !== '') {
            $this->editLayout($admin, $token, ['formaction' => 'deletegroup', 'deletegroupid' => '1']);
            $this->editLayout($admin, $token, ['formaction' => 'deletegroup', 'deletegroupid' => '']);
        }
    }

    /**
     * @return array<string, array{array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function origins(): array
    {
        return [
            'the encounter page' => [[]],
            'the portal' => [['formOrigin' => '0']],
            'the Portal Dashboard' => [['formOrigin' => '1']],
            'Patient Documents' => [['formOrigin' => '2']],
        ];
    }

    /**
     * @param array<string, string> $origin
     */
    #[Test]
    #[DataProvider('origins')]
    public function aFormOpensAndSavesInItsPatientsChartOnly(array $origin): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $owner = $this->addPatient($admin, $token);
        $encounter = $this->addEncounter($admin, $token, 'normal');
        $id = $this->addForm($admin, $token);

        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $this->assertRefused($this->view($admin, $id, $origin), 404, self::FIRST, "another patient's chart");
        $this->assertRefused($this->save($admin, $token, $id, self::CHANGE, $origin), 404, self::FIRST, "a save in another patient's chart");

        [$noChart, $noChartToken] = $this->signIn('admin', 'pass');
        $this->assertRefused($this->view($noChart, $id, $origin), 404, self::FIRST, 'no chart');
        $this->assertRefused($this->save($noChart, $noChartToken, $id, self::CHANGE, $origin), 404, self::FIRST, 'a save with no chart');

        $this->openEncounter($admin, $token, $owner, $encounter);
        $this->assertHolds($this->view($admin, $id, $origin), self::FIRST, 'the form is unchanged');
        $this->assertSame(200, $this->save($admin, $token, $id, self::CHANGE, $origin)->getStatusCode(), 'the form is changed');
        $this->assertHolds($this->view($admin, $id, $origin), self::CHANGE, 'the change is saved');
    }

    #[Test]
    public function aSaveNeedsTheTokenThePageShows(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $id = $this->addForm($admin, $token);

        $shown = (new Crawler((string)$this->view($admin, $id)->getBody()))->filterXPath('//input[@name="csrf_token_form"]');
        $this->assertSame([$token], $shown->extract(['value']), 'the page posts the token');

        $this->save($admin, '', $id, self::CHANGE);
        $this->assertHolds($this->view($admin, $id), self::FIRST, 'the form is unchanged');
    }

    #[Test]
    public function aFormNeedsTheSensitivityOfItsEncounter(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $high = $this->addEncounter($admin, $token, 'high');
        $id = $this->addForm($admin, $token);
        $normal = $this->addEncounter($admin, $token, 'normal');
        $own = $this->addForm($admin, $token);
        [$clinician, $clinicianToken] = $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
        $this->openEncounter($clinician, $clinicianToken, $pid, $normal);

        $this->assertHolds($this->view($clinician, $own), self::FIRST, 'the form of the open encounter');
        foreach (self::origins() as $name => [$origin]) {
            $this->assertRefused($this->view($clinician, $id, $origin), 403, self::FIRST, $name);
            $this->assertRefused($this->save($clinician, $clinicianToken, $id, self::CHANGE, $origin), 403, self::FIRST, 'a save from ' . $name);
        }

        $this->openEncounter($admin, $token, $pid, $high);
        $this->assertHolds($this->view($admin, $id), self::FIRST, 'the form is unchanged');
    }

    #[Test]
    public function theVisitAFormIsOpenedWithNeedsItsSensitivityToo(): void
    {
        [$admin, $token] = $this->signIn('admin', 'pass');
        $pid = $this->addPatient($admin, $token);
        $high = $this->addEncounter($admin, $token, 'high');
        $normal = $this->addEncounter($admin, $token, 'normal');
        $id = $this->addForm($admin, $token);
        [$clinician, $clinicianToken] = $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
        $this->openEncounter($clinician, $clinicianToken, $pid, $normal);

        $this->assertHolds($this->view($clinician, $id, ['visitid' => $normal]), self::FIRST, 'the open visit');
        foreach (['a saved form' => $id, 'a new form' => '0'] as $name => $form) {
            $this->assertRefused($this->view($clinician, $form, ['visitid' => $high]), 403, self::FIRST, $name);
            $this->assertRefused($this->save($clinician, $clinicianToken, $form, self::CHANGE, ['visitid' => $high]), 403, self::FIRST, 'a save of ' . $name);
        }
        $this->assertHolds($this->view($admin, $id, ['visitid' => $high]), self::FIRST, 'a user with the sensitivity');

        $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $own = $this->addForm($admin, $token);
        $this->assertRefused($this->view($admin, $own, ['visitid' => $normal]), 403, self::FIRST, "another patient's visit");
    }

    #[Test]
    public function aPortalDocumentsFormOpensAndSavesWithoutItsPatientsChart(): void
    {
        $dashboard = ['formOrigin' => '1'];
        [$admin, $token] = $this->signIn('admin', 'pass');
        $owner = $this->addPatient($admin, $token);
        $this->addEncounter($admin, $token, 'normal');
        $id = $this->addForm($admin, $token);
        $document = $this->addDocument($admin, $owner, $id);

        [$noChart, $noChartToken] = $this->signIn('admin', 'pass');
        $this->assertHolds($this->view($noChart, $id, $dashboard), self::FIRST, 'no chart');
        $this->assertSame(200, $this->save($noChart, $noChartToken, $id, self::CHANGE, $dashboard)->getStatusCode(), 'a save with no chart');
        $this->assertHolds($this->view($noChart, $id, $dashboard), self::CHANGE, 'the change is saved');
        foreach ([[], ['formOrigin' => '0']] as $origin) {
            $this->assertRefused($this->view($noChart, $id, $origin), 404, self::CHANGE, 'not from the Portal Dashboard');
        }

        [$clinician] = $this->signIn($this->addClinician($admin, $token), self::CLINICIAN_PASSWORD);
        $this->assertRefused($this->view($clinician, $id, $dashboard), 404, self::CHANGE, 'a user without the portal permission');

        $locked = $this->sendDocument($admin, $owner, 'PUT', '/' . $document, ['denialReason' => 'Locked']);
        $this->assertSame(200, $locked->getStatusCode(), 'the document is locked');
        $this->assertRefused($this->save($noChart, $noChartToken, $id, self::FIRST, $dashboard), 403, self::CHANGE, 'a save of a locked document');
        $this->assertHolds($this->view($noChart, $id, $dashboard), self::CHANGE, 'the locked form is unchanged');
    }

    /**
     * Adds a layout with one text field.
     */
    private function addLayout(Client $admin, string $token, string $layout): void
    {
        $admin->post($this->baseUrl . '/interface/super/edit_layout_props.php', ['form_params' => [
            'csrf_token_form' => $token,
            'form_submit' => '1',
            'form_form_id' => $layout,
            'form_title' => 'Fixture ' . $layout,
            'form_subtitle' => '',
            'form_mapping' => 'Clinical',
            'form_seq' => '0',
            'form_activity' => '1',
            'form_repeats' => '0',
            'form_columns' => '4',
            'form_size' => '9',
            'form_issue' => '',
            'form_aco' => '',
            'form_init_open' => '1',
        ]]);
        $this->layout = $layout;
        $this->editLayout($admin, $token, ['formaction' => 'addgroup', 'newgroupname' => 'Fixture', 'newgroupparent' => '']);
        $this->editLayout($admin, $token, [
            'formaction' => 'addfield',
            'newid' => 'note',
            'newtitle' => 'Note',
            'newsource' => '',
            'newdatatype' => '2',
            'newfieldgroupid' => '1',
            'newseq' => '10',
            'newuor' => '1',
            'newlengthWidth' => '20',
            'newlengthHeight' => '1',
            'newtitlecols' => '1',
            'newdatacols' => '1',
            'newdefault' => '',
            'newcodes' => '',
            'newdesc' => '',
            'newmaxSize' => '255',
            'newlistid' => '',
            'newbackuplistid' => '',
        ]);
    }

    /**
     * @param array<string, string> $fields
     */
    private function editLayout(Client $admin, string $token, array $fields): void
    {
        $edited = $admin->post($this->baseUrl . self::LAYOUT_EDITOR, [
            'query' => ['layout_id' => $this->layout],
            'form_params' => $fields + ['csrf_token_form' => $token, 'layout_id' => $this->layout],
        ]);
        $this->assertSame(200, $edited->getStatusCode(), 'layout edited: ' . $fields['formaction']);
    }

    /**
     * Adds a form to admin's session encounter and returns its id.
     */
    private function addForm(Client $admin, string $token): string
    {
        $this->assertSame(200, $this->save($admin, $token, '0', self::FIRST)->getStatusCode(), 'the form is added');
        return $this->formId($admin, $this->layout);
    }

    /**
     * @param array<string, string> $origin
     */
    private function view(Client $http, string $id, array $origin = []): ResponseInterface
    {
        return $http->get($this->baseUrl . self::PAGE, ['query' => ['formname' => $this->layout, 'id' => $id] + $origin]);
    }

    /**
     * @param array<string, string> $origin
     */
    private function save(Client $http, string $token, string $id, string $note, array $origin = []): ResponseInterface
    {
        return $http->post($this->baseUrl . self::PAGE, [
            'query' => ['formname' => $this->layout, 'id' => $id] + $origin,
            'form_params' => ['csrf_token_form' => $token, 'bn_save' => 'Save', 'form_note' => $note, 'from_issue_form' => ''],
        ]);
    }

    private function assertHolds(ResponseInterface $page, string $note, string $what): void
    {
        $this->assertSame(200, $page->getStatusCode(), $what);
        $field = (new Crawler((string)$page->getBody()))->filterXPath('//input[@name="form_note"]');
        $this->assertSame([$note], $field->extract(['value']), $what);
    }

    /**
     * Adds a portal document that holds the patient's form, as the document page saves one.
     *
     * @return string the document's id
     */
    private function addDocument(Client $admin, string $pid, string $formId): string
    {
        $frame = self::PAGE . '?' . QueryString::build([
            'formname' => $this->layout, 'formOrigin' => 0, 'id' => 0, 'isPortal' => 1,
        ]);
        $saved = $this->sendDocument($admin, $pid, 'POST', '', [
            'pid' => $pid,
            'facility' => 0,
            'provider' => 1,
            'encounter' => $formId,
            'createDate' => '2026-12-01 10:00:00',
            'docType' => 'Fixture document',
            'patientSignedStatus' => 0,
            'patientSignedTime' => '',
            'authorizeSignedTime' => '',
            'acceptSignedStatus' => 0,
            'authorizingSignator' => '',
            'reviewDate' => '',
            'denialReason' => 'New',
            'authorizedSignature' => '',
            'patientSignature' => '',
            'fileName' => 'Fixture document',
            'filePath' => '3', // "Hipaa Document", which ships with every install
            'templateData' => Json::encode([['name' => 'encounterForm', 'value' => $frame]]),
            'version' => 'New',
        ]);
        $document = Json::decode((string)$saved->getBody());
        $this->assertIsArray($document, 'the document is added');
        $id = $document['id'] ?? null;
        $this->assertTrue(is_int($id) || is_string($id), 'the document has an id');
        $this->documents[] = [$pid, (string)$id];
        return (string)$id;
    }

    /**
     * Calls the portal's document API as staff, with the token the patient's documents page shows.
     *
     * @param ?array<string, mixed> $body
     */
    private function sendDocument(Client $admin, string $pid, string $method, string $path, ?array $body = null): ResponseInterface
    {
        $page = (string)$admin->get($this->baseUrl . '/portal/patient/onsitedocuments', ['query' => ['pid' => $pid, 'user' => '1']])->getBody();
        $token = u($page)->match('/window\.portalApiCsrfToken = "([0-9a-f]+)"/')[1] ?? null;
        $this->assertIsString($token, 'the documents page shows its token');
        return $admin->request($method, $this->baseUrl . self::DOCUMENTS . $path, [
            'headers' => ['X-CSRF-Token' => $token],
        ] + ($body === null ? [] : ['json' => $body]));
    }
}
