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
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Services\Cda\UnassignedDocumentImport;

/**
 * @method \Laminas\Http\Request getRequest()
 * @method \Laminas\Http\Response getResponse()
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

    /*
    * Upload CCD file
    */
    public function uploadAction(): ViewModel
    {
        $request          = $this->getRequest();
        $upload           = $request->getPost('upload');
        $category_details = $this->getCarecoordinationTable()->fetch_cat_id('CCD');
        $failedIds        = [];

        if ($upload == 1) {
            $time_start         = date('Y-m-d H:i:s');
            $obj_doc            = $this->documentsController;
            $cdoc               = $obj_doc->uploadAction($request);
            $uploaded_documents = [];
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $uploaded_documents = $this->getCarecoordinationTable()->fetch_uploaded_documents(['user' => $session->get('authUserID'), 'time_start' => $time_start, 'time_end' => date('Y-m-d H:i:s')]);
            $uploadedId = UnassignedDocumentImport::parseId(array_column($uploaded_documents, 'id')[0] ?? null);
            if ($uploadedId !== null) {
                $this->readDocument($uploadedId)();
            }
        } else {
            $result = \Documents\Plugin\Documents::fetchXmlDocuments();
            foreach ($result as $row) {
                $pendingId = is_array($row) ? UnassignedDocumentImport::parseId($row['doc_id'] ?? null) : null;
                // The document type is absent when the file is not a clinical document.
                if ($pendingId !== null && ($row['doc_type'] ?? null) === 'CCD') {
                    try {
                        $this->importPending($pendingId);
                    } catch (\RuntimeException $e) {
                        // The document stays pending. Import the others, and name this one on the page.
                        $failedIds[] = $pendingId;
                        ServiceContainer::getLogger()->error('Pending CCD not imported', [
                            'documentId' => $pendingId,
                            'exception' => $e,
                        ]);
                    }
                }
            }
        }

        $records = $this->getCarecoordinationTable()->document_fetch(['cat_title' => 'CCD','type' => '13']);
        $view = new ViewModel([
          'records'       => $records,
          'category_id'   => $category_details[0]['id'],
          'file_location' => basename($_FILES['file']['name'] ?? ''),
          'patient_id'    => '00',
          'listenerObject' => $this->listenerObject,
          'failedIds'     => $failedIds,
        ]);
        sleep(1);
        return $view;
    }

    /**
     * Stage one unassigned document, named by the request's document_id, for review.
     *
     * The upload and batch paths call readDocument() directly. They choose the document themselves.
     */
    public function importAction(): JsonModel
    {
        $request = $this->getRequest();
        $import = new UnassignedDocumentImport(
            'CCD',
            'ccd-import',
            $this->readDocument(...),
            SessionWrapperFactory::getInstance()->getActiveSession(),
            EventAuditLogger::getInstance(),
            ServiceContainer::getLogger(),
        );
        $refusal = $import->import(
            $request->getQuery('csrf_token_form') ?? $request->getPost('csrf_token_form'),
            $request->getQuery('document_id') ?? $request->getPost('document_id'),
        );
        if ($refusal !== null) {
            AccessDeniedHelper::logDenial("CcdController::importAction: $refusal");
            $this->getResponse()->setStatusCode(403);
        }

        // Laminas reports an error if an action returns no response at all.
        $view = new JsonModel();
        $view->setTerminal(true);
        return $view;
    }

    /** Stage one waiting document and move it to the CCD category, or change nothing. */
    private function importPending(int $documentId): void
    {
        // Reading a stored document commits any open transaction, so do it before opening one.
        $stage = $this->readDocument($documentId);
        QueryUtils::inTransaction(function () use ($stage, $documentId): void {
            $stage();
            $this->getDocumentsTable()->updateDocumentCategoryUsingCatname('CCD', $documentId);
        });
    }

    /**
     * Read and parse a stored CCD.
     *
     * @return \Closure(): void writes the parsed CCD to the audit tables, where it waits for review
     */
    private function readDocument(int $documentId): \Closure
    {
        $content = $this->getCarecoordinationTable()->getDocument($documentId);
        try {
            $xml = (new \Laminas\Config\Reader\Xml())->fromString($content);
        } catch (\Laminas\Config\Exception\RuntimeException $e) {
            // The reader leaves its error handler in place when it can't read the file.
            restore_error_handler();
            throw $e;
        }
        return function () use ($xml, $documentId): void {
            $this->getCcdTable()->import($xml, $documentId);
        };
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
