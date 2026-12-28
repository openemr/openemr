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
     * The root entry is only the tree's anchor, so it is not listed as a folder; documents filed in it can still be
     * shown (see `roots`). The path and the parent of a folder are built only from the folders the user may open: a
     * parent the user cannot open is left out of the path, and the nearest folder above it that the user can open
     * becomes the parent (0 when there is none), so the folder stays under what it is listed below.
     *
     * `hide_key` is the lower-case name of the folder before translation, which is what the "hide while empty"
     * setting names. `restricted` holds the folders the user may not open, for the document check of listData().
     *
     * @param array<array<mixed>> $rows categories rows (id, name, parent, aco_spec) in tree order
     * @return array{categories: list<array{id: int, name: string, hide_key: string, parent: int, path: string}>, accessible: array<int, true>, roots: array<int, true>, restricted: array<int, true>}
     */
    public function foldersFromRows(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $byId[self::int($row['id'] ?? null)] = $row;
        }

        $accessible = [];
        $roots = [];
        $restricted = [];
        foreach ($byId as $id => $row) {
            $canOpen = ($this->canOpenFolder)(self::string($row['aco_spec'] ?? null));
            if (!$canOpen) {
                $restricted[$id] = true;
            } elseif (self::int($row['parent'] ?? null) !== 0) {
                $accessible[$id] = true;
            } else {
                $roots[$id] = true;
            }
        }

        $categories = [];
        foreach (array_keys($accessible) as $id) {
            $row = $byId[$id];
            $name = self::string($row['name'] ?? null);
            $categories[] = [
                'id' => $id,
                'name' => ($this->translateName)($name),
                'hide_key' => mb_strtolower($name),
                'parent' => $this->accessibleParentOf($id, $byId, $accessible),
                'path' => $this->pathOf($id, $byId, $accessible),
            ];
        }

        return ['categories' => $categories, 'accessible' => $accessible, 'roots' => $roots, 'restricted' => $restricted];
    }

    /**
     * The nearest folder above this one that the user may open, or 0.
     *
     * @param array<int, array<mixed>> $byId
     * @param array<int, true> $accessible
     */
    private function accessibleParentOf(int $id, array $byId, array $accessible): int
    {
        $depth = 0;
        $parent = self::int(($byId[$id] ?? [])['parent'] ?? null);
        while ($parent !== 0 && !isset($accessible[$parent]) && $depth++ < self::MAX_DEPTH) {
            $parent = self::int(($byId[$parent] ?? [])['parent'] ?? null);
        }
        return isset($accessible[$parent]) ? $parent : 0;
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
     * Whether a patient id stands for no patient (the New Documents uploads): "0", "00" and every other run of
     * digits that is 0. documentQuery() lists the documents of no patient for exactly these ids, so a caller that
     * needs to know who may see them asks here. An id is a run of decimal digits; "7.5" or "0x1" is no id at all.
     */
    public static function isNoPatient(string $patientId): bool
    {
        return ctype_digit($patientId) && (int) $patientId === 0;
    }

    /**
     * The query for the live documents of one patient, or of no patient (see isNoPatient()), and its bound values.
     *
     * @return array{sql: string, binds: list<int>}|null null when the patient id is not a run of decimal digits
     */
    public function documentQuery(string $patientId): ?array
    {
        if (!ctype_digit($patientId)) {
            return null;
        }
        $sql = 'SELECT d.`id`, d.`name`, d.`docdate`, d.`date`, d.`size`, d.`mimetype`, d.`foreign_id`, c2d.`category_id`'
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
     * A document is listed only when the user may open every folder it is filed in, as Document::can_access() decides
     * when the document is opened; it is listed once for each folder it is filed in that the user can see (a folder
     * below the root, or the root itself, which has no entry in `categories` and gives an empty path).
     *
     * @return array{categories: list<array{id: int, name: string, hide_key: string, parent: int, path: string}>, documents: list<array<string, mixed>>}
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
            $rows = QueryUtils::fetchRecords($query['sql'], $query['binds']);
            // A document filed in one folder the user cannot open is not listed in any of its folders.
            $blocked = [];
            foreach ($rows as $row) {
                if (isset($folders['restricted'][self::int($row['category_id'] ?? null)])) {
                    $blocked[self::int($row['id'] ?? null)] = true;
                }
            }
            foreach ($rows as $row) {
                $categoryId = self::int($row['category_id'] ?? null);
                if (!isset($folders['accessible'][$categoryId]) && !isset($folders['roots'][$categoryId])) {
                    continue;
                }
                $documentId = self::int($row['id'] ?? null);
                if (isset($blocked[$documentId])) {
                    continue;
                }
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
                    // C_Document::move_action_process() refuses a document without a patient id (foreign_id NULL).
                    'can_move' => $row['foreign_id'] !== null,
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
