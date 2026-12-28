<?php

/**
 * Files and lists the clinical documents the C-CDA import can't read: older CCDs (C32) and CCRs.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2026 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services\Cda;

use Document;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Utils\XmlParseException;
use Psr\Log\LoggerInterface;

class UnimportedClinicalDocumentService
{
    /** The root category, which the import screen scans each time it opens. */
    public const ROOT_CATEGORY_ID = 1;

    /** audit_master.type of the imports that the retired CCR and CCD screens left waiting for review */
    private const RETIRED_IMPORT_TYPES = [11 => ClinicalDocumentType::Ccr, 13 => ClinicalDocumentType::LegacyCcd];

    /** @var array<int, ClinicalDocumentType> documents found in this request whose own category doesn't exist */
    private array $withoutCategory = [];

    /** @var array<int, true> */
    private array $unreadable = [];

    public function __construct(private readonly LoggerInterface $logger)
    {
    }

    /**
     * The category for documents of this type.
     *
     * A site can rename or delete the CCD and CCR categories. The root category stands in for a missing one: the
     * import screen scans it, so the document is found again, and filed once the category is back.
     */
    public function categoryIdFor(ClinicalDocumentType $type): int
    {
        return $this->findCategoryId($type) ?? self::ROOT_CATEGORY_ID;
    }

    /**
     * Puts a document that won't be imported in its own category, where the viewer picks the right stylesheet.
     *
     * A document in several categories only leaves the root one. It keeps the others, since each one limits who can
     * open it. One that someone has given to a patient in the meantime stays where they put it.
     */
    public function file(int $documentId, ClinicalDocumentType $type): void
    {
        $categoryId = $this->findCategoryId($type);
        if ($categoryId === null) {
            $this->withoutCategory[$documentId] = $type;
        }
        QueryUtils::inTransaction(static fn() => self::move($documentId, $categoryId ?? self::ROOT_CATEGORY_ID));
        $this->logger->warning('Clinical document not imported: the C-CDA import does not read this type', [
            'document_id' => $documentId,
            'type' => $type->value,
            'category_found' => $categoryId !== null,
        ]);
    }

    /**
     * Files an older CCD or CCR, or reports it when it breaks somewhere after the part that shows its type.
     */
    public function setAside(int $documentId, ClinicalDocumentType $type, string $content): void
    {
        if (ClinicalDocumentType::isValidXml($content)) {
            $this->file($documentId, $type);
        } else {
            $this->reportUnreadable($documentId);
        }
    }

    /**
     * Lists a document that can't be read: it isn't valid XML, lacks what a C-CDA must have, or its file is missing.
     *
     * It stays in its category, since another one could let more people open it. Uploads are saved in the CCDA
     * category, where one that was never imported stays listed. The import screen scans the root category, and
     * reports a document there again on each visit.
     */
    public function reportUnreadable(int $documentId, ?XmlParseException $exception = null): void
    {
        $this->unreadable[$documentId] = true;
        $this->logger->error('Clinical document not imported: it can not be read', [
            'document_id' => $documentId,
            'exception' => $exception,
        ]);
    }

    /**
     * The documents that were not imported, have no patient yet, and that the current user may open, newest first.
     *
     * Every document in the CCDA category that was never imported is one that the import rejected or didn't finish.
     *
     * The list includes those staged by the CCR and CCD screens before they were removed, and never approved. Those
     * count as imported, and nothing else shows them now.
     *
     * @return list<array{document_id: int, name: string, date: string, type: ?string}>
     */
    public function listForCurrentUser(): array
    {
        $rows = QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                d.id,
                d.name,
                d.date,
                c.id AS category_id,
                c.name AS category_name,
                am.type AS pending_type
            FROM documents AS d
            INNER JOIN categories_to_documents AS cd ON d.id = cd.document_id
            INNER JOIN categories AS c ON cd.category_id = c.id
            LEFT JOIN audit_master AS am
                ON
                    d.audit_master_id = am.id
                    AND am.type IN (11, 13)
                    AND am.approval_status = 1
            WHERE
                (
                    am.id IS NOT NULL
                    OR (d.imported = 0 AND (c.name IN (?, ?, ?) OR c.id = ?))
                )
                AND d.mimetype IN ('text/xml', 'application/xml')
                AND d.deleted = 0
                AND (d.foreign_id = 0 OR d.foreign_id IS NULL)
            ORDER BY d.date DESC, d.id DESC
            SQL,
            [
                ClinicalDocumentType::LegacyCcd->value,
                ClinicalDocumentType::Ccr->value,
                ClinicalDocumentType::Ccda->value,
                self::ROOT_CATEGORY_ID,
            ]
        );

        $documents = [];
        foreach ($rows as $row) {
            $id = is_numeric($row['id']) ? (int) $row['id'] : 0;
            $categoryType = is_string($row['category_name']) ? ClinicalDocumentType::tryFrom($row['category_name']) : null;
            $type = is_numeric($row['pending_type']) ? self::RETIRED_IMPORT_TYPES[(int) $row['pending_type']] ?? null : null;
            $type ??= $categoryType ?? $this->withoutCategory[$id] ?? null;
            if (isset($this->unreadable[$id]) || $type?->isImportable() === true) {
                $type = null;
            } elseif ($type === null) {
                // Some other document in the root category
                continue;
            }
            // The names of uploaded files can identify a patient, so the list follows the document permissions too.
            if (!(new Document($id))->can_access()) {
                continue;
            }
            // By id, since a document can be in more than one category.
            $documents[$id] = [
                'document_id' => $id,
                'name' => is_string($row['name']) && $row['name'] !== '' ? $row['name'] : (string) $id,
                'date' => is_string($row['date']) ? $row['date'] : '',
                'type' => $type?->value,
            ];
        }
        return array_values($documents);
    }

    private static function move(int $documentId, int $destination): void
    {
        $current = array_map(
            static fn(array $row): int => is_numeric($row['category_id']) ? (int) $row['category_id'] : 0,
            QueryUtils::fetchRecords(
                <<<'SQL'
                SELECT cd.category_id
                FROM categories_to_documents AS cd
                INNER JOIN documents AS d ON cd.document_id = d.id
                WHERE
                    cd.document_id = ?
                    AND d.imported = 0
                    AND (d.foreign_id = 0 OR d.foreign_id IS NULL)
                FOR UPDATE
                SQL,
                [$documentId]
            )
        );
        if ($current === []) {
            return;
        }
        if (!in_array($destination, $current, true)) {
            QueryUtils::sqlStatementThrowException(
                'INSERT INTO categories_to_documents (category_id, document_id) VALUES (?, ?)',
                [$destination, $documentId]
            );
        }
        $origin = count($current) === 1 ? $current[0] : self::ROOT_CATEGORY_ID;
        if ($origin !== $destination) {
            QueryUtils::sqlStatementThrowException(
                'DELETE FROM categories_to_documents WHERE category_id = ? AND document_id = ?',
                [$origin, $documentId]
            );
        }
    }

    private function findCategoryId(ClinicalDocumentType $type): ?int
    {
        $id = QueryUtils::fetchSingleValue('SELECT id FROM categories WHERE name = ? ORDER BY id LIMIT 1', 'id', [$type->value]);
        return is_numeric($id) ? (int) $id : null;
    }
}
