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

use OpenEMR\Common\Acl\AccessDeniedException;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Database\QueryUtils;

/**
 * Every method requires write access to camos/administer and throws
 * AccessDeniedException without it; callers still check the CSRF token. A
 * method given no id, or an id the page never accepted, does nothing, as the
 * page did before this service existed.
 */
final class CamosLibraryService
{
    public function addCategory(?string $user, string $category): void
    {
        $this->requireAdminister();
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ' . QueryUtils::escapeTableName('form_CAMOS_category') . ' (user, category) VALUES (?, ?)',
            [$user, $category],
        );
    }

    public function addSubcategory(?string $user, string $subcategory, ?int $categoryId): void
    {
        $this->requireAdminister();
        if ($categoryId === null || $categoryId < 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ' . QueryUtils::escapeTableName('form_CAMOS_subcategory') . ' (user, subcategory, category_id) VALUES (?, ?, ?)',
            [$user, $subcategory, $categoryId],
        );
    }

    /**
     * The item row stores only its subcategory, but the page required a
     * category to be selected too, so the service still checks the category id.
     */
    public function addItem(?string $user, string $item, string $content, ?int $categoryId, ?int $subcategoryId): void
    {
        $this->requireAdminister();
        if ($categoryId === null || $categoryId < 0 || $subcategoryId === null || $subcategoryId < 0) {
            return;
        }
        QueryUtils::sqlStatementThrowException(
            'INSERT INTO ' . QueryUtils::escapeTableName('form_CAMOS_item') . ' (user, item, content, subcategory_id) VALUES (?, ?, ?, ?)',
            [$user, $item, $content, $subcategoryId],
        );
    }

    /**
     * Replace an item's content, or with $keepExisting put the new content
     * above what the item already holds.
     */
    public function setItemContent(?int $itemId, string $content, bool $keepExisting): void
    {
        $this->requireAdminister();
        if ($itemId === null || $itemId < 0) {
            return;
        }
        if ($keepExisting) {
            // Prepend in one statement so two overlapping requests cannot both
            // build on the same old content and lose one prepend.
            QueryUtils::sqlStatementThrowException(
                'UPDATE ' . QueryUtils::escapeTableName('form_CAMOS_item') . ' SET content = CONCAT(?, ?, COALESCE(content, ?)) WHERE id = ?',
                [$content, "\n", '', $itemId],
            );
            return;
        }
        QueryUtils::sqlStatementThrowException('UPDATE ' . QueryUtils::escapeTableName('form_CAMOS_item') . ' SET content = ? WHERE id = ?', [$content, $itemId]);
    }

    /**
     * Delete a category with its subcategories and their items.
     */
    public function deleteCategory(?int $categoryId): void
    {
        $this->requireAdminister();
        if ($categoryId === null) {
            return;
        }
        // One transaction, and the items go by subquery, so a failure leaves
        // nothing half-deleted and no subcategory is missed between a read and
        // the deletes.
        QueryUtils::inTransaction(static function () use ($categoryId): void {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM ' . QueryUtils::escapeTableName('form_CAMOS_item')
                . ' WHERE subcategory_id IN (SELECT id FROM ' . QueryUtils::escapeTableName('form_CAMOS_subcategory') . ' WHERE category_id = ?)',
                [$categoryId],
            );
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName('form_CAMOS_subcategory') . ' WHERE category_id = ?', [$categoryId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName('form_CAMOS_category') . ' WHERE id = ?', [$categoryId]);
        });
    }

    /**
     * Delete a subcategory with its items.
     */
    public function deleteSubcategory(?int $subcategoryId): void
    {
        $this->requireAdminister();
        if ($subcategoryId === null) {
            return;
        }
        QueryUtils::inTransaction(static function () use ($subcategoryId): void {
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName('form_CAMOS_item') . ' WHERE subcategory_id = ?', [$subcategoryId]);
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName('form_CAMOS_subcategory') . ' WHERE id = ?', [$subcategoryId]);
        });
    }

    /**
     * @param list<int> $itemIds
     */
    public function deleteItems(array $itemIds): void
    {
        $this->requireAdminister();
        foreach ($itemIds as $itemId) {
            QueryUtils::sqlStatementThrowException('DELETE FROM ' . QueryUtils::escapeTableName('form_CAMOS_item') . ' WHERE id = ?', [$itemId]);
        }
    }

    public function renameCategory(?int $categoryId, string $name): void
    {
        $this->requireAdminister();
        $this->rename('form_CAMOS_category', 'category', $categoryId, $name);
    }

    public function renameSubcategory(?int $subcategoryId, string $name): void
    {
        $this->requireAdminister();
        $this->rename('form_CAMOS_subcategory', 'subcategory', $subcategoryId, $name);
    }

    public function renameItem(?int $itemId, string $name): void
    {
        $this->requireAdminister();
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
        QueryUtils::sqlStatementThrowException('UPDATE ' . QueryUtils::escapeTableName($table) . ' SET ' . QueryUtils::escapeColumnName($column, [$table]) . ' = ? WHERE id = ?', [$name, $id]);
    }

    /**
     * @throws AccessDeniedException
     */
    private function requireAdminister(): void
    {
        if (!AclMain::aclCheckCore('camos', 'administer', '', 'write')) {
            throw new AccessDeniedException('camos', 'administer', 'CAMOS template library write');
        }
    }
}
