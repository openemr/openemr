<?php

/**
 * interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/CcdController.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Riju KP <rijukp@zhservices.com>
 * @copyright Copyright (c) 2014 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Carecoordination\Controller;

use Application\Listener\Listener;
use Carecoordination\Model\CarecoordinationTable;
use Carecoordination\Model\CcdTable;
use Documents\Controller\DocumentsController;
use Documents\Model\DocumentsTable;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Services\Cda\XmlExtended;

/**
 * @method \Laminas\Http\Request getRequest()
 */
class CcdController extends AbstractActionController
{
    protected Listener $listenerObject;

    public function __construct(
        protected CcdTable $ccdTable,
        protected CarecoordinationTable $carecoordinationTable,
        protected DocumentsTable $documentsTable,
        private readonly DocumentsController $documentsController
    ) {

        $this->listenerObject = new Listener();
    }

    /**
     * Upload a CCD file, or import the pending CCD documents and list them.
     *
     * @return ViewModel|Response JSON saying whether the file was imported for an upload, otherwise the list page
     */
    public function uploadAction(): ViewModel|Response
    {
        $request          = $this->getRequest();
        $upload           = $request->getPost('upload');
        $category_details = $this->getCarecoordinationTable()->fetch_cat_id('CCD');
        $unreadable       = 0;

        if ($upload == 1) {
            $imported = false;
            $ccdCategoryId = $this->ccdCategoryId(null);
            $post = $request->getPost();
            if ($ccdCategoryId !== null && $post instanceof \Laminas\Stdlib\ParametersInterface) {
                // Save into the CCD category whatever category the browser sent, so the document is
                // where the CCD list looks for it.
                $post->set('document_category', $ccdCategoryId);
                // Import the document this request saved, by its id, so the result belongs to this file.
                $savedIds = $this->documentsController->storeUploadedDocuments($request);
                if ($savedIds !== []) {
                    $_REQUEST["document_id"]    = $savedIds[0];
                    $_REQUEST["batch_import"]   = 'YES';
                    $imported = $this->importDocument((string) $savedIds[0]);
                }
            }
            // The uploader reads this to tell staff about a file that was saved but not imported.
            $response = new Response();
            $response->getHeaders()->addHeaderLine('Content-Type', 'application/json');
            $response->setContent(Json::encode(['imported' => $imported]));
            return $response;
        } else {
            $result = \Documents\Plugin\Documents::fetchXmlDocuments();
            foreach ($result as $row) {
                if ($row['doc_type'] == 'CCD') {
                    $docId = self::parseDocumentId($row['doc_id']);
                    $_REQUEST["document_id"] = $docId;
                    // Skip a document that can't be imported, so it doesn't stop the rest of the batch.
                    // It keeps its category, so it stays where staff can find and replace it.
                    if (!$this->importDocument($docId)) {
                        $unreadable++;
                        continue;
                    }
                    $this->documentsController->getDocumentsTable()->updateDocumentCategoryUsingCatname($row['doc_type'], $docId);
                }
            }
        }

        $records = $this->getCarecoordinationTable()->document_fetch(['cat_title' => 'CCD','type' => '13']);
        $view = new ViewModel([
          'records'       => $records,
          'category_id'   => $category_details[0]['id'],
          'file_location' => basename($_FILES['file']['name'] ?? ''),
          'patient_id'    => '00',
          'unreadable'    => $unreadable,
          'listenerObject' => $this->listenerObject
        ]);
        sleep(1);
        return $view;
    }

    /*
    * Function to import the data CCD file to audit tables.
    *
    * @param    document_id     integer value
    */
    public function importAction(): JsonModel
    {
        $request     = $this->getRequest();
        $documentId  = $request->getQuery('document_id');
        if ($documentId) {
            $documentId = self::parseDocumentId($documentId);
            $_REQUEST["document_id"] = $documentId;
            $imported = $this->importDocument($documentId, moveToCcdCategory: true);
        } else {
            $imported = $this->importDocument(self::parseDocumentId($_REQUEST["document_id"]));
        }

        // Return JSON, otherwise it triggers an error if we don't return some kind of HTTP response.
        $view = new JsonModel(['imported' => $imported]);
        $view->setTerminal(true);
        return $view;
    }

    /**
     * Parse a document id from the request or a query row.
     *
     * @throws \UnexpectedValueException if the value isn't an int or string
     */
    private static function parseDocumentId(mixed $value): string
    {
        if (!is_int($value) && !is_string($value)) {
            throw new \UnexpectedValueException('Document id must be an int or a string');
        }
        return (string) $value;
    }

    /**
     * Read a stored CCD and stage it in the audit tables.
     *
     * Every import path comes through here, so the CCD category check applies to all of them. Reading
     * the document also checks access to its current category.
     *
     * @param bool $moveToCcdCategory move the document into the CCD category once it has been read, so
     *     one that can't be read stays where it was
     * @return bool false if the document wasn't staged
     */
    private function importDocument(string $documentId, bool $moveToCcdCategory = false): bool
    {
        $ccdCategoryId = $this->ccdCategoryId($documentId);
        if ($ccdCategoryId === null) {
            return false;
        }
        $array = $this->readDocument($documentId);
        if ($array === null) {
            return false;
        }
        if ($moveToCcdCategory) {
            $this->getDocumentsTable()->updateDocumentCategory($ccdCategoryId, $documentId);
        }
        $this->getCcdTable()->import($array, $documentId);
        return true;
    }

    /**
     * The CCD category's id, when the category exists and the user can access it.
     *
     * A blank ACL on the category allows everyone, as it does for any document category. A missing
     * category refuses the import.
     *
     * @param ?string $documentId the document being imported, for the log
     * @return ?string null if the import must be refused
     */
    private function ccdCategoryId(?string $documentId): ?string
    {
        $category = $this->getCarecoordinationTable()->fetch_cat_id('CCD')[0] ?? null;
        $id = is_array($category) ? ($category['id'] ?? null) : null;
        $acoSpec = is_array($category) ? ($category['aco_spec'] ?? null) : null;
        if ((!is_int($id) && !is_string($id)) || !is_string($acoSpec)) {
            ServiceContainer::getLogger()->error('CCD import refused: the CCD document category is missing', [
                'document_id' => $documentId,
            ]);
            return null;
        }
        if (!AclMain::aclCheckAcoSpec($acoSpec)) {
            ServiceContainer::getLogger()->warning('CCD import refused: no access to the CCD category', [
                'document_id' => $documentId,
            ]);
            return null;
        }
        return (string) $id;
    }

    /**
     * Read a stored CCD into an array, logging why when it can't be read.
     *
     * @return array<string, mixed>|null null if the document isn't well-formed XML or uses XInclude
     */
    private function readDocument(string $documentId): ?array
    {
        $xml_content = $this->getCarecoordinationTable()->getDocument($documentId);
        try {
            // CCD documents don't carry large embedded files, so keep libxml's size and depth limits.
            return (new XmlExtended(allowHugeDocuments: false))->fromString($xml_content);
        } catch (\RuntimeException $e) {
            ServiceContainer::getLogger()->error('CCD document could not be read and was not imported', [
                'document_id' => $documentId,
                'exception' => $e,
            ]);
            return null;
        }
    }
    /**
     * Table gateway
     *
     * @return \Carecoordination\Model\CcdTable
     */
    public function getCcdTable()
    {
        return $this->ccdTable;
    }
    public function getCarecoordinationTable(): CarecoordinationTable
    {
        return $this->carecoordinationTable;
    }

    public function getDocumentsTable(): DocumentsTable
    {
        return $this->documentsTable;
    }
}
