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
use OpenEMR\Common\Session\SessionWrapperFactory;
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

    /*
    * Upload CCD file
    */
    public function uploadAction(): ViewModel
    {
        $request          = $this->getRequest();
        $upload           = $request->getPost('upload');
        $category_details = $this->getCarecoordinationTable()->fetch_cat_id('CCD');

        if ($upload == 1) {
            $time_start         = date('Y-m-d H:i:s');
            $obj_doc            = $this->documentsController;
            $cdoc               = $obj_doc->uploadAction($request);
            $uploaded_documents = [];
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            $uploaded_documents = $this->getCarecoordinationTable()->fetch_uploaded_documents(['user' => $session->get('authUserID'), 'time_start' => $time_start, 'time_end' => date('Y-m-d H:i:s')]);
            if ($uploaded_documents[0]['id'] > 0) {
                $_REQUEST["document_id"]    = $uploaded_documents[0]['id'];
                $_REQUEST["batch_import"]   = 'YES';
                $this->importAction();
            }
        } else {
            $result = \Documents\Plugin\Documents::fetchXmlDocuments();
            foreach ($result as $row) {
                if ($row['doc_type'] == 'CCD') {
                    $_REQUEST["document_id"] = $row['doc_id'];
                    $this->importAction();
                    $this->documentsController->getDocumentsTable()->updateDocumentCategoryUsingCatname($row['doc_type'], $row['doc_id']);
                }
            }
        }

        $records = $this->getCarecoordinationTable()->document_fetch(['cat_title' => 'CCD','type' => '13']);
        $view = new ViewModel([
          'records'       => $records,
          'category_id'   => $category_details[0]['id'],
          'file_location' => basename($_FILES['file']['name'] ?? ''),
          'patient_id'    => '00',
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
        if ($request->getQuery('document_id')) {
            $_REQUEST["document_id"] = $request->getQuery('document_id');
            $category_details          = $this->getCarecoordinationTable()->fetch_cat_id('CCD');
            $this->getDocumentsTable()->updateDocumentCategory($category_details[0]['id'], $_REQUEST["document_id"]);
        }

        $document_id                      =    $_REQUEST["document_id"];
        $xml_content                      =    $this->getCarecoordinationTable()->getDocument($document_id);

        // CCD documents don't carry large embedded files, so keep libxml's size and depth limits.
        $xmltoarray                       =    new XmlExtended(allowHugeDocuments: false);
        $array                            =    $xmltoarray->fromString($xml_content);

        $this->getCcdTable()->import($array, $document_id);

        // we return just empty Json, otherwise it triggers an error if we don't return some kind of HTTP response.
        $view = new \Laminas\View\Model\JsonModel();
        $view->setTerminal(true);
        return $view;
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
