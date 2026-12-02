<?php

/**
 * Data behind the "Folders" view of the Documents page (C_Document::list_data_action()).
 *
 * Lists the document folders the current user may open and the documents of one patient that sit in them. The
 * access decision and the folder-name translation are passed in, so the rules can be tested without a session.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

declare(strict_types=1);

namespace OpenEMR\Services;

use Closure;
use OpenEMR\Common\Database\QueryUtils;

final readonly class DocumentFolderListService
{
    private const PATH_SEPARATOR = " \u{203A} ";

    /** @var int a folder path never gets deeper than this, whatever the data says */
    private const MAX_DEPTH = 32;

    /**
     * @param Closure(string): bool $canOpenFolder  whether the user may open a folder with this aco_spec
     * @param Closure(string): string $translateName translated name of a folder
     */
    public function __construct(
        private Closure $canOpenFolder,
        private Closure $translateName,
    ) {
    }

    /**
     * The folders the user may open, and the same folders by id.
     *
     * The root entry is only the tree's anchor, so it is not listed. The path of a folder is built only from the
     * folders the user may open: a parent the user cannot open is left out of it.
     *
     * @param array<array<mixed>> $rows categories rows (id, name, parent, aco_spec) in tree order
     * @return array{categories: list<array{id: int, name: string, parent: int, path: string}>, accessible: array<int, true>}
     */
    public function foldersFromRows(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[self::int($row['id'] ?? null)] = $row;
        }

        $accessible = [];
        foreach ($byId as $id => $row) {
            if (self::int($row['parent'] ?? null) !== 0 && ($this->canOpenFolder)(self::string($row['aco_spec'] ?? null))) {
                $accessible[$id] = true;
            }
        }

        $categories = [];
        foreach (array_keys($accessible) as $id) {
            $row = $byId[$id];
            $categories[] = [
                'id' => $id,
                'name' => ($this->translateName)(self::string($row['name'] ?? null)),
                'parent' => self::int($row['parent'] ?? null),
                'path' => $this->pathOf($id, $byId, $accessible),
            ];
        }

        return ['categories' => $categories, 'accessible' => $accessible];
    }

    /**
     * @param array<int, array<mixed>> $byId
     * @param array<int, true> $accessible
     */
    private function pathOf(int $id, array $byId, array $accessible): string
    {
        $names = [];
        $depth = 0;
        while (isset($byId[$id]) && self::int($byId[$id]['parent'] ?? null) !== 0 && $depth++ < self::MAX_DEPTH) {
            if (isset($accessible[$id])) {
                array_unshift($names, ($this->translateName)(self::string($byId[$id]['name'] ?? null)));
            }
            $id = self::int($byId[$id]['parent'] ?? null);
        }
        return implode(self::PATH_SEPARATOR, $names);
    }

    /**
     * Whether a patient id stands for no patient (the New Documents uploads): "0", "00" and every other number that
     * casts to 0. documentQuery() lists the documents of no patient for exactly these ids, so a caller that needs to
     * know who may see them asks here.
     */
    public static function isNoPatient(string $patientId): bool
    {
        return is_numeric($patientId) && (int) $patientId === 0;
    }

    /**
     * The query for the live documents of one patient, or of no patient (see isNoPatient()), and its bound values.
     *
     * @return array{sql: string, binds: list<int>}|null null when the patient id is not a number
     */
    public function documentQuery(string $patientId): ?array
    {
        if (!is_numeric($patientId)) {
            return null;
        }
        $sql = 'SELECT d.`id`, d.`name`, d.`docdate`, d.`date`, d.`size`, d.`mimetype`, c2d.`category_id`'
            . ' FROM `documents` AS d'
            . ' INNER JOIN `categories_to_documents` AS c2d ON c2d.`document_id` = d.`id`'
            . ' WHERE d.`deleted` = 0 AND ';
        $binds = [];
        if (self::isNoPatient($patientId)) {
            $sql .= '(d.`foreign_id` = 0 OR d.`foreign_id` IS NULL)';
        } else {
            $sql .= 'd.`foreign_id` = ?';
            $binds[] = (int) $patientId;
        }
        $sql .= ' ORDER BY d.`docdate` DESC, d.`id` DESC';

        return ['sql' => $sql, 'binds' => $binds];
    }

    /**
     * Folders and documents for the Folders view.
     *
     * @param string $patientId pid, or "0" for documents that belong to no patient
     * @param string $webroot site web root, for the document links
     * @param Closure(int, string, int, string): string $viewLink the link a listener wants for a document (document id,
     *        name, folder id, stock view link), or '' to keep the stock link
     * @return array{categories: list<array{id: int, name: string, parent: int, path: string}>, documents: list<array<string, mixed>>}
     */
    public function listData(string $patientId, string $webroot, Closure $viewLink): array
    {
        $folders = $this->foldersFromRows(QueryUtils::fetchRecords(
            'SELECT `id`, `name`, `parent`, `aco_spec` FROM `categories` ORDER BY `lft`'
        ));
        $paths = [];
        foreach ($folders['categories'] as $folder) {
            $paths[$folder['id']] = $folder['path'];
        }

        $documents = [];
        $query = $this->documentQuery($patientId);
        if ($query !== null) {
            $base = $webroot . '/controller.php?document';
            $pidParam = '&patient_id=' . urlencode($patientId);
            foreach (QueryUtils::fetchRecords($query['sql'], $query['binds']) as $row) {
                $categoryId = self::int($row['category_id'] ?? null);
                if (!isset($folders['accessible'][$categoryId])) {
                    continue;
                }
                $documentId = self::int($row['id'] ?? null);
                $documentName = self::string($row['name'] ?? null);
                $stockViewUrl = $base . '&view' . $pidParam . '&doc_id=' . $documentId;
                $listenerUrl = $viewLink($documentId, $documentName, $categoryId, $stockViewUrl);
                $viewUrl = $listenerUrl !== '' ? $listenerUrl : $stockViewUrl;

                $docDate = self::string($row['docdate'] ?? null);
                if ($docDate === '' || str_starts_with($docDate, '0000')) {
                    $docDate = substr(self::string($row['date'] ?? null), 0, 10);
                }
                $retrieveUrl = $base . '&retrieve' . $pidParam . '&document_id=' . $documentId;
                $documents[] = [
                    'id' => $documentId,
                    'name' => $documentName,
                    'category_id' => $categoryId,
                    'path' => $paths[$categoryId] ?? '',
                    'date' => $docDate,
                    'size' => self::int($row['size'] ?? null),
                    'mimetype' => self::string($row['mimetype'] ?? null),
                    'view_url' => $viewUrl,
                    // A listener (the Carecoordination viewer for a CCDA, for example) took over the document link.
                    'view_custom' => $viewUrl !== $stockViewUrl,
                    'retrieve_url' => $retrieveUrl . '&as_file=false',
                    'download_url' => $retrieveUrl . '&as_file=true',
                ];
            }
        }

        return ['categories' => $folders['categories'], 'documents' => $documents];
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
