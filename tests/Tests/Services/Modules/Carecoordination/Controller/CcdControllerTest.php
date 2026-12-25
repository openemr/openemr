<?php

/**
 * Covers which documents the CCD import action accepts, and what it changes when it refuses one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Modules\CareCoordination\Controller;

use Carecoordination\Controller\CcdController;
use Carecoordination\Model\CarecoordinationTable;
use Carecoordination\Model\CcdTable;
use Document;
use Documents\Controller\DocumentsController;
use Documents\Model\DocumentsTable;
use Documents\Plugin\Documents;
use Laminas\Stdlib\Parameters;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Services\Cda\UnassignedDocumentImport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Filesystem\Filesystem;

final class CcdControllerTest extends TestCase
{
    private const CCD = <<<'XML'
        <?xml version="1.0"?>
        <ClinicalDocument>
          <templateId root="2.16.840.1.113883.3.88.11.32.1"/>
          <recordTarget><patientRole>
            <id extension="ccd-1"/>
            <addr>
              <streetAddressLine>1 Main St</streetAddressLine>
              <city>Springfield</city><state>MA</state><postalCode>01101</postalCode>
            </addr>
            <telecom value="tel:555-0100"/>
            <patient>
              <name><given>Ccd</given><given>Q</given><family>Importtest</family></name>
              <administrativeGenderCode displayName="Female"/>
              <birthTime value="19800101"/>
            </patient>
          </patientRole></recordTarget>
        </ClinicalDocument>
        XML;

    private const SESSION_KEYS = ['authUser', 'authUserID', 'authProvider', 'csrf_private_key'];

    /** @var list<int> */
    private array $documentIds = [];

    /** @var array<string, mixed> */
    private array $savedSession = [];

    private mixed $savedRemoteAddr = null;

    protected function setUp(): void
    {
        // The staging row stores the client address, which the command line doesn't have.
        $this->savedRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach (self::SESSION_KEYS as $key) {
            $this->savedSession[$key] = $session->get($key);
        }
        $session->set('authUser', 'admin');
        $session->set('authUserID', 1);
        $session->set('authProvider', 'Default');
        CsrfUtils::setupCsrfKey($session);
    }

    protected function tearDown(): void
    {
        foreach ($this->documentIds as $id) {
            $row = $this->documentRow($id);
            if ($row['audit_master_id'] > 0) {
                QueryUtils::sqlStatementThrowException('DELETE FROM audit_details WHERE audit_master_id = ?', [$row['audit_master_id']]);
                QueryUtils::sqlStatementThrowException('DELETE FROM audit_master WHERE id = ?', [$row['audit_master_id']]);
            }
            $path = substr((string) (new Document($id))->get_url(), strlen('file://'));
            (new Filesystem())->remove($path);
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$id]);
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$id]);
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        foreach ($this->savedSession as $key => $value) {
            if ($value === null) {
                $session->remove($key);
            } else {
                $session->set($key, $value);
            }
        }
        $_SERVER['REMOTE_ADDR'] = $this->savedRemoteAddr;
        if ($this->savedRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        }
    }

    #[Test]
    public function stagesAnUnassignedDocumentAndMovesItToTheCcdCategory(): void
    {
        $id = $this->storeDocument(self::CCD);

        self::assertSame(200, $this->import(['document_id' => (string) $id]));

        $row = $this->documentRow($id);
        self::assertSame($this->categoryId('CCD'), $row['category_id']);
        self::assertSame(1, $row['imported']);
        self::assertGreaterThan(0, $row['audit_master_id']);
    }

    #[Test]
    public function refusesARequestWithoutAValidFormToken(): void
    {
        $id = $this->storeDocument(self::CCD);

        foreach ([null, '', 'wrong', ['nested']] as $token) {
            self::assertSame(403, $this->import(['document_id' => (string) $id, 'csrf_token_form' => $token]));
            $this->assertUntouched($id, 'Medical Record');
        }
    }

    #[Test]
    public function refusesADocumentAssignedToAPatient(): void
    {
        $id = $this->storeDocument(self::CCD, patientId: '424242');

        self::assertSame(403, $this->import(['document_id' => (string) $id]));
        $this->assertUntouched($id, 'Medical Record');
    }

    #[Test]
    public function refusesADocumentThatWasAlreadyImported(): void
    {
        $id = $this->storeDocument(self::CCD);
        self::assertSame(200, $this->import(['document_id' => (string) $id]));
        $before = $this->documentRow($id);

        self::assertSame(403, $this->import(['document_id' => (string) $id]));

        self::assertSame($before, $this->documentRow($id));
    }

    #[Test]
    public function refusesADocumentInACategoryTheUserCannotRead(): void
    {
        $id = $this->storeDocument(self::CCD, category: 'FHIR Export Document');
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $session->set('authUser', 'noaclusertest');
        $session->set('authUserID', 999999);

        self::assertSame(403, $this->import(['document_id' => (string) $id]));
        $this->assertUntouched($id, 'FHIR Export Document');
    }

    #[Test]
    public function refusesAUserWhoCannotReadTheCcdCategory(): void
    {
        $id = $this->storeDocument(self::CCD);
        $source = $this->categoryId('Medical Record');
        $sourceAco = QueryUtils::fetchSingleValue('SELECT aco_spec FROM categories WHERE id = ?', 'aco_spec', [$source]);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $session->set('authUser', 'noaclusertest');
        $session->set('authUserID', 999999);
        // Anyone can read a category that names no permission, so only the CCD category refuses this user.
        QueryUtils::sqlStatementThrowException('UPDATE categories SET aco_spec = ? WHERE id = ?', ['', $source]);
        try {
            $status = $this->import(['document_id' => (string) $id]);
        } finally {
            QueryUtils::sqlStatementThrowException('UPDATE categories SET aco_spec = ? WHERE id = ?', [$sourceAco, $source]);
        }

        self::assertSame(403, $status);
        $this->assertUntouched($id, 'Medical Record');
    }

    #[Test]
    public function refusesADeletedDocument(): void
    {
        $id = $this->storeDocument(self::CCD);
        QueryUtils::sqlStatementThrowException('UPDATE documents SET deleted = 1 WHERE id = ?', [$id]);

        self::assertSame(403, $this->import(['document_id' => (string) $id]));
        $this->assertUntouched($id, 'Medical Record');
    }

    #[Test]
    public function refusesADocumentWithNoCategory(): void
    {
        $id = $this->storeDocument(self::CCD);
        QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$id]);

        self::assertSame(403, $this->import(['document_id' => (string) $id]));
        self::assertSame(['category_id' => 0, 'imported' => 0, 'audit_master_id' => 0], $this->documentRow($id));
    }

    #[Test]
    #[DataProvider('unusableIdProvider')]
    public function refusesAnIdThatNamesNoDocument(mixed $documentId): void
    {
        self::assertSame(403, $this->import(['document_id' => $documentId]));
    }

    /**
     * @return array<string, array{mixed}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function unusableIdProvider(): array
    {
        return [
            'missing' => [null],
            'empty' => [''],
            'zero' => ['0'],
            'not a number' => ['12abc'],
            'array' => [['1']],
            'no such document' => ['2147483647'],
        ];
    }

    #[Test]
    public function leavesADocumentThatCannotBeStagedInItsCategory(): void
    {
        $id = $this->storeDocument(self::CCD);
        $ccdTable = $this->createStub(CcdTable::class);
        $ccdTable->method('import')->willThrowException(new \RuntimeException('not stageable'));

        $message = null;
        try {
            $this->import(['document_id' => (string) $id], $ccdTable);
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        self::assertSame('not stageable', $message);
        $this->assertUntouched($id, 'Medical Record');
    }

    #[Test]
    public function keepsNothingStagedWhenTheCategoryMoveFails(): void
    {
        $id = $this->storeDocument(self::CCD);
        // Moving both rows to the CCD category gives the table a duplicate key.
        (new DocumentsTable())->insertDocumentCategory($this->categoryId('CCD'), $id);

        $failed = false;
        try {
            $this->import(['document_id' => (string) $id]);
        } catch (SqlQueryException) {
            $failed = true;
        }
        self::assertTrue($failed);

        $row = $this->documentRow($id);
        self::assertSame(0, $row['imported']);
        self::assertSame(0, $row['audit_master_id']);
        self::assertEqualsCanonicalizing(
            [$this->categoryId('CCD'), $this->categoryId('Medical Record')],
            QueryUtils::fetchTableColumn('SELECT category_id FROM categories_to_documents WHERE document_id = ?', 'category_id', [$id]),
        );
    }

    #[Test]
    public function reportsASavedImportAsStagedWhenTheAuditWriteFails(): void
    {
        $id = $this->storeDocument(self::CCD);
        $failure = new \RuntimeException('no audit connection');
        $auditLogger = $this->createStub(EventAuditLogger::class);
        $auditLogger->method('newEvent')->willThrowException($failure);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('error')->with(
            'Document import saved but not audited',
            [
                'event' => 'ccd-import',
                'user' => 'admin',
                'provider' => 'Default',
                'comment' => "doc_id=$id",
                'exception' => $failure,
            ],
        );
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $read = static fn(int $documentId): \Closure => static function (): void {
        };
        $import = new UnassignedDocumentImport('CCD', 'ccd-import', $read, $session, $auditLogger, $logger);

        self::assertNull($import->import(CsrfUtils::collectCsrfToken($session), $id));
        self::assertSame($this->categoryId('CCD'), $this->documentRow($id)['category_id']);
    }

    /** @param list<string> $changes statements that each take the document id */
    #[Test]
    #[DataProvider('concurrentChangeProvider')]
    public function refusesADocumentThatChangesWhileItIsBeingRead(array $changes, string $refusal): void
    {
        $id = $this->storeDocument(self::CCD);
        $staged = false;
        $read = static function (int $documentId) use ($changes, &$staged): \Closure {
            foreach ($changes as $change) {
                QueryUtils::sqlStatementThrowException($change, [$documentId]);
            }
            return static function () use (&$staged): void {
                $staged = true;
            };
        };
        $auditLogger = $this->createMock(EventAuditLogger::class);
        $auditLogger->expects($this->never())->method('newEvent');
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $logger = $this->createStub(LoggerInterface::class);
        $import = new UnassignedDocumentImport('CCD', 'ccd-import', $read, $session, $auditLogger, $logger);

        self::assertSame($refusal, $import->import(CsrfUtils::collectCsrfToken($session), $id));
        self::assertFalse($staged);
        self::assertNotSame($this->categoryId('CCD'), $this->documentRow($id)['category_id']);
    }

    /**
     * @return array<string, array{list<string>, string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function concurrentChangeProvider(): array
    {
        return [
            'deleted' => [
                [
                    'UPDATE documents SET deleted = 1 WHERE id = ?',
                    'DELETE FROM categories_to_documents WHERE document_id = ?',
                ],
                'document not found',
            ],
            'removed from its category' => [
                ['DELETE FROM categories_to_documents WHERE document_id = ?'],
                'document has no category',
            ],
            'assigned to a patient' => [
                ['UPDATE documents SET foreign_id = 424242 WHERE id = ?'],
                'document already assigned to a patient',
            ],
            'moved to another category' => [
                ['UPDATE categories_to_documents SET category_id = 1 WHERE document_id = ?'],
                'document moved to another category during the import',
            ],
        ];
    }

    #[Test]
    public function openingTheImportPageStagesWaitingDocuments(): void
    {
        if (Documents::fetchXmlDocuments() !== []) {
            // @codeCoverageIgnoreStart
            // Defensive: only a developer's database has other documents waiting, and this would import them.
            self::markTestSkipped('Other documents are waiting to be imported.');
            // @codeCoverageIgnoreEnd
        }
        // The batch import looks for new uploads in the root category.
        $id = $this->storeDocument(self::CCD, category: 'Categories');

        $this->controller()->uploadAction();

        $row = $this->documentRow($id);
        self::assertSame($this->categoryId('CCD'), $row['category_id']);
        self::assertSame(1, $row['imported']);
        self::assertGreaterThan(0, $row['audit_master_id']);
    }

    #[Test]
    public function importsTheOtherWaitingDocumentsWhenSomeFail(): void
    {
        if (Documents::fetchXmlDocuments() !== []) {
            // @codeCoverageIgnoreStart
            // Defensive: only a developer's database has other documents waiting, and this would import them.
            self::markTestSkipped('Other documents are waiting to be imported.');
            // @codeCoverageIgnoreEnd
        }
        $unmovable = $this->storeDocument(self::CCD, category: 'Categories');
        // Moving both rows to the CCD category gives the table a duplicate key.
        (new DocumentsTable())->insertDocumentCategory($this->categoryId('CCD'), $unmovable);
        $unreadable = $this->storeDocument(str_replace('</ClinicalDocument>', '', self::CCD), category: 'Categories');
        $missing = $this->storeDocument(self::CCD, category: 'Categories');
        (new Filesystem())->remove(substr((string) (new Document($missing))->get_url(), strlen('file://')));
        $misshapen = $this->storeDocument(
            '<ClinicalDocument><templateId root="2.16.840.1.113883.3.88.11.32.1"/><recordTarget>text</recordTarget></ClinicalDocument>',
            category: 'Categories',
        );
        $good = $this->storeDocument(self::CCD, category: 'Categories');

        $view = $this->controller()->uploadAction();

        self::assertEqualsCanonicalizing([$unmovable, $unreadable, $missing, $misshapen], $view->getVariable('failedIds'));
        foreach ([$unmovable, $unreadable, $missing, $misshapen] as $id) {
            $row = $this->documentRow($id);
            self::assertSame(0, $row['imported']);
            self::assertSame(0, $row['audit_master_id']);
        }
        self::assertEqualsCanonicalizing(
            [$this->categoryId('CCD'), $this->categoryId('Categories')],
            QueryUtils::fetchTableColumn('SELECT category_id FROM categories_to_documents WHERE document_id = ?', 'category_id', [$unmovable]),
        );
        self::assertSame($this->categoryId('CCD'), $this->documentRow($good)['category_id']);
        self::assertSame(1, $this->documentRow($good)['imported']);
    }

    #[Test]
    public function keepsAWaitingDocumentWaitingWhenThereIsNoCcdCategory(): void
    {
        if (Documents::fetchXmlDocuments() !== []) {
            // @codeCoverageIgnoreStart
            // Defensive: only a developer's database has other documents waiting, and this would import them.
            self::markTestSkipped('Other documents are waiting to be imported.');
            // @codeCoverageIgnoreEnd
        }
        $id = $this->storeDocument(self::CCD, category: 'Categories');
        $ccdCategoryId = $this->categoryId('CCD');
        // The page itself looks the category up, so keep that answer and change only the stored name.
        $table = $this->createPartialMock(CarecoordinationTable::class, ['fetch_cat_id']);
        $table->expects($this->once())->method('fetch_cat_id')->willReturn([['id' => $ccdCategoryId]]);
        QueryUtils::sqlStatementThrowException('UPDATE categories SET name = ? WHERE id = ?', ['CCD renamed', $ccdCategoryId]);
        try {
            $view = $this->controller(carecoordinationTable: $table)->uploadAction();
        } finally {
            QueryUtils::sqlStatementThrowException('UPDATE categories SET name = ? WHERE id = ?', ['CCD', $ccdCategoryId]);
        }

        self::assertSame([$id], $view->getVariable('failedIds'));
        $this->assertUntouched($id, 'Categories');
    }

    #[Test]
    public function stagesNothingWhenTheStoredFileIsMissing(): void
    {
        $id = $this->storeDocument(self::CCD);
        (new Filesystem())->remove(substr((string) (new Document($id))->get_url(), strlen('file://')));

        $message = null;
        try {
            $this->import(['document_id' => (string) $id]);
        } catch (\RuntimeException $e) {
            $message = $e->getMessage();
        }
        self::assertSame('Stored document is missing or empty', $message);
        $this->assertUntouched($id, 'Medical Record');
    }

    #[Test]
    public function stagesAnUploadedFileInTheCcdCategory(): void
    {
        // A document the same user stored in the same second must not be taken for the upload.
        $other = $this->storeDocument(self::CCD);

        self::assertSame([200, 1], $this->upload(self::CCD));

        $this->assertUntouched($other, 'Medical Record');
        $row = $this->documentRow($this->documentIds[1]);
        self::assertSame($this->categoryId('CCD'), $row['category_id']);
        self::assertSame(1, $row['imported']);
        self::assertGreaterThan(0, $row['audit_master_id']);
    }

    #[Test]
    public function reportsAnUploadThatIsStoredButNotImported(): void
    {
        self::assertSame([500, 1], $this->upload(str_replace('</ClinicalDocument>', '', self::CCD)));

        $this->assertUntouched($this->documentIds[0], 'Medical Record');
    }

    #[Test]
    public function reportsAnUploadThatIsNotXml(): void
    {
        self::assertSame([500, 0], $this->upload(self::CCD, 'text/plain'));
    }

    #[Test]
    public function reportsAnUploadThatCannotBeStored(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $saved = $globals->get('oer_config');
        self::assertIsArray($saved);
        self::assertIsArray($saved['documents']);
        // Nothing can be created below a path that is not a directory. PHP also warns about that.
        $globals->set('oer_config', array_replace_recursive($saved, ['documents' => ['repository' => '/dev/null/']]));
        set_error_handler(static fn(): bool => true, E_WARNING);
        try {
            $result = $this->upload(self::CCD);
        } finally {
            restore_error_handler();
            $globals->set('oer_config', $saved);
        }

        self::assertSame([500, 0], $result);
    }

    #[Test]
    public function acceptsAnUploadThatWentToRemoteStorage(): void
    {
        $globals = OEGlobalsBag::getInstance();
        $had = $globals->has('documentStoredRemotely');
        $saved = $globals->get('documentStoredRemotely');
        $globals->set('documentStoredRemotely', 'remote-id');
        try {
            $result = $this->upload(self::CCD);
        } finally {
            $globals->set('documentStoredRemotely', $saved);
            if (!$had) {
                $globals->remove('documentStoredRemotely');
                unset($GLOBALS['documentStoredRemotely']);
            }
        }

        self::assertSame([200, 0], $result);
    }

    /**
     * Upload one file to the import page.
     *
     * @return array{int, int} the response's HTTP status, and how many documents were stored
     */
    private function upload(string $content, string $type = 'text/xml'): array
    {
        $file = (new Filesystem())->tempnam(sys_get_temp_dir(), 'ccd');
        (new Filesystem())->dumpFile($file, $content);
        $savedFiles = $_FILES;
        $_FILES = ['file' => ['name' => basename($file) . '.xml', 'type' => $type, 'tmp_name' => $file, 'size' => strlen($content), 'error' => 0]];
        $controller = $this->controller();
        $controller->getRequest()->setMethod('POST');
        $controller->getRequest()->setPost(new Parameters([
            'upload' => '1',
            'patient_id' => '00',
            'document_category' => $this->categoryId('Medical Record'),
        ]));
        try {
            $controller->uploadAction();
        } finally {
            $_FILES = $savedFiles;
            (new Filesystem())->remove($file);
            // The temporary file's name is unique, so this finds only the upload above.
            $ids = QueryUtils::fetchTableColumn('SELECT id FROM documents WHERE name LIKE ?', 'id', ['%' . basename($file) . '.xml']);
            foreach ($ids as $id) {
                self::assertIsNumeric($id);
                $this->documentIds[] = (int) $id;
            }
        }
        return [$controller->getResponse()->getStatusCode(), count($ids)];
    }

    /**
     * Run the import action, with a valid form token unless $query overrides it.
     *
     * @param array<string, mixed> $query
     * @return int the response's HTTP status
     */
    private function import(array $query, CcdTable $ccdTable = new CcdTable()): int
    {
        $controller = $this->controller($ccdTable);
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $query += ['csrf_token_form' => CsrfUtils::collectCsrfToken($session)];
        $controller->getRequest()->setQuery(new Parameters($query));

        $controller->importAction();

        return $controller->getResponse()->getStatusCode();
    }

    private function controller(
        CcdTable $ccdTable = new CcdTable(),
        CarecoordinationTable $carecoordinationTable = new CarecoordinationTable(),
    ): CcdController {
        $documentsTable = new DocumentsTable();
        return new CcdController(
            $ccdTable,
            $carecoordinationTable,
            $documentsTable,
            new DocumentsController($documentsTable),
        );
    }

    private function storeDocument(string $content, string $patientId = '00', string $category = 'Medical Record'): int
    {
        $document = new Document();
        $error = $document->createDocument(
            $patientId,
            $this->categoryId($category),
            'ccd-controller-test.xml',
            'text/xml',
            $content,
        );
        self::assertSame('', $error);
        $id = $document->get_id();
        self::assertIsNumeric($id);
        $this->documentIds[] = (int) $id;
        return (int) $id;
    }

    private function assertUntouched(int $id, string $category): void
    {
        self::assertSame(
            ['category_id' => $this->categoryId($category), 'imported' => 0, 'audit_master_id' => 0],
            $this->documentRow($id),
        );
    }

    /** @return array{category_id: int, imported: int, audit_master_id: int} */
    private function documentRow(int $id): array
    {
        $sql = <<<'SQL'
        SELECT
            c.category_id,
            d.imported,
            d.audit_master_id
        FROM documents AS d
        LEFT JOIN categories_to_documents AS c ON d.id = c.document_id
        WHERE d.id = ?
        SQL;
        $row = QueryUtils::querySingleRow($sql, [$id]);
        self::assertIsArray($row);
        $ints = [];
        foreach (['category_id', 'imported', 'audit_master_id'] as $column) {
            $value = $row[$column] ?? 0;
            self::assertIsNumeric($value);
            $ints[$column] = (int) $value;
        }
        return $ints;
    }

    private function categoryId(string $name): int
    {
        $id = QueryUtils::fetchSingleValue('SELECT id FROM categories WHERE name = ?', 'id', [$name]);
        self::assertIsNumeric($id);
        return (int) $id;
    }
}
