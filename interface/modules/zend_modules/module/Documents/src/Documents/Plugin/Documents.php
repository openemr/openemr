<?php

/**
 * interface/modules/zend_modules/module/Documents/src/Documents/Plugin/Documents.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Basil PT <basil@zhservices.com>
 * @copyright Copyright (c) 2013 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Documents\Plugin;

use Documents\Model\DocumentsTable;
use Laminas\Mvc\Controller\Plugin\AbstractPlugin;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Documents\DocumentController;
use OpenEMR\Services\Cda\ClinicalDocumentType;

require_once(OEGlobalsBag::getInstance()->getProjectDir() . "/controllers/C_Document.class.php");

class Documents extends AbstractPlugin
{
    protected $documentsTable;

    /**
     * Documents Table Object
     **/
    public function __construct()
    {
        $this->documentsTable = new DocumentsTable();
    }

    /**
     * getDocument Retrieve Documents from Couch/HDD
     *
     * @param int $documentId Document ID
     * @param bool $doEncryption Download Encrypted File
     * @param  String $encryption_key Key for Document Encryption
     * @return string File Content, empty when the file can't be read
     */
    public static function getDocument($documentId, $doEncryption = false, $encryption_key = ''): string
    {
        // Load the document's owning pid first so retrieve_action()'s
        // pid-vs-document check actually runs. An empty $patient_id string
        // trips an escape hatch in DocumentController::retrieve_action() that
        // collapses the ownership assertion to 0===0 — defense in depth
        // against a controller that forgets its own ownership gate.
        $d = new Document((int) $documentId);
        $foreignId = (int) $d->get_foreign_id();
        $obj = new DocumentController();
        $obj->onReturnRetrieveKey();
        $content = $obj->retrieve_action((string) $foreignId, $documentId, true, true, true);
        return is_string($content) ? $content : '';
    }

    /**
     * Unassigned XML documents that wait in the root category, and what kind of document each is.
     *
     * @return list<array{doc_id: int, doc_type: ?ClinicalDocumentType, is_readable: bool}>
     */
    public static function fetchXmlDocuments(): array
    {
        // The batch import that consumes this list hands each id to
        // importAction() under batchContext, which skips the usual
        // `foreign_id === 0` check that external callers get. Enforce the
        // unassigned-document precondition at the source so an
        // already-assigned XML can never be re-imported and reclassified by
        // a later batch pass. The import checks it again when it claims the
        // document, since that can be a while after this list is built.
        $query = "SELECT doc.id, doc.mimetype
	    FROM categories_to_documents AS cat_doc
	    JOIN documents AS doc
	        ON doc.imported = 0
	        AND doc.deleted = 0
	        AND doc.id = cat_doc.document_id
	        AND doc.mimetype IN ('text/xml', 'application/xml')
	        AND (doc.foreign_id = 0 OR doc.foreign_id IS NULL)
	    WHERE cat_doc.category_id = 1";
        $result = QueryUtils::fetchRecords($query);
        $module = [];
        foreach ($result as $row) {
            $documentId = is_numeric($row['id']) ? (int) $row['id'] : 0;
            // Reading one the user may not open would end the request, and with it the whole page.
            if (!(new Document($documentId))->can_access()) {
                continue;
            }
            $content = self::getDocument($documentId);
            $type = ClinicalDocumentType::tryFromContent($content);
            $isImportedHere = $row['mimetype'] === 'text/xml';
            // The C-CDA import repairs some markup before it parses a document, so it decides for itself.
            $isReadable = ($isImportedHere && $type?->isImportable() === true) || ClinicalDocumentType::isValidXml($content);
            if (!$isImportedHere && $isReadable && $type?->isImportable() !== false) {
                // application/xml is scanned only for files that are broken, or that wait here for their category.
                continue;
            }
            $module[] = [
                'doc_id' => $documentId,
                'doc_type' => $isReadable ? $type : null,
                'is_readable' => $isReadable,
            ];
        }

        return $module;
    }
}
