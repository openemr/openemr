<?php

/**
 * Database test for DocumentFolderListService::listData(): the documents of one patient in the folders that are open
 * to the user, with the link a listener may replace.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    doctorman <72957035+doctorman@users.noreply.github.com>
 * @copyright Copyright (c) 2026 doctorman <72957035+doctorman@users.noreply.github.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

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

    /** Folder access rule of the extra folder some tests file a document in. */
    private const RESTRICTED_ACO = 'patients|docs_folder_list_test_restricted';

    private int $categoryId = 0;

    /** @var list<int> */
    private array $documentIds = [];

    /** @var list<int> */
    private array $extraCategoryIds = [];

    private bool $hadStorageMethod = false;

    private mixed $previousStorageMethod = null;

    protected function setUp(): void
    {
        $id = QueryUtils::fetchSingleValue('SELECT `id` FROM `categories` WHERE `parent` <> 0 ORDER BY `id` LIMIT 1', 'id');
        self::assertTrue(is_numeric($id), 'a document folder below the root is needed');
        $this->categoryId = (int) $id;

        $systemUser = (new UserService())->getSystemUser();
        self::assertIsArray($systemUser, 'system user must be resolvable for the fixture');
        $this->hadStorageMethod = array_key_exists('document_storage_method', $GLOBALS);
        $this->previousStorageMethod = $GLOBALS['document_storage_method'] ?? null;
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
            // The stored file goes with the row.
            $url = QueryUtils::fetchSingleValue('SELECT `url` FROM `documents` WHERE `id` = ?', 'url', [$documentId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM categories_to_documents WHERE document_id = ?', [$documentId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM documents WHERE id = ?', [$documentId]);
            if (is_string($url) && str_starts_with($url, 'file://') && is_file(substr($url, 7))) {
                unlink(substr($url, 7));
            }
        }
        foreach ($this->extraCategoryIds as $categoryId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM categories WHERE id = ?', [$categoryId]);
        }
        if ($this->hadStorageMethod) {
            $GLOBALS['document_storage_method'] = $this->previousStorageMethod;
        } else {
            unset($GLOBALS['document_storage_method']);
        }
    }

    /** An extra folder under the first folder, with its own access rule. */
    private function addRestrictedFolder(): int
    {
        $next = QueryUtils::fetchSingleValue('SELECT MAX(`id`) + 1 AS next_id FROM `categories`', 'next_id');
        self::assertTrue(is_numeric($next));
        $id = (int) $next;
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `categories` (`id`, `name`, `value`, `parent`, `lft`, `rght`, `aco_spec`) VALUES (?, ?, \'\', ?, 0, 0, ?)',
            [$id, 'folder-list-test-restricted', $this->categoryId, self::RESTRICTED_ACO]
        );
        $this->extraCategoryIds[] = $id;
        return $id;
    }

    private function link(int $documentId, int $categoryId): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO `categories_to_documents` (`category_id`, `document_id`) VALUES (?, ?)',
            [$categoryId, $documentId]
        );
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

    public function testADocumentFiledInAFolderTheUserCannotOpenIsLeftOutOfEveryFolder(): void
    {
        $restricted = $this->addRestrictedFolder();
        $this->link($this->documentIds[0], $restricted);
        $service = new DocumentFolderListService(
            static fn (string $acoSpec): bool => $acoSpec !== self::RESTRICTED_ACO,
            static fn (string $name): string => $name,
        );

        $data = $service->listData((string) self::DOC_PATIENT_ID, '/openemr', static fn (): string => '');

        $ids = array_column($data['documents'], 'id');
        $this->assertNotContains($this->documentIds[0], $ids, 'Document::can_access() refuses it, so it is not offered');
        $this->assertContains($this->documentIds[1], $ids);
        $this->assertNotContains($restricted, array_column($data['categories'], 'id'));
    }

    public function testADocumentFiledInTheRootFolderIsListedWithAnEmptyPath(): void
    {
        $rootId = QueryUtils::fetchSingleValue('SELECT `id` FROM `categories` WHERE `parent` = 0 ORDER BY `id` LIMIT 1', 'id');
        self::assertTrue(is_numeric($rootId));
        $this->link($this->documentIds[1], (int) $rootId);

        $data = $this->service(true)->listData((string) self::DOC_PATIENT_ID, '/openemr', static fn (): string => '');

        $inRoot = array_values(array_filter(
            $data['documents'],
            fn (array $row): bool => $row['id'] === $this->documentIds[1] && $row['category_id'] === (int) $rootId
        ));
        $this->assertCount(1, $inRoot);
        $this->assertSame('', $inRoot[0]['path']);
        $this->assertNotContains((int) $rootId, array_column($data['categories'], 'id'), 'the root is no folder of the list');
    }

    public function testADocumentWithoutAPatientCannotBeMoved(): void
    {
        QueryUtils::sqlStatementThrowException('UPDATE `documents` SET `foreign_id` = NULL WHERE `id` = ?', [$this->documentIds[0]]);

        $data = $this->service(true)->listData('0', '/openemr', static fn (): string => '');

        $found = false;
        foreach ($data['documents'] as $row) {
            if ($row['id'] === $this->documentIds[0]) {
                $found = true;
                $this->assertFalse($row['can_move']);
            }
        }
        $this->assertTrue($found, 'the document without a patient id is listed under no patient');
    }

    public function testAPatientsDocumentCanBeMoved(): void
    {
        $data = $this->service(true)->listData((string) self::DOC_PATIENT_ID, '/openemr', static fn (): string => '');

        $this->assertTrue($data['documents'][0]['can_move']);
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
