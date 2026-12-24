<?php

/**
 * What the CCD import needs from document storage, ACL and the audit tables.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

/**
 * The Carecoordination module supplies this from its own tables, so {@see CcdImporter} stays in core
 * without naming module classes.
 */
interface CcdImportStore
{
    /**
     * The CCD document category.
     *
     * @return array{id: string, acoSpec: string}|null null if there is no CCD category
     */
    public function ccdCategory(): ?array;

    /**
     * Whether the current user passes a document category's ACL. A blank ACL allows everyone.
     */
    public function canAccess(string $acoSpec): bool;

    /**
     * Read a stored document's XML. This must refuse a document the user can't access in its
     * current category.
     */
    public function fetchDocument(string $documentId): string;

    /**
     * Move a document into a category.
     */
    public function moveToCategory(string $documentId, string $categoryId): void;

    /**
     * Stage a parsed CCD in the audit tables and mark the document imported.
     *
     * @param array<string, mixed> $document
     */
    public function stage(array $document, string $documentId): void;
}
