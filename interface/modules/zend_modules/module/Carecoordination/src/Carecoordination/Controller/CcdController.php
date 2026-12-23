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
            // Import the document this request saved, by its id, so the result belongs to this file.
            $savedIds = $this->documentsController->storeUploadedDocuments($request);
            $imported = false;
            if ($savedIds !== []) {
                $_REQUEST["document_id"]    = $savedIds[0];
                $_REQUEST["batch_import"]   = 'YES';
                $imported = $this->importDocument((string) $savedIds[0]);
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
                    // Skip a document that can't be read, so it doesn't stop the rest of the batch.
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
            // Staging moves the document into the CCD category, so the user needs access to that
            // category as well as the document's own. Read the document before moving it, so one that
            // can't be read stays where it was.
            $category_details = $this->getCarecoordinationTable()->fetch_cat_id('CCD');
            $ccdCategory = $category_details[0] ?? [];
            $acoSpec = is_array($ccdCategory) && is_string($ccdCategory['aco_spec'] ?? null) ? $ccdCategory['aco_spec'] : '';
            if (AclMain::aclCheckAcoSpec($acoSpec)) {
                $array = $this->readDocument($documentId);
            } else {
                ServiceContainer::getLogger()->warning('CCD import refused: no access to the CCD category', [
                    'document_id' => $documentId,
                ]);
                $array = null;
            }
            $imported = $array !== null;
            if ($imported) {
                $this->getDocumentsTable()->updateDocumentCategory($category_details[0]['id'], $documentId);
                $this->getCcdTable()->import($array, $documentId);
            }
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
     * @return bool false if the document couldn't be read, so nothing was staged
     */
    private function importDocument(string $documentId): bool
    {
        $array = $this->readDocument($documentId);
        if ($array === null) {
            return false;
        }
        $this->getCcdTable()->import($array, $documentId);
        return true;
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
