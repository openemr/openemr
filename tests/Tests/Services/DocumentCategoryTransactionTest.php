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
use Document;
use OpenEMR\BC\DatabaseConnectionOptions;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Database\SqlQueryException;
use OpenEMR\Core\OEGlobalsBag;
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
    public function testADocumentWhoseCategoryCannotBeSavedIsNotStored(): void
    {
        // Another connection locks the links, so saving the new one times out.
        $timeout = self::int(QueryUtils::fetchSingleValue('SELECT @@SESSION.innodb_lock_wait_timeout AS seconds', 'seconds'));
        QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = 1');
        $this->other->beginTransaction();
        $failed = false;
        try {
            $this->other->fetchAllAssociative('SELECT document_id FROM categories_to_documents FOR UPDATE');
            $this->createDocument();
        } catch (SqlQueryException) {
            $failed = true;
        } finally {
            $this->other->rollBack();
            QueryUtils::sqlStatementThrowException('SET SESSION innodb_lock_wait_timeout = ' . $timeout);
        }

        $this->assertSame([], $this->storedCategories());
        $this->assertTrue($failed, 'the caller is told');
        $this->assertFalse(QueryUtils::isInTransaction());
    }

    public function testADocumentStoredInACallersTransactionRollsBackWithIt(): void
    {
        $caught = null;
        try {
            QueryUtils::inTransaction(function (): never {
                $this->createDocument();
                $this->assertSame([], $this->storedCategories(), 'nothing is committed before the caller commits');
                throw new \RuntimeException('the caller failed');
            });
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertSame('the caller failed', $caught->getMessage());
        $this->assertSame([], $this->storedCategories());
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
