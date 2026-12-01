<?php

/**
 * Database test for DocumentFolderListService::listData(): the documents of one patient in the folders that are open
 * to the user, with the link a listener may replace.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Tests\Services;

use Document;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Services\DocumentFolderListService;
use OpenEMR\Services\UserService;
use PHPUnit\Framework\TestCase;

class DocumentFolderListServiceTest extends TestCase
{
    /** Arbitrary patient id the fixture documents belong to. */
    private const DOC_PATIENT_ID = 987655;

    private int $categoryId = 0;

    /** @var list<int> */
    private array $documentIds = [];

    protected function setUp(): void
    {
        $id = QueryUtils::fetchSingleValue('SELECT `id` FROM `categories` WHERE `parent` <> 0 ORDER BY `id` LIMIT 1', 'id');
        self::assertTrue(is_numeric($id), 'a document folder below the root is needed');
        $this->categoryId = (int) $id;

        $systemUser = (new UserService())->getSystemUser();
        self::assertIsArray($systemUser, 'system user must be resolvable for the fixture');
        $GLOBALS['document_storage_method'] = Document::STORAGE_METHOD_FILESYSTEM;

        foreach (['listed-a.txt', 'listed-b.txt'] as $name) {
            $data = 'folder-list-test';
            $document = new Document();
            $document->createDocument(
                (string) self::DOC_PATIENT_ID,
                $this->categoryId,
                $name . '-' . uniqid(),
                'text/plain',
                $data,
                '',
                1,
                (int) $systemUser['id']
            );
            $documentId = $document->get_id();
            self::assertTrue(is_numeric($documentId));
            $this->documentIds[] = (int) $documentId;
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->documentIds as $documentId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$documentId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$documentId]);
        }
    }

    private function service(bool $open): DocumentFolderListService
    {
        return new DocumentFolderListService(
            static fn (string $acoSpec): bool => $open,
            static fn (string $name): string => $name,
        );
    }

    public function testListsThePatientsDocumentsWithTheirLinks(): void
    {
        $data = $this->service(true)->listData((string) self::DOC_PATIENT_ID, '/openemr', static fn (): string => '');

        $mine = array_values(array_filter($data['documents'], fn (array $row): bool => in_array($row['id'], $this->documentIds, true)));
        $this->assertCount(2, $mine);
        $this->assertSame($this->categoryId, $mine[0]['category_id']);
        $this->assertFalse($mine[0]['view_custom']);
        $this->assertSame(
            '/openemr/controller.php?document&view&patient_id=' . self::DOC_PATIENT_ID . '&doc_id=' . $mine[0]['id'],
            $mine[0]['view_url']
        );
        $this->assertIsString($mine[0]['retrieve_url']);
        $this->assertStringEndsWith('&as_file=false', $mine[0]['retrieve_url']);
        $this->assertIsString($mine[0]['download_url']);
        $this->assertStringEndsWith('&as_file=true', $mine[0]['download_url']);
        $this->assertContains($this->categoryId, array_column($data['categories'], 'id'));
    }

    public function testAListenersLinkReplacesTheViewLink(): void
    {
        $data = $this->service(true)->listData(
            (string) self::DOC_PATIENT_ID,
            '/openemr',
            static fn (int $documentId): string => '/viewer?doc=' . $documentId
        );

        $row = $data['documents'][0];
        $this->assertIsInt($row['id']);
        $this->assertTrue($row['view_custom']);
        $this->assertSame('/viewer?doc=' . $row['id'], $row['view_url']);
    }

    public function testDocumentsInAFolderTheUserCannotOpenAreLeftOut(): void
    {
        $data = $this->service(false)->listData((string) self::DOC_PATIENT_ID, '/openemr', static fn (): string => '');

        $this->assertSame([], $data['documents']);
        $this->assertSame([], $data['categories']);
    }

    public function testAnotherPatientsDocumentsAreNotListed(): void
    {
        $data = $this->service(true)->listData((string) (self::DOC_PATIENT_ID + 1), '/openemr', static fn (): string => '');

        $ids = array_column($data['documents'], 'id');
        foreach ($this->documentIds as $documentId) {
            $this->assertNotContains($documentId, $ids);
        }
    }
}
