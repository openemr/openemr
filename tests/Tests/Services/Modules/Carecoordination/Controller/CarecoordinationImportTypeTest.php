<?php

/**
 * The C-CDA import stages the documents it can read. An older CCD (C32) or a CCR is saved, not staged, and listed.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\CarecoordinationController;
use Carecoordination\Model\CarecoordinationTable;
use Document;
use Documents\Controller\DocumentsController;
use Documents\Model\DocumentsTable;
use Documents\Plugin\Documents;
use Laminas\Http\Response;
use Laminas\Mvc\MvcEvent;
use Laminas\Router\RouteMatch;
use Laminas\Stdlib\Parameters;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\Cda\ClinicalDocumentType;
use OpenEMR\Services\Cda\UnimportedClinicalDocumentService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

final class CarecoordinationImportTypeTest extends TestCase
{
    private const CCDA = __DIR__ . '/../../../../data/Services/Modules/CareCoordination/Model/CcdaServiceDocumentRequestor/ccda-example-response1.xml';
    private const C32_TEMPLATE = '<templateId root="2.16.840.1.113883.3.88.11.32.1"/>';
    private const SAVED_REPORT = '{"xsd":["from an earlier import"]}';
    private const SESSION_KEYS = ['authUser', 'authUserID', 'authProvider', 'csrf_private_key'];

    /** @var list<int> */
    private array $documentIds = [];

    /** @var array<string, mixed> */
    private array $savedSession = [];

    protected function setUp(): void
    {
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (self::SESSION_KEYS as $key) {
            if ($session->has($key)) {
                $this->savedSession[$key] = $session->get($key);
            }
        }
        $session->set('authUser', 'admin');
        $session->set('authUserID', 1);
        $session->set('authProvider', 'Default');
        CsrfUtils::setupCsrfKey($session);
    }

    /** Removes the documents, their files and anything staged from them. */
    protected function tearDown(): void
    {
        foreach ($this->documentIds as $id) {
            $path = substr((new Document($id))->get_url() ?? '', strlen('file://'));
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM audit_details WHERE audit_master_id IN (SELECT audit_master_id FROM documents WHERE id = ?)',
                [$id]
            );
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM audit_master WHERE id IN (SELECT audit_master_id FROM documents WHERE id = ?)',
                [$id]
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$id]);
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$id]);
            if (is_file($path)) {
                unlink($path);
            }
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (self::SESSION_KEYS as $key) {
            // An empty value isn't the same as none: later tests check whether there is a CSRF key.
            $session->remove($key);
        }
        foreach ($this->savedSession as $key => $value) {
            $session->set($key, $value);
        }
    }

    #[Test]
    #[DataProvider('unreadableProvider')]
    public function savesAndListsADocumentItCannotRead(string $content, string $category): void
    {
        $id = $this->storeDocument($content);

        $this->assertFalse($this->import($id));

        $this->assertSame(['category' => $category, 'imported' => 0, 'staged' => 0], $this->documentState($id));
        $this->assertContains($id, $this->listedIds());
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unreadableProvider(): array
    {
        return [
            'C32' => ['<ClinicalDocument xmlns="urn:hl7-org:v3">' . self::C32_TEMPLATE . '</ClinicalDocument>', 'CCD'],
            'CCR' => ['<ccr:ContinuityOfCareRecord xmlns:ccr="urn:astm-org:CCR"/>', 'CCR'],
        ];
    }

    #[Test]
    #[DataProvider('extraTemplateProvider')]
    public function stagesACcda(string $extraTemplate): void
    {
        $content = file_get_contents(self::CCDA);
        $this->assertIsString($content);
        $position = strpos($content, '<templateId');
        $this->assertIsInt($position);
        $id = $this->storeDocument(substr_replace($content, $extraTemplate, $position, 0));

        $this->assertTrue($this->import($id));

        $this->assertSame(['category' => 'CCDA', 'imported' => 1, 'staged' => 1], $this->documentState($id));
        $this->assertNotContains($id, $this->listedIds());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function extraTemplateProvider(): array
    {
        return [
            'C-CDA' => [''],
            'C-CDA that claims C32 too' => [self::C32_TEMPLATE],
            'C-CDA with a line break that the import repairs' => ['<br>'],
        ];
    }

    /** File names can identify a patient, so the list is no way around the category's permissions. */
    #[Test]
    public function listsOnlyDocumentsTheUserMayOpen(): void
    {
        $id = $this->storeDocument('<ContinuityOfCareRecord/>');
        $this->import($id);
        $this->assertContains($id, $this->listedIds());

        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', 'no-such-user');

        $this->assertNotContains($id, $this->listedIds());
    }

    /** With no category to file it in, the document goes where the import screen finds it each time. */
    #[Test]
    public function keepsADocumentListedWhenItsCategoryIsMissing(): void
    {
        $service = new UnimportedClinicalDocumentService(new NullLogger());
        $id = $this->storeDocument('<ContinuityOfCareRecord/>', 'application/xml');
        QueryUtils::sqlStatementThrowException("UPDATE categories SET name = 'CCR renamed by test' WHERE name = 'CCR'", []);
        try {
            $service->file($id, ClinicalDocumentType::Ccr);
            $this->assertSame(1, $service->categoryIdFor(ClinicalDocumentType::Ccr));
            $listed = $this->listedIds($service);

            // A later visit starts over: the scan finds the document again, and filing it lists it again.
            $found = Documents::fetchXmlDocuments();
            $laterService = new UnimportedClinicalDocumentService(new NullLogger());
            $laterService->file($id, ClinicalDocumentType::Ccr);
            $listedLater = $this->listedIds($laterService);
        } finally {
            QueryUtils::sqlStatementThrowException("UPDATE categories SET name = 'CCR' WHERE name = 'CCR renamed by test'", []);
        }
        $this->assertContains($id, $listed);
        $this->assertContains(['doc_id' => $id, 'doc_type' => ClinicalDocumentType::Ccr, 'is_readable' => true], $found);
        $this->assertContains($id, $listedLater);

        $service->file($id, ClinicalDocumentType::Ccr);
        $this->assertSame('CCR', $this->documentState($id)['category']);
    }

    /** The next visit to the import screen has to find the document again, whichever XML type it was uploaded as. */
    #[Test]
    public function scansTheRootCategoryForBothXmlTypes(): void
    {
        $service = new UnimportedClinicalDocumentService(new NullLogger());
        $id = $this->storeDocument('<ContinuityOfCareRecord/>', 'application/xml');
        QueryUtils::sqlStatementThrowException('UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?', [$id]);

        $this->assertContains(['doc_id' => $id, 'doc_type' => ClinicalDocumentType::Ccr, 'is_readable' => true], Documents::fetchXmlDocuments());

        $service->file($id, ClinicalDocumentType::Ccr);
        $this->assertContains($id, $this->listedIds());
    }

    /**
     * One broken file must not take the import screen down with it on every visit. It stays in its category, since
     * another one could let more people open it.
     */
    #[Test]
    #[DataProvider('brokenCcdaProvider')]
    public function keepsACcdaItCannotReadListed(string $content, string $mimeType): void
    {
        $id = $this->storeDocument($content, $mimeType);

        $this->assertFalse($this->import($id));

        $this->assertSame(['category' => 'CCDA', 'imported' => 0, 'staged' => 0], $this->documentState($id));
        $types = $this->listedTypes();
        $this->assertArrayHasKey($id, $types);
        $this->assertNull($types[$id]);
    }

    /**
     * @return array<string, array{string, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function brokenCcdaProvider(): array
    {
        $start = '<ClinicalDocument xmlns="urn:hl7-org:v3"><templateId root="2.16.840.1.113883.10.20.22.1.2"/>';
        $sections = '<component><structuredBody><component><section><templateId>text</templateId></section></component><component><section><templateId>text</templateId></section></component></structuredBody></component>';
        return [
            'broken XML' => [$start . '<component>', 'text/xml'],
            'broken XML as application/xml' => [$start . '<component>', 'application/xml'],
            'nothing left after the import removes line breaks' => ['<br/>', 'text/xml'],
            'no body' => [$start . '</ClinicalDocument>', 'text/xml'],
            'no body, as application/xml' => [$start . '</ClinicalDocument>', 'application/xml'],
            'not a clinical document' => ['<Bundle xmlns="http://hl7.org/fhir"><type value="document"/></Bundle>', 'text/xml'],
            'no body, and claims C32 too' => [$start . self::C32_TEMPLATE . '</ClinicalDocument>', 'text/xml'],
            'text in place of a template ID' => [$start . $sections . '</ClinicalDocument>', 'text/xml'],
        ];
    }

    /** One in the root category is reported by the scan, or by the import that the scan hands it to. */
    #[Test]
    public function reportsABrokenDocumentInTheRootCategory(): void
    {
        $id = $this->storeDocument('<ClinicalDocument xmlns="urn:hl7-org:v3"><component>', 'application/xml');
        QueryUtils::sqlStatementThrowException('UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?', [$id]);
        $service = new UnimportedClinicalDocumentService(new NullLogger());
        $this->assertNotContains($id, $this->listedIds($service));

        $this->assertContains(['doc_id' => $id, 'doc_type' => null, 'is_readable' => false], Documents::fetchXmlDocuments());
        $this->assertFalse($this->import($id));
        $service->reportUnreadable($id);

        $this->assertSame(1, $this->categoryId($id));
        $this->assertContains($id, $this->listedIds($service));
    }

    /** The type is recognized from the first elements, so a file can be broken further down and still have one. */
    #[Test]
    #[DataProvider('brokenLaterProvider')]
    public function listsAnOlderDocumentThatBreaksFurtherDownAsNotValid(string $content, ClinicalDocumentType $type): void
    {
        $this->assertSame($type, ClinicalDocumentType::tryFromContent($content));
        $id = $this->storeDocument($content);

        $this->assertFalse($this->import($id));

        $this->assertSame(0, $this->documentState($id)['imported']);
        $this->assertSame('CCDA', $this->documentState($id)['category']);
        $types = $this->listedTypes();
        $this->assertArrayHasKey($id, $types);
        $this->assertNull($types[$id]);
    }

    /**
     * @return array<string, array{string, ClinicalDocumentType}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function brokenLaterProvider(): array
    {
        return [
            'C32' => [
                '<ClinicalDocument xmlns="urn:hl7-org:v3">' . self::C32_TEMPLATE . str_repeat('<title>Summary</title>', 5000) . '<component><section></component></ClinicalDocument>',
                ClinicalDocumentType::LegacyCcd,
            ],
            'CCR' => ['<ContinuityOfCareRecord>' . str_repeat('<Body>text</Body>', 5000) . '<Body><Problems></Body></ContinuityOfCareRecord>', ClinicalDocumentType::Ccr],
        ];
    }

    /** The screens that reviewed these are gone, so this list is the only place that still shows them. */
    #[Test]
    #[DataProvider('retiredImportProvider')]
    public function listsAnImportTheRetiredScreensLeftWaiting(int $auditType, ClinicalDocumentType $type): void
    {
        $id = $this->storeDocument('<ContinuityOfCareRecord/>');
        $auditId = QueryUtils::sqlInsert(
            "INSERT INTO audit_master SET pid = 0, user_id = 0, approval_status = 1, modified_time = NOW(), ip_address = '127.0.0.1', type = ?",
            [$auditType]
        );
        QueryUtils::sqlStatementThrowException('UPDATE documents SET imported = 1, audit_master_id = ? WHERE id = ?', [$auditId, $id]);

        $this->assertSame($type->value, $this->listedTypes()[$id] ?? 'not listed');

        QueryUtils::sqlStatementThrowException('UPDATE audit_master SET approval_status = 2 WHERE id = ?', [$auditId]);
        $this->assertNotContains($id, $this->listedIds());
    }

    /**
     * @return array<string, array{int, ClinicalDocumentType}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function retiredImportProvider(): array
    {
        return [
            'CCR' => [11, ClinicalDocumentType::Ccr],
            'CCD' => [13, ClinicalDocumentType::LegacyCcd],
        ];
    }

    /** A script in XML that the browser shows as it is would run with the user's session. */
    #[Test]
    #[DataProvider('viewerProvider')]
    public function showsOnlyXmlThatHasAStylesheet(string $content, string $mimeType, string $category, bool $isShown): void
    {
        $id = $this->storeDocument($content, $mimeType);
        QueryUtils::sqlStatementThrowException(
            'UPDATE categories_to_documents SET category_id = (SELECT MIN(id) FROM categories WHERE name = ?) WHERE document_id = ?',
            [$category, $id]
        );

        $response = $this->openInViewer($id);

        $headers = $response->getHeaders()->toString();
        if ($isShown) {
            $this->assertStringContainsString('Content-Type: text/html', $headers);
            $this->assertStringContainsString('Content-Disposition: inline', $headers);
            return;
        }
        $this->assertStringContainsString("Content-Type: $mimeType", $headers);
        $this->assertStringContainsString('Content-Disposition: attachment', $headers);
        $this->assertSame($content, $response->getContent());
    }

    /**
     * @return array<string, array{string, string, string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function viewerProvider(): array
    {
        $ccr = '<ContinuityOfCareRecord xmlns="urn:astm-org:CCR"/>';
        $script = '<note><script xmlns="http://www.w3.org/1999/xhtml">alert(1)</script></note>';
        return [
            'CCR' => [$ccr, 'text/xml', 'CCR', true],
            'CCR as application/xml' => [$ccr, 'application/xml', 'CCR', true],
            'broken CCR' => ['<ContinuityOfCareRecord><Body>', 'text/xml', 'CCR', false],
            'broken CCR as application/xml' => ['<ContinuityOfCareRecord><Body>', 'application/xml', 'CCR', false],
            'outside the clinical categories' => [$script, 'text/xml', 'Medical Record', false],
            'application/xml outside the clinical categories' => [$script, 'application/xml', 'Medical Record', false],
        ];
    }

    /** The import takes over text/xml documents in the root category only, as it always has. */
    #[Test]
    public function scanLeavesOtherApplicationXmlDocumentsAlone(): void
    {
        $content = '<ClinicalDocument xmlns="urn:hl7-org:v3"><templateId root="2.16.840.1.113883.10.20.22.1.2"/></ClinicalDocument>';
        $ids = [];
        foreach (['text/xml', 'application/xml'] as $mimeType) {
            $ids[$mimeType] = $this->storeDocument($content, $mimeType);
            QueryUtils::sqlStatementThrowException('UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?', [$ids[$mimeType]]);
        }

        $scanned = array_column(Documents::fetchXmlDocuments(), 'doc_id');

        $this->assertContains($ids['text/xml'], $scanned);
        $this->assertNotContains($ids['application/xml'], $scanned);
    }

    #[Test]
    #[DataProvider('unidentifiedProvider')]
    public function scanTellsBrokenXmlFromOtherXml(string $content, bool $isReadable): void
    {
        $id = $this->storeDocument($content);
        QueryUtils::sqlStatementThrowException('UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?', [$id]);

        $this->assertContains(['doc_id' => $id, 'doc_type' => null, 'is_readable' => $isReadable], Documents::fetchXmlDocuments());
    }

    /**
     * @return array<string, array{string, bool}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unidentifiedProvider(): array
    {
        return [
            'not clinical' => ['<note/>', true],
            'broken before the first element' => ['<ClinicalDocument', false],
        ];
    }

    /** The import screen lists the document instead of failing when its file is gone from the disk. */
    #[Test]
    public function scanReportsADocumentWhoseFileIsMissing(): void
    {
        $id = $this->storeDocument('<ContinuityOfCareRecord/>');
        QueryUtils::sqlStatementThrowException('UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?', [$id]);
        $path = substr((new Document($id))->get_url() ?? '', strlen('file://'));
        $this->assertFileExists($path);
        unlink($path);

        $this->assertSame('', Documents::getDocument($id));
        $this->assertContains(['doc_id' => $id, 'doc_type' => null, 'is_readable' => false], Documents::fetchXmlDocuments());

        $service = new UnimportedClinicalDocumentService(new NullLogger());
        $service->reportUnreadable($id);
        $this->assertContains($id, $this->listedIds($service));
    }

    /** Reading a document the user may not open ends the request, so the scan has to pass over it. */
    #[Test]
    public function scanSkipsDeletedDocumentsAndThoseTheUserMayNotOpen(): void
    {
        $id = $this->storeDocument('<ContinuityOfCareRecord/>', 'application/xml');
        QueryUtils::sqlStatementThrowException('UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?', [$id]);
        $this->assertContains($id, array_column(Documents::fetchXmlDocuments(), 'doc_id'));

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $session->set('authUser', 'no-such-user');
        $this->assertNotContains($id, array_column(Documents::fetchXmlDocuments(), 'doc_id'));

        $session->set('authUser', 'admin');
        QueryUtils::sqlStatementThrowException('UPDATE documents SET deleted = 1 WHERE id = ?', [$id]);
        $this->assertNotContains($id, array_column(Documents::fetchXmlDocuments(), 'doc_id'));
    }

    /**
     * Each category limits who can open a document, so filing one in several must not lift those limits.
     *
     * @param list<string> $categories
     */
    #[Test]
    #[DataProvider('severalCategoriesProvider')]
    public function keepsAndListsADocumentInSeveralCategories(array $categories): void
    {
        $id = $this->storeDocument('<ContinuityOfCareRecord/>');
        QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$id]);
        foreach ($categories as $category) {
            QueryUtils::sqlStatementThrowException(
                <<<'SQL'
                INSERT INTO categories_to_documents (category_id, document_id)
                SELECT
                    MIN(id),
                    ?
                FROM categories
                WHERE name = ?
                SQL,
                [$id, $category]
            );
        }

        $service = new UnimportedClinicalDocumentService(new NullLogger());
        $service->file($id, ClinicalDocumentType::Ccr);

        $this->assertSame('CCR', array_column($service->listForCurrentUser(), 'type', 'document_id')[$id] ?? null);
        $this->assertEqualsCanonicalizing(
            $categories,
            array_column(QueryUtils::fetchRecords(
                'SELECT c.name FROM categories_to_documents AS cd INNER JOIN categories AS c ON cd.category_id = c.id WHERE cd.document_id = ?',
                [$id]
            ), 'name')
        );
    }

    /**
     * @return array<string, array{list<string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function severalCategoriesProvider(): array
    {
        return [
            'waiting in the root category' => [['Categories', 'Medical Record']],
            'in its own category already' => [['Categories', 'CCR']],
            'saved by an upload' => [['CCDA', 'Medical Record']],
            'in its own category and an upload' => [['CCR', 'CCDA']],
        ];
    }

    #[Test]
    public function leavesADocumentThatWasGivenToAPatient(): void
    {
        $id = $this->storeDocument('<ContinuityOfCareRecord/>');
        QueryUtils::sqlStatementThrowException('UPDATE documents SET foreign_id = 1 WHERE id = ?', [$id]);

        (new UnimportedClinicalDocumentService(new NullLogger()))->file($id, ClinicalDocumentType::Ccr);

        $this->assertSame('CCDA', $this->documentState($id)['category']);
    }

    /** Saves an unassigned document in the CCDA category, as the upload does. */
    private function storeDocument(string $content, string $mimeType = 'text/xml'): int
    {
        $categoryId = QueryUtils::fetchSingleValue("SELECT id FROM categories WHERE name = 'CCDA'", 'id');
        $this->assertIsNumeric($categoryId);
        $document = new Document();
        $this->assertSame('', $document->createDocument('0', (int) $categoryId, 'fixture-import-type.xml', $mimeType, $content));
        $id = $document->get_id();
        $this->assertIsNumeric($id);
        $this->documentIds[] = (int) $id;
        return (int) $id;
    }

    /** Someone else can change a document after the import screen lists it, while an earlier one or this one imports. */
    #[Test]
    #[DataProvider('noLongerWaitingProvider')]
    public function skipsADocumentThatStoppedWaitingWhileItWasParsed(string $change): void
    {
        $id = $this->storeCcdaInRoot();
        $before = $this->countStaged();
        $table = new class ($change) extends CarecoordinationTable {
            public function __construct(private readonly string $change)
            {
                parent::__construct();
            }

            /**
             * @param mixed $xml_content
             * @param mixed $doc_id
             */
            public function importCore($xml_content, $doc_id = null): void
            {
                parent::importCore($xml_content, $doc_id);
                QueryUtils::sqlStatementThrowException('UPDATE documents SET ' . $this->change . ' WHERE id = ?', [$doc_id]);
            }
        };

        $this->assertFalse($this->import($id, $table));

        $this->assertSame(1, $this->categoryId($id));
        $this->assertSame($before, $this->countStaged());
        $this->assertSame(self::SAVED_REPORT, $this->validationReport($id));
        $this->assertNotContains($id, $this->listedIds());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function noLongerWaitingProvider(): array
    {
        return [
            'given to a patient' => ['foreign_id = 990653'],
            'deleted' => ['deleted = 1'],
            'imported by someone else' => ['imported = 1'],
        ];
    }

    #[Test]
    public function importsADocumentOnlyOnce(): void
    {
        $id = $this->storeCcdaInRoot();
        $this->assertTrue($this->import($id));
        $this->assertSame(['category' => 'CCDA', 'imported' => 1, 'staged' => 1], $this->documentState($id));
        $this->assertNotSame(self::SAVED_REPORT, $this->validationReport($id));
        $before = $this->countStaged();

        $this->assertFalse($this->import($id));

        $this->assertSame($before, $this->countStaged());
    }

    /**
     * Documents can load a document before an import stages it, and save a change to it after.
     *
     * @param \Closure(Document): mixed $change
     * @param array<string, int|string> $saved
     */
    #[Test]
    #[DataProvider('olderCopyProvider')]
    public function staysImportedWhenChangedFromAnOlderCopy(\Closure $change, array $saved): void
    {
        $id = $this->storeCcdaInRoot();
        $olderCopy = new Document($id);
        $this->assertTrue($this->import($id));

        $change($olderCopy);

        $this->assertSame(['category' => 'CCDA', 'imported' => 1, 'staged' => 1], $this->documentState($id));
        $row = QueryUtils::querySingleRow('SELECT foreign_id, name, encounter_id, encounter_check, hash FROM documents WHERE id = ?', [$id]);
        $this->assertIsArray($row);
        $this->assertEquals($saved, array_intersect_key($row, $saved));
    }

    /**
     * @return array<string, array{\Closure(Document): mixed, array<string, int|string>}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function olderCopyProvider(): array
    {
        return [
            'given to a patient' => [static fn(Document $d): bool => $d->change_patient(990653), ['foreign_id' => 990653]],
            'renamed' => [static fn(Document $d) => $d->rename('renamed.xml'), ['name' => 'renamed.xml']],
            'tagged to an encounter' => [
                static fn(Document $d) => $d->tagToEncounter(990654, true),
                ['encounter_id' => 990654, 'encounter_check' => 1],
            ],
            'given a hash' => [static fn(Document $d) => $d->saveHash('abc123'), ['hash' => 'abc123']],
        ];
    }

    /** The document must not stay claimed, or the import screen would never offer it again. */
    #[Test]
    public function leavesTheDocumentWaitingWhenStagingFails(): void
    {
        $id = $this->storeCcdaInRoot();
        $before = $this->countStaged();
        $table = new class extends CarecoordinationTable {
            /**
             * @param mixed $document_id
             * @param mixed $audit_master_id
             * @param mixed $audit_master_approval_status
             * @param mixed $documentationOf
             */
            public function update_document_table($document_id, $audit_master_id, $audit_master_approval_status, $documentationOf): void
            {
                throw new \RuntimeException('staging failed');
            }
        };

        try {
            $this->import($id, $table);
            $this->fail('The failure must reach the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('staging failed', $e->getMessage());
        }

        $this->assertSame(1, $this->categoryId($id));
        $this->assertSame(0, $this->documentState($id)['imported']);
        $this->assertSame($before, $this->countStaged());
        $this->assertSame(self::SAVED_REPORT, $this->validationReport($id));
    }

    private function storeCcdaInRoot(): int
    {
        $content = file_get_contents(self::CCDA);
        $this->assertIsString($content);
        $id = $this->storeDocument($content);
        QueryUtils::sqlStatementThrowException('UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?', [$id]);
        QueryUtils::sqlStatementThrowException('UPDATE documents SET document_data = ? WHERE id = ?', [self::SAVED_REPORT, $id]);
        return $id;
    }

    private function validationReport(int $documentId): mixed
    {
        return QueryUtils::fetchSingleValue('SELECT document_data FROM documents WHERE id = ?', 'document_data', [$documentId]);
    }

    /** @return array{mixed, mixed} how many documents and values are staged */
    private function countStaged(): array
    {
        return [
            QueryUtils::fetchSingleValue('SELECT COUNT(*) AS total FROM audit_master', 'total'),
            QueryUtils::fetchSingleValue('SELECT COUNT(*) AS total FROM audit_details', 'total'),
        ];
    }

    /** Opens a document with the link that the import screen shows. */
    private function openInViewer(int $documentId): Response
    {
        $controller = new DocumentsController(new DocumentsTable());
        $event = new MvcEvent();
        $event->setRouteMatch(new RouteMatch(['id' => (string) $documentId]));
        $controller->setEvent($event);
        $response = $controller->retrieveAction();
        $this->assertInstanceOf(Response::class, $response);
        return $response;
    }

    private function categoryId(int $documentId): int
    {
        $id = QueryUtils::fetchSingleValue('SELECT category_id FROM categories_to_documents WHERE document_id = ?', 'category_id', [$documentId]);
        $this->assertIsNumeric($id);
        return (int) $id;
    }

    /** Runs the import action for a document and returns what it reports. */
    private function import(int $documentId, CarecoordinationTable $table = new CarecoordinationTable()): mixed
    {
        $controller = new CarecoordinationController(
            $table,
            new DocumentsController(new DocumentsTable())
        );
        $controller->getRequest()->setQuery(new Parameters([
            'document_id' => (string) $documentId,
            'csrf_token_form' => CsrfUtils::collectCsrfToken(SessionWrapperFactory::getInstance()->getActiveSession()),
        ]));
        return $controller->importAction()->getVariable('imported');
    }

    /** @return array{category: mixed, imported: int, staged: int} */
    private function documentState(int $id): array
    {
        $row = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT
                c.name,
                d.imported,
                (
                    SELECT COUNT(*) FROM audit_master AS am
                    WHERE am.id = d.audit_master_id AND am.type = '12'
                ) AS staged
            FROM documents AS d
            INNER JOIN categories_to_documents AS cd ON d.id = cd.document_id
            INNER JOIN categories AS c ON cd.category_id = c.id
            WHERE d.id = ?
            SQL,
            [$id]
        );
        $this->assertIsArray($row);
        $this->assertIsNumeric($row['imported']);
        $this->assertIsNumeric($row['staged']);
        return ['category' => $row['name'], 'imported' => (int) $row['imported'], 'staged' => (int) $row['staged']];
    }

    /** @return array<int, ?string> the type each listed document is shown with, by document id */
    private function listedTypes(?UnimportedClinicalDocumentService $service = null): array
    {
        $service ??= new UnimportedClinicalDocumentService(new NullLogger());
        return array_column($service->listForCurrentUser(), 'type', 'document_id');
    }

    /** @return list<int> */
    private function listedIds(?UnimportedClinicalDocumentService $service = null): array
    {
        $service ??= new UnimportedClinicalDocumentService(new NullLogger());
        return array_column($service->listForCurrentUser(), 'document_id');
    }
}
