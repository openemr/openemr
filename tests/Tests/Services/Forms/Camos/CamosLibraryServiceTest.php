<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Tests\Services\Forms\Camos;

use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\Forms\CamosLibraryService;
use PHPUnit\Framework\TestCase;

final class CamosLibraryServiceTest extends TestCase
{
    private const USER = 'camos-library-service-test';

    private const TABLES = ['form_CAMOS_category', 'form_CAMOS_subcategory', 'form_CAMOS_item'];

    private CamosLibraryService $service;

    private ?string $previousAuthUser;

    /** @var list<string> the tables setUp() created, without the columns this test doesn't use */
    private array $createdTables = [];

    protected function setUp(): void
    {
        parent::setUp();

        // Earlier tests may have changed the tables since the list was cached.
        QueryUtils::clearSchemaCache();
        $this->createdTables = array_values(array_filter(self::TABLES, static fn(string $table): bool => !QueryUtils::existsTable($table)));
        QueryUtils::sqlStatementThrowException(<<<'SQL'
            CREATE TABLE IF NOT EXISTS form_CAMOS_category (
                id BIGINT(20) NOT NULL AUTO_INCREMENT,
                user VARCHAR(255) DEFAULT NULL,
                category TEXT,
                PRIMARY KEY (id)
            ) ENGINE = InnoDB
            SQL);
        QueryUtils::sqlStatementThrowException(<<<'SQL'
            CREATE TABLE IF NOT EXISTS form_CAMOS_subcategory (
                id BIGINT(20) NOT NULL AUTO_INCREMENT,
                user VARCHAR(255) DEFAULT NULL,
                subcategory TEXT,
                category_id BIGINT(20) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE = InnoDB
            SQL);
        QueryUtils::sqlStatementThrowException(<<<'SQL'
            CREATE TABLE IF NOT EXISTS form_CAMOS_item (
                id BIGINT(20) NOT NULL AUTO_INCREMENT,
                user VARCHAR(255) DEFAULT NULL,
                item TEXT,
                content TEXT,
                subcategory_id BIGINT(20) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE = InnoDB
            SQL);

        // The list cached above doesn't have the new tables.
        QueryUtils::clearSchemaCache();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $previousAuthUser = $session->get('authUser');
        $this->previousAuthUser = is_string($previousAuthUser) ? $previousAuthUser : null;
        $session->set('authUser', 'admin');
        $this->deleteTestRows();
        $this->service = new CamosLibraryService();
    }

    protected function tearDown(): void
    {
        try {
            $this->deleteTestRows();
            foreach ($this->createdTables as $table) {
                QueryUtils::sqlStatementThrowException('DROP TABLE ' . QueryUtils::escapeTableName($table));
            }
        } finally {
            QueryUtils::clearSchemaCache();
            // Restore the shared session even if cleanup fails, so later tests
            // see the user they started with.
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            if ($this->previousAuthUser === null) {
                $session->remove('authUser');
            } else {
                $session->set('authUser', $this->previousAuthUser);
            }
            parent::tearDown();
        }
    }

    public function testAUserWithoutCamosAdministerIsRefused(): void
    {
        SessionWrapperFactory::getInstance()->getActiveSession()->set('authUser', 'camos-library-service-test-nobody');

        try {
            $this->service->addCategory(self::USER, 'Refused');
            $this->fail('addCategory() wrote without camos/administer');
        } catch (AccessDeniedException) {
            $this->assertSame(0, $this->countRows('form_CAMOS_category'));
        }
    }

    public function testAddBuildsTheTree(): void
    {
        $categoryId = $this->addCategory('Exam');
        $this->service->addSubcategory(self::USER, 'Heart', $categoryId);
        $subcategoryId = $this->idOf('form_CAMOS_subcategory', 'subcategory', 'Heart');
        $this->service->addItem(self::USER, 'Normal', 'RRR, no murmur', categoryId: $categoryId, subcategoryId: $subcategoryId);

        $this->assertSame(
            [['item' => 'Normal', 'content' => 'RRR, no murmur', 'subcategory_id' => $subcategoryId]],
            QueryUtils::fetchRecords('SELECT item, content, subcategory_id FROM form_CAMOS_item WHERE user = ?', [self::USER]),
        );
    }

    public function testAddSkipsAMissingOrNegativeParent(): void
    {
        $this->service->addSubcategory(self::USER, 'Orphan', null);
        $this->service->addSubcategory(self::USER, 'Orphan', -1);
        $this->service->addItem(self::USER, 'Orphan', '', categoryId: 1, subcategoryId: null);
        $this->service->addItem(self::USER, 'Orphan', '', categoryId: null, subcategoryId: 1);

        $this->assertSame(0, $this->countRows('form_CAMOS_subcategory'));
        $this->assertSame(0, $this->countRows('form_CAMOS_item'));
    }

    public function testSetItemContentReplacesOrKeepsTheExistingContent(): void
    {
        $itemId = $this->addItem('Normal', 'old');

        $this->service->setItemContent($itemId, 'new', keepExisting: true);
        $this->assertSame("new\nold", $this->contentOf($itemId));

        $this->service->setItemContent($itemId, 'replaced', keepExisting: false);
        $this->assertSame('replaced', $this->contentOf($itemId));

        $this->service->setItemContent(null, 'ignored', keepExisting: false);
        $this->assertSame('replaced', $this->contentOf($itemId));
    }

    public function testKeepExistingOnANullContentAddsANewline(): void
    {
        $itemId = QueryUtils::sqlInsert(
            'INSERT INTO ' . QueryUtils::escapeTableName('form_CAMOS_item') . ' (user, item, content, subcategory_id) VALUES (?, ?, NULL, 0)',
            [self::USER, 'Empty'],
        );

        $this->service->setItemContent($itemId, 'new', keepExisting: true);

        $this->assertSame("new\n", $this->contentOf($itemId));
    }

    public function testDeleteCategoryRemovesItsSubcategoriesAndItems(): void
    {
        $categoryId = $this->addCategory('Exam');
        $this->service->addSubcategory(self::USER, 'Heart', $categoryId);
        $subcategoryId = $this->idOf('form_CAMOS_subcategory', 'subcategory', 'Heart');
        $this->service->addItem(self::USER, 'Normal', '', categoryId: $categoryId, subcategoryId: $subcategoryId);
        $keptCategoryId = $this->addCategory('Kept');

        $this->service->deleteCategory($categoryId);

        $this->assertSame(1, $this->countRows('form_CAMOS_category'));
        $this->assertSame($keptCategoryId, $this->idOf('form_CAMOS_category', 'category', 'Kept'));
        $this->assertSame(0, $this->countRows('form_CAMOS_subcategory'));
        $this->assertSame(0, $this->countRows('form_CAMOS_item'));
    }

    public function testDeleteSubcategoryRemovesItsItems(): void
    {
        $categoryId = $this->addCategory('Exam');
        $this->service->addSubcategory(self::USER, 'Heart', $categoryId);
        $subcategoryId = $this->idOf('form_CAMOS_subcategory', 'subcategory', 'Heart');
        $this->service->addItem(self::USER, 'Normal', '', categoryId: $categoryId, subcategoryId: $subcategoryId);

        $this->service->deleteSubcategory($subcategoryId);

        $this->assertSame(1, $this->countRows('form_CAMOS_category'));
        $this->assertSame(0, $this->countRows('form_CAMOS_subcategory'));
        $this->assertSame(0, $this->countRows('form_CAMOS_item'));
    }

    public function testDeleteItemsRemovesOnlyTheGivenItems(): void
    {
        $first = $this->addItem('First', '');
        $second = $this->addItem('Second', '');
        $kept = $this->addItem('Kept', '');

        $this->service->deleteItems([$first, $second]);

        $this->assertSame(1, $this->countRows('form_CAMOS_item'));
        $this->assertSame($kept, $this->idOf('form_CAMOS_item', 'item', 'Kept'));
    }

    public function testRenameEachLevel(): void
    {
        $categoryId = $this->addCategory('Exam');
        $this->service->addSubcategory(self::USER, 'Heart', $categoryId);
        $subcategoryId = $this->idOf('form_CAMOS_subcategory', 'subcategory', 'Heart');
        $itemId = $this->addItem('Normal', '');

        $this->service->renameCategory($categoryId, 'Physical exam');
        $this->service->renameSubcategory($subcategoryId, 'Cardiac');
        $this->service->renameItem($itemId, 'Unremarkable');
        $this->service->renameItem(null, 'Ignored');

        $this->assertSame($categoryId, $this->idOf('form_CAMOS_category', 'category', 'Physical exam'));
        $this->assertSame($subcategoryId, $this->idOf('form_CAMOS_subcategory', 'subcategory', 'Cardiac'));
        $this->assertSame($itemId, $this->idOf('form_CAMOS_item', 'item', 'Unremarkable'));
    }

    private function addCategory(string $name): int
    {
        $this->service->addCategory(self::USER, $name);

        return $this->idOf('form_CAMOS_category', 'category', $name);
    }

    private function addItem(string $name, string $content): int
    {
        $this->service->addItem(self::USER, $name, $content, categoryId: 0, subcategoryId: 0);

        return $this->idOf('form_CAMOS_item', 'item', $name);
    }

    /**
     * @param 'form_CAMOS_category'|'form_CAMOS_subcategory'|'form_CAMOS_item' $table
     * @param 'category'|'subcategory'|'item' $column
     */
    private function idOf(string $table, string $column, string $name): int
    {
        $id = QueryUtils::fetchSingleValue('SELECT id FROM ' . QueryUtils::escapeTableName($table) . ' WHERE user = ? AND ' . QueryUtils::escapeColumnName($column, [$table]) . ' = ?', 'id', [self::USER, $name]);
        $this->assertIsInt($id);

        return $id;
    }

    private function contentOf(int $itemId): string
    {
        $content = QueryUtils::fetchSingleValue('SELECT content FROM form_CAMOS_item WHERE id = ?', 'content', [$itemId]);
        $this->assertIsString($content);

        return $content;
    }

    /**
     * @param 'form_CAMOS_category'|'form_CAMOS_subcategory'|'form_CAMOS_item' $table
     */
    private function countRows(string $table): int
    {
        $count = QueryUtils::fetchSingleValue('SELECT COUNT(*) AS n FROM ' . QueryUtils::escapeTableName($table) . ' WHERE user = ?', 'n', [self::USER]);
        $this->assertIsInt($count);

        return $count;
    }

    private function deleteTestRows(): void
    {
        foreach (['form_CAMOS_category', 'form_CAMOS_subcategory', 'form_CAMOS_item'] as $table) {
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName($table) . ' WHERE user = ?', [self::USER]);
        }
    }
}
