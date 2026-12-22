<?php

/**
 * Write actions on the CAMOS template library: the category, subcategory and
 * item tree that CAMOS administrators edit from the form's new.php screen.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Forms;

use OpenEMR\Common\Database\QueryUtils;

/**
 * Callers check the camos/administer ACL and the CSRF token first. A method
 * given no id, or an id the page never accepted, does nothing, as the page
 * did before this service existed.
 */
final class CamosLibraryService
{
    public function addCategory(?string $user, string $category): void
    {
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ' . $this->table('form_CAMOS_category') . ' (user, category) VALUES (?, ?)',
            [$user, $category],
        );
    }

    public function addSubcategory(?string $user, string $subcategory, ?int $categoryId): void
    {
        if ($categoryId === null || $categoryId < 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ' . $this->table('form_CAMOS_subcategory') . ' (user, subcategory, category_id) VALUES (?, ?, ?)',
            [$user, $subcategory, $categoryId],
        );
    }

    /**
     * The item row stores only its subcategory, but the page required a
     * category to be selected too, so the category id is still checked.
     */
    public function addItem(?string $user, string $item, string $content, ?int $categoryId, ?int $subcategoryId): void
    {
        if ($categoryId === null || $categoryId < 0 || $subcategoryId === null || $subcategoryId < 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ' . $this->table('form_CAMOS_item') . ' (user, item, content, subcategory_id) VALUES (?, ?, ?, ?)',
            [$user, $item, $content, $subcategoryId],
        );
    }

    /**
     * Replace an item's content, or with $keepExisting put the new content
     * above what the item already holds.
     */
    public function setItemContent(?int $itemId, string $content, bool $keepExisting): void
    {
        if ($itemId === null || $itemId < 0) {
            return;
        }
        $table = $this->table('form_CAMOS_item');
        if ($keepExisting) {
            /** @var array{content: ?string}|false $existing */
            $existing = QueryUtils::querySingleRow("SELECT content FROM {$table} WHERE id = ?", [$itemId]);
            if ($existing !== false) {
                $content .= "\n" . $existing['content'];
            }
        }
        QueryUtils::sqlStatementThrowException("UPDATE {$table} SET content = ? WHERE id = ?", [$content, $itemId]);
    }

    /**
     * Delete a category with its subcategories and their items.
     */
    public function deleteCategory(?int $categoryId): void
    {
        if ($categoryId === null) {
            return;
        }
        $subcategoryTable = $this->table('form_CAMOS_subcategory');
        $itemTable = $this->table('form_CAMOS_item');
        $subcategoryIds = QueryUtils::fetchTableColumn("SELECT id FROM {$subcategoryTable} WHERE category_id = ?", 'id', [$categoryId]);
        foreach ($subcategoryIds as $subcategoryId) {
            QueryUtils::sqlStatementThrowException("DELETE FROM {$itemTable} WHERE subcategory_id = ?", [$subcategoryId]);
        }
        QueryUtils::sqlStatementThrowException("DELETE FROM {$subcategoryTable} WHERE category_id = ?", [$categoryId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM ' . $this->table('form_CAMOS_category') . ' WHERE id = ?', [$categoryId]);
    }

    /**
     * Delete a subcategory with its items.
     */
    public function deleteSubcategory(?int $subcategoryId): void
    {
        if ($subcategoryId === null) {
            return;
        }
        QueryUtils::sqlStatementThrowException('DELETE FROM ' . $this->table('form_CAMOS_item') . ' WHERE subcategory_id = ?', [$subcategoryId]);
        QueryUtils::sqlStatementThrowException('DELETE FROM ' . $this->table('form_CAMOS_subcategory') . ' WHERE id = ?', [$subcategoryId]);
    }

    /**
     * @param list<int> $itemIds
     */
    public function deleteItems(array $itemIds): void
    {
        $table = $this->table('form_CAMOS_item');
        foreach ($itemIds as $itemId) {
            QueryUtils::sqlStatementThrowException("DELETE FROM {$table} WHERE id = ?", [$itemId]);
        }
    }

    public function renameCategory(?int $categoryId, string $name): void
    {
        $this->rename('form_CAMOS_category', 'category', $categoryId, $name);
    }

    public function renameSubcategory(?int $subcategoryId, string $name): void
    {
        $this->rename('form_CAMOS_subcategory', 'subcategory', $subcategoryId, $name);
    }

    public function renameItem(?int $itemId, string $name): void
    {
        $this->rename('form_CAMOS_item', 'item', $itemId, $name);
    }

    /**
     * @param 'category'|'subcategory'|'item' $column
     */
    private function rename(string $table, string $column, ?int $id, string $name): void
    {
        if ($id === null) {
            return;
        }
        QueryUtils::sqlStatementThrowException('UPDATE ' . $this->table($table) . " SET {$column} = ? WHERE id = ?", [$name, $id]);
    }

    /**
     * Resolve the table name's actual case, which differs on some MySQL installs.
     */
    private function table(string $name): string
    {
        return QueryUtils::escapeTableName($name);
    }
}
