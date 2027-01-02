<?php

/**
 * Database tests that a new document and its category link are stored together or not at all.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Documents\DocumentController;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

final class DocumentCategoryTransactionTest extends TestCase
{
    /** A synthetic patient, clear of the demo data. */
    private const PATIENT_ID = 99990041;

    private mixed $storageMethod;

    private Connection $other;

    private int $categoryId;

    /** @var list<Document> */
    private array $documents = [];

    protected function setUp(): void
    {
        require_once __DIR__ . '/../../../controllers/C_Document.class.php';
        $globals = OEGlobalsBag::getInstance();
        $this->storageMethod = $globals->get('document_storage_method');
        $globals->set('document_storage_method', Document::STORAGE_METHOD_FILESYSTEM);
        $this->other = DriverManager::getConnection(
            DatabaseConnectionOptions::forSite($globals->getString('OE_SITE_DIR'))->toDbalParams()
        );
        $this->categoryId = self::int(QueryUtils::fetchSingleValue('SELECT MAX(id) AS id FROM categories', 'id'));
    }

    protected function tearDown(): void
    {
        $this->other->close();
        OEGlobalsBag::getInstance()->set('document_storage_method', $this->storageMethod);
        foreach ($this->documents as $document) {
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$document->get_id()]);
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$document->get_id()]);
            // createDocument() made this folder for the test patient.
            $folder = dirname($document->get_url_filepath());
            if (basename($folder) === (string) self::PATIENT_ID) {
                (new Filesystem())->remove($folder);
            }
        }
    }

    public function testADocumentIsStoredWithItsCategory(): void
    {
        $this->assertSame('', $this->createDocument());

        $this->assertSame([[$this->categoryId]], $this->storedCategories());
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    /** Document::can_access() allows a document that has no category, so one must never be stored. */
    #[DataProvider('tablesWritten')]
    public function testADocumentThatCannotBeSavedWithItsCategoryIsNotStored(string $table): void
    {
        $result = $this->whileLocked($table, $this->createDocument(...));

        $this->assertSame(xl('The document could not be saved'), $result, 'the caller is told');
        $this->assertSame([], $this->storedCategories());
        $this->assertSame('', $this->documents[0]->get_id(), 'the ID does not name a document that is not stored');
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    public function testAnUploadGoesOnToTheNextFileWhenOneCannotBeSaved(): void
    {
        $errors = $this->whileLocked('categories_to_documents', fn(): mixed => $this->upload(['first.txt', 'second.txt']));

        $this->assertIsString($errors);
        $this->assertSame(2, substr_count($errors, xl('The document could not be saved')), 'each file is tried and reported');
        $this->assertSame([], $this->storedCategories());

        $this->assertSame('', $this->upload(['first.txt', 'second.txt']));
        $this->assertSame([[$this->categoryId], [$this->categoryId]], $this->storedCategories());
    }

    /** Only the caller can roll back its transaction, so it has to get the exception. */
    #[DataProvider('tablesWritten')]
    public function testAFailureInACallersTransactionReachesTheCaller(string $table): void
    {
        $caught = $this->whileLocked($table, function (): ?SqlQueryException {
            try {
                QueryUtils::inTransaction($this->createDocument(...));
            } catch (SqlQueryException $e) {
                return $e;
            }
            return null;
        });

        $this->assertInstanceOf(SqlQueryException::class, $caught);
        $this->assertSame([], $this->storedCategories());
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    public function testADocumentStoredInACallersTransactionRollsBackWithIt(): void
    {
        $caught = null;
        try {
            QueryUtils::inTransaction(function (): never {
                $this->assertSame('', $this->createDocument());
                $this->assertSame([1, 1], $this->savedCounts(), 'the caller sees the document and its link');
                $this->assertSame([], $this->storedCategories(), 'nothing is committed before the caller commits');
                throw new \RuntimeException('the caller failed');
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame('the caller failed', $caught->getMessage());
        $this->assertSame([0, 0], $this->savedCounts());
        $this->assertSame([], $this->storedCategories());
    }

    /**
     * @return array<string, array{string}>
     *
     * @codeCoverageIgnore Data providers run before coverage instrumentation starts.
     */
    public static function tablesWritten(): array
    {
        return ['the document' => ['documents'], 'its category link' => ['categories_to_documents']];
    }

    private function createDocument(): string
    {
        $document = new Document();
        $document->holdCreatedNotice();
        $this->documents[] = $document;
        $contents = 'category transaction test';

        return $document->createDocument((string) self::PATIENT_ID, $this->categoryId, 'test.txt', 'text/plain', $contents, '', 1, 1);
    }

    /**
     * Uploads files to the test patient the way the document screen does.
     *
     * @param list<string> $names
     * @return mixed the error text the screen shows
     */
    private function upload(array $names): mixed
    {
        $filesystem = new Filesystem();
        $paths = [];
        foreach ($names as $name) {
            $paths[] = $path = $filesystem->tempnam(sys_get_temp_dir(), 'upload');
            $filesystem->dumpFile($path, $name);
        }
        [$postBefore, $filesBefore] = [$_POST, $_FILES];
        $_FILES = ['file' => [
            'name' => $names,
            'type' => array_fill(0, count($names), 'text/plain'),
            'tmp_name' => $paths,
            'error' => array_fill(0, count($names), UPLOAD_ERR_OK),
            'size' => array_map(strlen(...), $names),
        ]];
        $_POST = [
            'process' => 'true',
            'category_id' => (string) $this->categoryId,
            'patient_id' => (string) self::PATIENT_ID,
            'destination' => '',
        ];
        $controller = new DocumentController();
        $controller->skipAclCheck();
        try {
            $controller->upload_action_process();
        } finally {
            [$_POST, $_FILES] = [$postBefore, $filesBefore];
            $filesystem->remove($paths);
        }

        $documents = $controller->getTemplateVars('file');
        $this->assertIsArray($documents);
        foreach ($documents as $document) {
            $this->assertInstanceOf(Document::class, $document);
            $this->documents[] = $document;
        }

        return $controller->getTemplateVars('error');
    }

    /**
     * Runs $action while another connection locks a table, so saving a new row in it times out.
     *
     * @template T
     * @param callable(): T $action
     * @return T
     */
    private function whileLocked(string $table, callable $action): mixed
    {
        $timeout = self::int(QueryUtils::fetchSingleValue('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds', 'seconds'));
        QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = 1');
        $this->other->beginTransaction();
        try {
            $this->other->fetchAllAssociative('SELECT 1 FROM ' . QueryUtils::escapeTableName($table) . ' FOR UPDATE');
            return $action();
        } finally {
            $this->other->rollBack();
            QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }
    }

    /**
     * What this connection sees, saved but not yet committed rows included.
     *
     * @return array{int, int} the test patient's documents and their category links
     */
    private function savedCounts(): array
    {
        return [
            self::int(QueryUtils::fetchSingleValue('SELECT COUNT(*) AS total FROM documents WHERE foreign_id = ?', 'total', [self::PATIENT_ID])),
            self::int(QueryUtils::fetchSingleValue(
                'SELECT COUNT(*) AS total FROM categories_to_documents AS link INNER JOIN documents ON documents.id = link.document_id WHERE documents.foreign_id = ?',
                'total',
                [self::PATIENT_ID],
            )),
        ];
    }

    /**
     * What another request sees: the category IDs of each stored document of the test patient.
     *
     * @return list<list<int>>
     */
    private function storedCategories(): array
    {
        $documentIds = $this->other->fetchFirstColumn('SELECT id FROM documents WHERE foreign_id = ?', [self::PATIENT_ID]);

        return array_map(
            fn(mixed $documentId): array => array_map(
                self::int(...),
                $this->other->fetchFirstColumn('SELECT category_id FROM categories_to_documents WHERE document_id = ?', [$documentId]),
            ),
            $documentIds,
        );
    }

    private static function int(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }
}
