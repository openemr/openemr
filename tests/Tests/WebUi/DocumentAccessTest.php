<?php

/**
 * Opening a document takes document access and the ID of the patient it belongs to. Changing or
 * moving one takes that patient ID too, and moving one or saving its DICOM viewer settings takes
 * document access at write.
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
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\DomCrawler\Crawler;

use function Symfony\Component\String\u;

final class DocumentAccessTest extends TestCase
{
    use PermissionGroupFixtureTrait;
    use SensitiveEncounterFixtureTrait;

    private const CONTROLLER = '/controller.php';
    private const UPLOAD = '/library/ajax/upload.php';
    private const REPORT = '/interface/patient_file/report/custom_report.php';
    private const IMPORT = '/interface/modules/zend_modules/public/carecoordination/import';

    private const CLINICAL_DOCUMENT = __DIR__ . '/../data/Services/Modules/CareCoordination/Model/CcdaServiceDocumentRequestor/ccda-example-response1.xml';

    private const DOCUMENTS = 'Documents (write,addonly optional)';
    private const DEMOGRAPHICS = 'Demographics (write,addonly optional)';
    private const PATIENT_REPORT = 'Patient Report';

    /** Stock category that takes document access. */
    private const MEDICAL_RECORD = '3';
    /** Stock category that takes only demographics access. */
    private const PATIENT_ID_CARD = '5';
    /** Stock category that takes administrator access. */
    private const FHIR_EXPORT = '30';

    private Client $admin;
    private string $adminToken = '';

    protected function setUp(): void
    {
        $this->requireWebserver();
        [$this->admin, $this->adminToken] = $this->signIn('admin', 'pass');
    }

    protected function tearDown(): void
    {
        $this->removePermissionGroups();
    }

    /**
     * Uploads a file to the patient's documents as admin.
     *
     * @return string the document's ID
     */
    private function upload(string $pid, string $category, string $filename, string $contents): string
    {
        $this->admin->post($this->baseUrl . self::UPLOAD, [
            'query' => ['patient_id' => $pid, 'parent_id' => $category, 'csrf_token_form' => $this->adminToken],
            'multipart' => [['name' => 'file', 'filename' => $filename, 'contents' => $contents]],
        ]);
        $id = $this->documentIdFor($pid, $filename);
        $this->assertIsString($id, $filename . ' uploaded');
        return $id;
    }

    /**
     * Finds the document's ID in the patient's document list, as admin sees it.
     */
    private function documentIdFor(string $pid, string $filename): ?string
    {
        $list = (string)$this->admin->get($this->baseUrl . self::CONTROLLER . '?controller=document&action=list&patient_id=' . $pid)->getBody();
        $id = u($list)->match('/' . preg_quote($filename, '/') . '-(\d+)/')[1] ?? null;
        return is_string($id) ? $id : null;
    }

    /**
     * Requests a document action the way the document page's links and forms do.
     *
     * @param array<string, string> $fields
     */
    private function act(Client $http, string $action, string $pid, string $document, array $fields = []): ResponseInterface
    {
        return $http->post(
            $this->baseUrl . self::CONTROLLER . "?controller=document&action=$action&patient_id=$pid&document_id=$document&process=true",
            ['form_params' => $fields],
        );
    }

    private function retrieve(Client $http, string $pid, string $document): ResponseInterface
    {
        return $http->get($this->baseUrl . self::CONTROLLER . "?controller=document&action=retrieve&patient_id=$pid&document_id=$document");
    }

    #[Test]
    public function openingADocumentTakesItsPatientsId(): void
    {
        $pid = $this->addPatient($this->admin, $this->adminToken);
        $other = $this->addPatient($this->admin, $this->adminToken);
        $secret = 'Contents ' . self::letters();
        $document = $this->upload($pid, self::MEDICAL_RECORD, self::letters() . '.txt', $secret);
        $username = $this->addUserHolding($this->admin, $this->adminToken, 'view', [self::DOCUMENTS]);
        [$http] = $this->signIn($username, self::CLINICIAN_PASSWORD);

        $this->assertShows($this->retrieve($http, $pid, $document), $secret, "the patient's ID");
        $this->assertRefused($this->retrieve($http, $other, $document), 403, $secret, "another patient's ID");
        $this->assertRefused($this->retrieve($http, '', $document), 403, $secret, 'an empty patient ID');
        $this->assertRefused($this->retrieve($http, 'x', $document), 403, $secret, 'a patient ID that is not a number');
    }

    /**
     * The category alone would let this user in: it takes only demographics access.
     */
    #[Test]
    public function openingADocumentTakesDocumentAccess(): void
    {
        $pid = $this->addPatient($this->admin, $this->adminToken);
        $secret = 'Contents ' . self::letters();
        $filename = self::letters() . '.txt';
        $document = $this->upload($pid, self::PATIENT_ID_CARD, $filename, $secret);
        $username = $this->addUserHolding($this->admin, $this->adminToken, 'write', [self::DEMOGRAPHICS]);
        [$http] = $this->signIn($username, self::CLINICIAN_PASSWORD);

        $this->assertRefused($this->retrieve($http, $pid, $document), 403, $secret, 'the document');
        $list = $http->get($this->baseUrl . self::CONTROLLER . '?controller=document&action=list&patient_id=' . $pid);
        $this->assertRefused($list, 403, $filename, 'the document list');
    }

    /**
     * @return array<string, array{string, string, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function moves(): array
    {
        return [
            'no document access' => ['write', self::DEMOGRAPHICS, true, false],
            'documents at view' => ['view', self::DOCUMENTS, true, false],
            "documents at write, another patient's ID" => ['write', self::DOCUMENTS, false, false],
            'documents at write' => ['write', self::DOCUMENTS, true, true],
        ];
    }

    #[Test]
    #[DataProvider('moves')]
    public function movingADocumentToAnotherPatientTakesWriteAccessAndItsPatientsId(
        string $returnValue,
        string $permission,
        bool $ownPatientId,
        bool $allowed,
    ): void {
        $pid = $this->addPatient($this->admin, $this->adminToken);
        $destination = $this->addPatient($this->admin, $this->adminToken);
        $filename = self::letters() . '.txt';
        $document = $this->upload($pid, self::MEDICAL_RECORD, $filename, 'Contents');
        $username = $this->addUserHolding($this->admin, $this->adminToken, $returnValue, [$permission]);
        [$http] = $this->signIn($username, self::CLINICIAN_PASSWORD);

        $moved = $this->act($http, 'move', $ownPatientId ? $pid : $destination, $document, [
            'new_category_id' => '',
            'new_patient_id' => $destination,
        ]);

        $this->assertSame($allowed ? 200 : 403, $moved->getStatusCode(), 'move');
        $this->assertSame($allowed ? null : $document, $this->documentIdFor($pid, $filename), "the first patient's list");
        $this->assertSame($allowed ? $document : null, $this->documentIdFor($destination, $filename), "the other patient's list");
    }

    #[Test]
    public function movingADocumentTakesAccessToTheNewCategory(): void
    {
        $pid = $this->addPatient($this->admin, $this->adminToken);
        $secret = 'Contents ' . self::letters();
        $document = $this->upload($pid, self::MEDICAL_RECORD, self::letters() . '.txt', $secret);
        $username = $this->addUserHolding($this->admin, $this->adminToken, 'write', [self::DOCUMENTS]);
        [$http] = $this->signIn($username, self::CLINICIAN_PASSWORD);

        $moved = $this->act($http, 'move', $pid, $document, [
            'new_category_id' => self::FHIR_EXPORT,
            'new_patient_id' => '',
        ]);

        $this->assertSame(403, $moved->getStatusCode(), 'move');
        $this->assertShows($this->retrieve($http, $pid, $document), $secret, 'the document, still in its category');
    }

    /**
     * Documents uploaded before their patient is known belong to patient 0 until they are moved.
     */
    #[Test]
    public function aDocumentWithoutAPatientMovesToOne(): void
    {
        $destination = $this->addPatient($this->admin, $this->adminToken);
        $filename = self::letters() . '.txt';
        $document = $this->upload('00', self::MEDICAL_RECORD, $filename, 'Contents');
        $username = $this->addUserHolding($this->admin, $this->adminToken, 'write', [self::DOCUMENTS]);
        [$http] = $this->signIn($username, self::CLINICIAN_PASSWORD);
        $fields = ['new_category_id' => '', 'new_patient_id' => $destination];
        foreach ([$destination, ''] as $wrong) {
            $this->assertSame(403, $this->act($http, 'move', $wrong, $document, $fields)->getStatusCode(), "patient ID '$wrong'");
        }
        $page = $http->get($this->baseUrl . self::CONTROLLER . '?controller=document&action=view&patient_id=0&document_id=' . $document . '&');
        $form = (new Crawler((string)$page->getBody()))->filterXPath('//form[@name="document_move"]');
        $this->assertCount(1, $form, 'the document page has a move form');

        $moved = $http->post($this->baseUrl . $form->attr('action'), ['form_params' => $fields]);

        $this->assertSame(200, $moved->getStatusCode(), 'move');
        $this->assertSame($document, $this->documentIdFor($destination, $filename), "the patient's list");
    }

    #[Test]
    public function aDocumentThatDoesNotExistDoesNotMove(): void
    {
        $destination = $this->addPatient($this->admin, $this->adminToken);

        $moved = $this->act($this->admin, 'move', '0', '999999999', [
            'new_category_id' => '',
            'new_patient_id' => $destination,
        ]);

        $this->assertSame(403, $moved->getStatusCode(), 'move');
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function changes(): array
    {
        return [
            'rename' => ['update', ['docname' => 'renamed.txt', 'docdate' => '2026-12-01', 'issue_id' => '0']],
            'validate' => ['validate', []],
            'tag to an encounter' => ['tag', ['encounter_id' => '0', 'visit_category_id' => '0']],
            'clear the encounter' => ['clear_encounter_tag', []],
            'tag to a procedure' => ['image_procedure', ['image_procedure_id' => '0', 'procedure_code' => '']],
            'clear the procedure' => ['clear_procedure_tag', []],
            'add a note' => ['note', ['identifier' => 'no', 'note' => 'Fixture note']],
        ];
    }

    /**
     * Reads the page that shows the document, without the version added to its script and style
     * links, which is random in a development installation.
     */
    private function documentPage(Client $http, string $pid, string $document): string
    {
        $page = (string)$http->get(
            $this->baseUrl . self::CONTROLLER . "?controller=document&action=view&patient_id=$pid&doc_id=$document",
        )->getBody();
        return u($page)->replaceMatches('/\?v=\w+/', '')->toString();
    }

    /**
     * @param array<string, string> $fields
     */
    #[Test]
    #[DataProvider('changes')]
    public function changingADocumentTakesItsPatientsId(string $action, array $fields): void
    {
        $pid = $this->addPatient($this->admin, $this->adminToken);
        $other = $this->addPatient($this->admin, $this->adminToken);
        $document = $this->upload($pid, self::MEDICAL_RECORD, self::letters() . '.txt', 'Contents');
        $username = $this->addUserHolding($this->admin, $this->adminToken, 'write', [self::DOCUMENTS]);
        [$http] = $this->signIn($username, self::CLINICIAN_PASSWORD);
        $before = $this->documentPage($http, $pid, $document);
        $this->assertStringContainsString('document_move', $before, 'the document page');
        $fields += ['foreign_id' => $document];

        // The page answers 403 after the change as well, when it goes on to show the document. This
        // message comes only from the check made before it.
        foreach ([$other, ''] as $wrong) {
            $response = $this->act($http, $action, $wrong, $document, $fields);
            $this->assertSame(403, $response->getStatusCode(), "patient ID '$wrong'");
            $this->assertStringContainsString(
                'Not authorized to modify the requested document',
                (string)$response->getBody(),
                "patient ID '$wrong'",
            );
        }
        $this->assertSame($before, $this->documentPage($http, $pid, $document), 'the document page after');
        $allowed = $this->act($http, $action, $pid, $document, $fields);
        if ($action === 'image_procedure') {
            // The fixture patient has no procedure to tag, so this passes the check and then fails.
            $this->assertStringNotContainsString(
                'Not authorized to modify the requested document',
                (string)$allowed->getBody(),
                "its patient's ID",
            );
        } else {
            $this->assertShows($allowed, 'document_move', "its patient's ID");
        }
    }

    /**
     * Changes or reads a document's saved DICOM viewer settings the way the viewer does.
     */
    private function viewerSettings(Client $http, string $token, string $action, string $document, string $data = ''): ResponseInterface
    {
        return $http->post($this->baseUrl . self::UPLOAD, ['form_params' => [
            'csrf_token_form' => $token,
            'action' => $action,
            'doc_id' => $document,
            'json_data' => $data,
        ]]);
    }

    /**
     * @return array<string, array{string, string, bool, bool, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function viewerPermissions(): array
    {
        return [
            'no document access' => ['write', self::DEMOGRAPHICS, true, false, false],
            'documents at view' => ['view', self::DOCUMENTS, true, true, false],
            'documents at write' => ['write', self::DOCUMENTS, true, true, true],
            'no document access, a document without a patient' => ['write', self::DEMOGRAPHICS, false, false, false],
            'documents at write, a document without a patient' => ['write', self::DOCUMENTS, false, true, true],
        ];
    }

    #[Test]
    #[DataProvider('viewerPermissions')]
    public function dicomViewerSettingsTakeDocumentAccess(
        string $returnValue,
        string $permission,
        bool $hasPatient,
        bool $reads,
        bool $saves,
    ): void {
        $pid = $hasPatient ? $this->addPatient($this->admin, $this->adminToken) : '00';
        // The server knows a DICOM file by this marker after the first 128 bytes.
        $image = str_repeat("\0", 128) . 'DICM' . str_repeat("\0", 128);
        $document = $this->upload($pid, self::PATIENT_ID_CARD, self::letters() . '.dcm', $image);
        $original = 'Original ' . self::letters();
        $this->viewerSettings($this->admin, $this->adminToken, 'save', $document, $original);
        $permissions = [self::DEMOGRAPHICS, $permission];
        $username = $this->addUserHolding($this->admin, $this->adminToken, $returnValue, array_values(array_unique($permissions)));
        [$http, $token] = $this->signIn($username, self::CLINICIAN_PASSWORD);

        $read = $this->viewerSettings($http, $token, 'fetch', $document);
        $changed = 'Changed ' . self::letters();
        $save = $this->viewerSettings($http, $token, 'save', $document, $changed);

        if ($reads) {
            $this->assertShows($read, $original, 'read');
            $this->assertStringStartsWith('text/plain', $read->getHeaderLine('Content-Type'), 'not a page');
        } else {
            $this->assertRefused($read, 403, $original, 'read');
        }
        $this->assertSame($saves ? 200 : 403, $save->getStatusCode(), 'save');
        $this->assertShows(
            $this->viewerSettings($this->admin, $this->adminToken, 'fetch', $document),
            $saves ? $changed : $original,
            'the settings after the save',
        );
    }

    #[Test]
    public function aDocumentThatDoesNotExistHasNoViewerSettings(): void
    {
        foreach (['save', 'fetch'] as $action) {
            $response = $this->viewerSettings($this->admin, $this->adminToken, $action, '999999999', 'Settings');
            $this->assertSame(403, $response->getStatusCode(), $action);
        }
    }

    /**
     * An unassigned document can keep something else where the settings are saved: a C-CDA waiting to
     * be imported keeps its validation report there.
     */
    #[Test]
    public function anotherKindOfDocumentWithoutAPatientHasNoViewerSettings(): void
    {
        $document = $this->upload('00', self::MEDICAL_RECORD, self::letters() . '.txt', 'Contents');

        foreach (['save', 'fetch'] as $action) {
            $response = $this->viewerSettings($this->admin, $this->adminToken, $action, $document, 'Settings');
            $this->assertSame(403, $response->getStatusCode(), $action);
        }
    }

    /**
     * The server takes any file with the DICOM marker after the first 128 bytes for a DICOM image,
     * and a C-CDA can have it there in a comment. Once imported, its validation report is where the
     * settings are saved.
     */
    #[Test]
    public function anImportedClinicalDocumentHasNoViewerSettings(): void
    {
        $sample = file_get_contents(self::CLINICAL_DOCUMENT);
        $this->assertIsString($sample);
        $declaration = '<?xml version="1.0" encoding="UTF-8"?>';
        $this->assertStringStartsWith($declaration, $sample);
        $contents = str_pad($declaration . '<!--', 128) . 'DICM-->' . substr($sample, strlen($declaration));
        $document = $this->upload('00', self::MEDICAL_RECORD, self::letters() . '.xml', $contents);
        $before = $this->viewerSettings($this->admin, $this->adminToken, 'fetch', $document);
        $this->assertSame(200, $before->getStatusCode(), 'stored as a DICOM image');

        $import = $this->admin->get($this->baseUrl . self::IMPORT, ['query' => [
            'document_id' => $document, 'csrf_token_form' => $this->adminToken,
        ]]);
        $this->assertSame('{"imported":true}', trim((string)$import->getBody()), 'the import');

        foreach (['save', 'fetch'] as $action) {
            $response = $this->viewerSettings($this->admin, $this->adminToken, $action, $document, 'Settings');
            $this->assertSame(403, $response->getStatusCode(), $action);
        }
    }

    /**
     * The report picks the link by the file's extension. The stock list of upload types has no BMP
     * or TIFF, so both cases upload a PNG, and the second one comes back as a JPEG.
     *
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function reportImages(): array
    {
        return [
            'an image' => ['.png', 'image/png'],
            'a file the server converts to an image' => ['.bmp', 'image/jpeg'],
        ];
    }

    #[Test]
    #[DataProvider('reportImages')]
    public function thePatientReportsImagesOpen(string $extension, string $type): void
    {
        $pid = $this->addPatient($this->admin, $this->adminToken);
        $image = (string)$this->admin->get($this->baseUrl . '/public/images/patient-picture-default.png')->getBody();
        $document = $this->upload($pid, self::MEDICAL_RECORD, self::letters() . $extension, $image);
        $username = $this->addUserHolding(
            $this->admin,
            $this->adminToken,
            'view',
            [self::DEMOGRAPHICS, self::DOCUMENTS, self::PATIENT_REPORT],
        );
        [$http, $token] = $this->signIn($username, self::CLINICIAN_PASSWORD);
        $http->get($this->baseUrl . '/interface/patient_file/summary/demographics.php', ['query' => [
            'set_pid' => $pid, 'csrf_token_form' => $token,
        ]]);

        $report = $http->post($this->baseUrl . self::REPORT, ['form_params' => ['documents' => [$document]]]);

        $images = (new Crawler((string)$report->getBody()))->filterXPath('//img[contains(@src, "document_id=' . $document . '")]');
        $this->assertCount(1, $images, 'the report shows the document');
        $opened = $http->get($this->baseUrl . $images->attr('src'));
        $this->assertSame(200, $opened->getStatusCode(), 'the image opens');
        $this->assertStringContainsString($type, $opened->getHeaderLine('Content-Type'), 'the type the server names');
        $size = getimagesizefromstring((string)$opened->getBody());
        $this->assertIsArray($size, 'the body is an image');
        $this->assertSame($type, $size['mime'], 'the type of the image');
    }
}
