<?php

/**
 * The ID Card / Photos card: the patient's documents in the photo category, then up to
 * three in the ID card category, newest first. Shown when there is at least one.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    David Eschelbacher <psoas@tampabay.rr.com>
 * @copyright Copyright (c) 2026 David Eschelbacher <psoas@tampabay.rr.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Patient\Cards\Registry;

use OpenEMR\Common\Database\QueryUtils;

final readonly class PhotosCard implements PatientCard
{
    public const ID = 'photos';

    public const ELEMENT_ID = 'photos_ps_expand';

    /** Extensions drawn as a picture; other files get a View button. */
    private const VIEWABLE = ['png', 'jpg', 'jpeg', 'bmp'];

    public function id(): string
    {
        return self::ID;
    }

    public function view(PatientCardContext $context): ?CardView
    {
        $photoCategory = $context->globals->getString('patient_photo_category_name');
        $idCardCategory = $context->globals->getString('patient_id_category_name');
        $images = [
            ...$this->images($context->pid, $photoCategory, null),
            ...$this->images($context->pid, $idCardCategory, 3),
        ];
        if ($images === []) {
            return null;
        }

        return new CardView('patient/card/photo.html.twig', [
            'title' => xl('ID Card / Photos'),
            'id' => self::ELEMENT_ID,
            'initiallyCollapsed' => $context->collapsed(self::ELEMENT_ID),
            'btnLabel' => 'Edit',
            'linkMethod' => 'javascript',
            'bodyClass' => 'collapse show',
            'auth' => false,
            'pid' => $context->pid,
            'images' => $images,
            'thumbnails' => $context->globals->getBoolean('generate_doc_thumb'),
            ...$context->injections('patient_photo'),
        ]);
    }

    /**
     * The patient's documents in a category (by name), to show as images. With a limit,
     * the newest ones.
     *
     * @return list<array{docId: int, category: string, name: string, viewable: bool}>
     */
    private function images(int $pid, string $category, ?int $limit): array
    {
        if ($category === '') {
            return [];
        }

        $sql = "SELECT d.id, d.name FROM documents AS d
            JOIN categories_to_documents AS cd ON cd.document_id = d.id
            JOIN categories AS c ON c.id = cd.category_id
            WHERE c.name LIKE ? AND d.foreign_id = ? AND d.deleted = 0";
        $binds = [$category, $pid];
        if ($limit !== null) {
            $sql .= ' ORDER BY d.date DESC LIMIT ?';
            $binds[] = $limit;
        }

        $images = [];
        foreach (QueryUtils::fetchRecords($sql, $binds) as $row) {
            $docId = $row['id'] ?? null;
            if (!is_numeric($docId)) {
                continue;
            }
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $images[] = [
                'docId' => (int) $docId,
                'category' => $category,
                'name' => $name,
                'viewable' => in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), self::VIEWABLE, true),
            ];
        }

        return $images;
    }
}
