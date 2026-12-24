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
use OpenEMR\Services\Cda\CcdImporter;
use OpenEMR\Services\Cda\CcdImportStore;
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
        $importer         = $this->ccdImporter();

        if ($upload == 1) {
            $imported = false;
            $ccdCategoryId = $importer->ccdCategoryId(null);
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
                    $imported = $importer->import((string) $savedIds[0]);
                }
            }
            // The uploader reads this to tell staff about a file that was saved but not imported.
            $response = new Response();
            $response->getHeaders()->addHeaderLine('Content-Type', 'application/json');
            $response->setContent(Json::encode(['imported' => $imported]));
            return $response;
        }

        $pending = [];
        foreach (\Documents\Plugin\Documents::fetchXmlDocuments() as $row) {
            if ($row['doc_type'] == 'CCD') {
                $pending[] = self::parseDocumentId($row['doc_id']);
            }
        }
        // A refused document keeps its category, so it is listed here until staff replace it.
        $notImported = array_map(
            static fn(string $documentId): array => ['id' => $documentId, 'name' => self::documentName($documentId)],
            $importer->importPending($pending)
        );

        $records = $this->getCarecoordinationTable()->document_fetch(['cat_title' => 'CCD','type' => '13']);
        $view = new ViewModel([
          'records'       => $records,
          'category_id'   => $category_details[0]['id'],
          'file_location' => basename($_FILES['file']['name'] ?? ''),
          'patient_id'    => '00',
          'not_imported'  => $notImported,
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
            $imported = $this->ccdImporter()->import($documentId, moveToCcdCategory: true);
        } else {
            $imported = $this->ccdImporter()->import(self::parseDocumentId($_REQUEST["document_id"]));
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
     * A stored document's file name, for listing it to staff.
     */
    private static function documentName(string $documentId): string
    {
        if (!ctype_digit($documentId)) {
            return '';
        }
        $name = (new \Document((int) $documentId))->get_name();
        return is_string($name) ? $name : '';
    }

    /**
     * The CCD importer, backed by this module's tables.
     */
    private function ccdImporter(): CcdImporter
    {
        $store = new readonly class (
            $this->getCarecoordinationTable(),
            $this->getDocumentsTable(),
            $this->getCcdTable(),
        ) implements CcdImportStore {
            /**
             * Keep the module tables the import reads and writes.
             */
            public function __construct(
                private CarecoordinationTable $carecoordinationTable,
                private DocumentsTable $documentsTable,
                private CcdTable $ccdTable,
            ) {
            }

            /**
             * @return array{id: string, acoSpec: string}|null
             */
            public function ccdCategory(): ?array
            {
                $category = $this->carecoordinationTable->fetch_cat_id('CCD')[0] ?? null;
                $id = is_array($category) ? ($category['id'] ?? null) : null;
                $acoSpec = is_array($category) ? ($category['aco_spec'] ?? null) : null;
                if ((!is_int($id) && !is_string($id)) || !is_string($acoSpec)) {
                    return null;
                }
                return ['id' => (string) $id, 'acoSpec' => $acoSpec];
            }

            public function canAccess(string $acoSpec): bool
            {
                return AclMain::aclCheckAcoSpec($acoSpec);
            }

            public function fetchDocument(string $documentId): string
            {
                // Goes through C_Document::retrieve_action(), which denies a document the user
                // can't access in its current category.
                return CarecoordinationTable::getDocument($documentId);
            }

            public function moveToCategory(string $documentId, string $categoryId): void
            {
                $this->documentsTable->updateDocumentCategory($categoryId, $documentId);
            }

            /**
             * @param array<string, mixed> $document
             */
            public function stage(array $document, string $documentId): void
            {
                $this->ccdTable->import($document, $documentId);
            }
        };

        return new CcdImporter($store, new XmlExtended(allowHugeDocuments: false), ServiceContainer::getLogger());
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
