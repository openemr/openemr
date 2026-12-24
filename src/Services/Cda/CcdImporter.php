<?php

/**
 * Imports stored CCD documents into the audit tables for review.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Every CCD import path (upload, pending batch, direct import) goes through {@see import()}, so they
 * all refuse the same documents:
 *
 * - the CCD category is missing, or the user can't access it;
 * - the user can't access the document in its current category (the store refuses the read);
 * - the document isn't well-formed XML, uses XInclude, or has no recordTarget (no patient).
 *
 * A refused document is logged and left where it was: it isn't moved, staged or marked imported.
 */
final readonly class CcdImporter
{
    /**
     * @param XmlExtended $reader built with allowHugeDocuments off, since CCDs don't carry large
     *     embedded files
     */
    public function __construct(
        private CcdImportStore $store,
        private XmlExtended $reader,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Read a stored CCD and stage it in the audit tables.
     *
     * @param bool $moveToCcdCategory move the document into the CCD category once it has been read
     * @return bool false if the document was refused, so nothing was moved or staged
     */
    public function import(string $documentId, bool $moveToCcdCategory = false): bool
    {
        $ccdCategoryId = $this->ccdCategoryId($documentId);
        if ($ccdCategoryId === null) {
            return false;
        }
        $document = $this->read($documentId);
        if ($document === null) {
            return false;
        }
        if ($moveToCcdCategory) {
            $this->store->moveToCategory($documentId, $ccdCategoryId);
        }
        $this->store->stage($document, $documentId);
        return true;
    }

    /**
     * Import pending documents, moving each one into the CCD category. A refused document doesn't
     * stop the rest.
     *
     * @param iterable<string> $documentIds
     * @return list<string> the documents that were refused
     */
    public function importPending(iterable $documentIds): array
    {
        $refused = [];
        foreach ($documentIds as $documentId) {
            if (!$this->import($documentId, moveToCcdCategory: true)) {
                $refused[] = $documentId;
            }
        }
        return $refused;
    }

    /**
     * The CCD category's id, when the category exists and the user can access it.
     *
     * @param ?string $documentId the document being imported, for the log
     * @return ?string null if the import must be refused
     */
    public function ccdCategoryId(?string $documentId): ?string
    {
        $category = $this->store->ccdCategory();
        if ($category === null) {
            $this->logger->error('CCD import refused: the CCD document category is missing', [
                'document_id' => $documentId,
            ]);
            return null;
        }
        if (!$this->store->canAccess($category['acoSpec'])) {
            $this->logger->warning('CCD import refused: no access to the CCD category', [
                'document_id' => $documentId,
            ]);
            return null;
        }
        return $category['id'];
    }

    /**
     * Read a stored CCD into an array, logging why when it can't be used.
     *
     * @return array<string, mixed>|null null if the document can't be parsed or has no recordTarget
     */
    private function read(string $documentId): ?array
    {
        try {
            $document = $this->reader->fromString($this->store->fetchDocument($documentId));
        } catch (RuntimeException $e) {
            $this->logger->error('CCD import refused: the document could not be read', [
                'document_id' => $documentId,
                'exception' => $e,
            ]);
            return null;
        }
        // An empty file, or XML that isn't a CCD, parses without error but has no patient to stage.
        if (!is_array($document['recordTarget'] ?? null)) {
            $this->logger->error('CCD import refused: the document has no recordTarget', [
                'document_id' => $documentId,
            ]);
            return null;
        }
        return $document;
    }
}
