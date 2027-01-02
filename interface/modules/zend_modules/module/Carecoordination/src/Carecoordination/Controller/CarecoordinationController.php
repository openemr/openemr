<?php

/**
 * interface/modules/zend_modules/module/Carecoordination/src/Carecoordination/Controller/CarecoordinationController.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Vinish K <vinish@zhservices.com>
 * @author    Chandni Babu <chandnib@zhservices.com>
 * @author    Riju KP <rijukp@zhservices.com>
 * @copyright Copyright (c) 2014 Z&H Consultancy Services Private Limited <sam@zhservices.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace Carecoordination\Controller;

use Application\Listener\Listener;
use Application\Model\ApplicationTable;
use Application\Plugin\CommonPlugin;
use Carecoordination\Model\CarecoordinationTable;
use Documents\Controller\DocumentsController;
use Laminas\Http\Response;
use Laminas\Mvc\Controller\AbstractActionController;
use Laminas\Stdlib\Parameters;
use Laminas\View\Model\JsonModel;
use Laminas\View\Model\ViewModel;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Logging\EventAuditLogger;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Utils\Json;
use OpenEMR\Common\Utils\ValidationUtils;
use OpenEMR\Common\Utils\XmlParseException;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Documents\Document;
use OpenEMR\Services\Cda\CdaValidateDocuments;
use OpenEMR\Services\Cda\ClinicalDocumentImportGuard;
use OpenEMR\Services\Cda\ClinicalDocumentType;
use OpenEMR\Services\Cda\UnimportedClinicalDocumentService;

/**
 * @method \Application\Plugin\CommonPlugin CommonPlugin()
 * @method \Documents\Plugin\Documents Documents()
 * @method \Laminas\Http\Request getRequest()
 * @method \Laminas\Http\Response getResponse()
 */
class CarecoordinationController extends AbstractActionController
{
    use CarecoordAuthzTrait;

    private readonly Listener $listenerObject;

    private readonly string $date_format;

    /**
     * Set to true by uploadAction() when calling importAction() internally
     * for pre-approval batch imports (one call per unassigned CCDA upload).
     * The import handler consults this flag — never a request parameter —
     * to decide whether to skip the CSRF check that external HTTP callers
     * must pass.
     */
    private bool $internalBatchContext = false;

    /**
     * When uploadAction() invokes importAction() internally for a batch
     * import, the target document id is handed to the handler through
     * this property — never through `$_REQUEST`. Laminas populates the
     * request's query and post bags from `$_GET`/`$_POST` at build time
     * and does not re-read `$_REQUEST`, so passing the id through the
     * request globals is both unsafe and (post-refactor) ignored.
     */
    private ?int $internalBatchDocId = null;

    private readonly UnimportedClinicalDocumentService $unimportedDocuments;

    public function __construct(private readonly CarecoordinationTable $carecoordinationTable, private readonly DocumentsController $documentsController)
    {
        $this->listenerObject = new Listener();
        $this->unimportedDocuments = new UnimportedClinicalDocumentService(ServiceContainer::getLogger());
        $this->date_format = ApplicationTable::dateFormat(OEGlobalsBag::getInstance()->get('date_display_format'));
    }

    /**
     * Index Page
     *
     * @param int    $id   menu id
     *                     $param array $data   menu details
     * @param string $slug controller name
     * @return \Laminas\View\Model\ViewModel
     */
    public function indexAction()
    {
        return $this->redirect()->toRoute('encountermanager', ['action' => 'index']);
    }

    /**
     * Delete an audit record. The import list calls this in the background
     * and reloads itself, so answer with JSON rather than a view: there is
     * no delete-audit template to render, and rendering one is what used
     * to fail with HTTP 500 after the record was already deleted.
     */
    public function deleteAuditAction(): Response
    {
        CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
        $rawAmid = $this->getRequest()->getPost('am_id');
        if (!is_numeric($rawAmid) || (int) $rawAmid <= 0) {
            return $this->deleteAuditResponse(false, Response::STATUS_CODE_400);
        }
        $amidInt = (int) $rawAmid;
        if (!$this->isAuditMasterAccessible($amidInt)) {
            AccessDeniedHelper::deny('CarecoordinationController::deleteAudit: audit_master not accessible by caller');
        }
        $this->getCarecoordinationTable()->deleteImportAuditData(['audit_master_id' => $amidInt]);
        [$authUser, $authProvider] = $this->auditIdentity();
        EventAuditLogger::getInstance()->newEvent(
            'carecoord-delete',
            $authUser,
            $authProvider,
            1,
            "amid=$amidInt"
        );
        return $this->deleteAuditResponse(true, Response::STATUS_CODE_200);
    }

    private function deleteAuditResponse(bool $deleted, int $statusCode): Response
    {
        $response = new Response();
        $response->setStatusCode($statusCode);
        $response->getHeaders()->addHeaderLine('Content-Type', 'application/json');
        $response->setContent(Json::encode(['deleted' => $deleted]));
        return $response;
    }

    /**
     * Shows the C-CDA import page, and handles the uploads and list actions it posts back.
     */
    public function uploadAction(): ViewModel|Response
    {
        $request = $this->getRequest();
        // Even a plain GET imports the documents that wait, so check before anything else.
        $guard = new ClinicalDocumentImportGuard(SessionWrapperFactory::getInstance()->getActiveSession());
        $refusal = $guard->refusal($request->isPost(), $request->getPost('csrf_token_form'));
        if ($refusal !== null) {
            $response = $this->getResponse()->setStatusCode(Response::STATUS_CODE_403);
            $response->setContent($refusal);
            return $response;
        }
        $action = $request->getPost('action');
        $am_id = $request->getPost('am_id');
        $document_id = $request->getPost('document_id');

        // Set by the redirect after an approval that was refused. The page's own form posts back to the same address.
        $hasOtherPatient = $request->isGet() && $request->getQuery('has_other_patient') === '1';
        if ($action == 'add_new_patient') {
            $hasOtherPatient = !$this->getCarecoordinationTable()->insert_patient($am_id, $document_id);
        }
        if (($request->getPost('chart_all_imports') ?? null) === 'true' && empty($action)) {
            $records = $this->getCarecoordinationTable()->document_fetch(['cat_title' => 'CCDA', 'type' => '12']);
            foreach ($records as $record) {
                if (!empty($record['matched_patient']) && empty($record['is_unstructured_document'])) {
                    // @todo figure out a way to make this auto. $data is array of doc changes.
                    // $this->getCarecoordinationTable()->insertApprovedData($data);
                    // meantime make user approve changes.
                    continue;
                }
                // Skips a document that has a patient. The list shows whose it is.
                $this->getCarecoordinationTable()->insert_patient($record['amid'], $record['document_id']);
            }
        }
        if (($request->getPost('delete_all_imports') ?? null) === 'true' && empty($action)) {
            $records = $this->getCarecoordinationTable()->document_fetch(['cat_title' => 'CCDA', 'type' => '12']);
            foreach ($records as $record) {
                $this->getCarecoordinationTable()->deleteImportAuditData(['audit_master_id' => $record['amid']]);
            }
        }

        $upload = $request->getPost('upload');
        $category_details = $this->getCarecoordinationTable()->fetch_cat_id('CCDA');

        if ($upload == 1) {
            $obj_doc = $this->documentsController;
            if ($obj_doc->isZipUpload($request)) {
                $this->importZipUpload($request);
            } else {
                $obj_doc->uploadAction($request);
                foreach ($obj_doc->uploadStore->storedIds() as $documentId) {
                    $this->importInBatch($documentId);
                }
            }
            if ($obj_doc->uploadStore->hasFailure()) {
                // The page sends each file in the background and sees only the status.
                $this->getResponse()->setStatusCode(500);
            }
        } else {
            foreach ($this->Documents()->fetchXmlDocuments() as $row) {
                if ($row['doc_type'] === null) {
                    if (!$row['is_readable']) {
                        $this->unimportedDocuments->reportUnreadable($row['doc_id']);
                    }
                    continue;
                }
                $this->importInBatch($row['doc_id']);
            }
        }

        $records = $this->getCarecoordinationTable()->document_fetch(['cat_title' => 'CCDA', 'type' => '12']);
        foreach ($records as $key => $r) {
            if (!empty($records[$key]['dupl_patient'] ?? null)) {
                continue;
            }
            $name = $r['pat_name'];
            // compare to the other imported items for duplicates being imported
            foreach ($records as $k => $r1) {
                $f = false;
                $why = '';
                if (!empty($r1['dupl_patient'] ?? null) || $key == $k) {
                    if (!empty($records[$key]['matched_patient'] ?? null)) {
                        $why = xlt('Duplicate demographics and components for MRN') . ' ' . text($records[$key]['pid'] ?? '');
                        $records[$k]['dupl_patient'] = $why;
                    }
                    continue;
                }
                $n = $r1['pat_name'];
                $fn = $r1['ad_fname'] == $r['ad_fname'];
                $ln = $r1['ad_lname'] == $r['ad_lname'];
                $dob = $r1['dob_raw'] == $r['dob_raw'];
                if ($dob) {
                    $f = true;
                    $why = xlt('Match DOB');
                }
                if ($name == $n && ($f || $r1['race'] == $r['race'] || $r1['ethnicity'] == $r['ethnicity'])) {
                    $why = $f ? xlt('Matched Demographic and DOB') : xlt('Matched Demographic');
                    if ($r1['enc_count'] != $r['enc_count'] || $r1['cp_count'] != $r['cp_count'] || $r1['ob_count'] != $r['ob_count']) {
                        $why .= ' ' . xlt('with Mismatched Components');
                    }
                    $f = true;
                }
                if (
                    (($ln && !$fn || $fn && !$ln) && $dob)
                    && ($r1['race'] == $r['race'] || $r1['ethnicity'] == $r['ethnicity'])
                ) {
                    $why = xlt('Name Misspelled');
                    if (
                        $r1['enc_count'] != $r['enc_count']
                        || $r1['cp_count'] != $r['cp_count']
                        || $r1['ob_count'] != $r['ob_count']
                    ) {
                        $why .= ' ' .  xlt('with Mismatched Components');
                    }
                    $f = true;
                }
                if (($r1['is_qrda_document'] ?? 0) === 2) {
                    $f = false;
                    $records[$k]['dupl_patient'] = xlt('Empty Report. No QDM content.');
                }
                if ($f) {
                    if (empty($records[$k]['matched_patient']) && empty($records[$key]['matched_patient'])) {
                        $why = xlt('Another imported document duplicates') . ' ' . $why;
                    }
                    $records[$key]['dupl_patient'] = $records[$k]['dupl_patient'] = $why;
                }
            }
        }

        $view = new ViewModel([
            'records' => $records,
            'notImportedHtml' => ServiceContainer::getTwig()->render(
                'carecoordination/not_imported.html.twig',
                [
                    'documents' => $this->unimportedDocuments->listForCurrentUser(),
                    'viewUrl' => OEGlobalsBag::getInstance()->getString('webroot')
                        . '/interface/modules/zend_modules/public/documents/documents/retrieve/',
                ]
            ),
            'category_id' => $category_details[0]['id'],
            'file_location' => basename($_FILES['file']['name'] ?? ''),
            'patient_id' => '00',
            'hasOtherPatient' => $hasOtherPatient,
            'listenerObject' => $this->listenerObject
        ]);
        // I haven't a clue why this delay is needed to allow batch to work from fetch.
        if (!empty($upload)) {
            sleep(1);
        }
        return $view;
    }

    /** Runs the import for a document this request found or saved itself, without the checks on outside callers. */
    private function importInBatch(int $documentId): void
    {
        $this->internalBatchContext = true;
        $this->internalBatchDocId = $documentId;
        try {
            $this->importAction();
        } finally {
            $this->internalBatchContext = false;
            $this->internalBatchDocId = null;
        }
    }

    /*
    * Function to import the data CCDA file to audit tables.
    *
    * @param    document_id     integer value
    */
    public function importAction(): JsonModel
    {
        $request = $this->getRequest();
        $session = SessionWrapperFactory::getInstance()->getActiveSession();

        // $internalBatchContext is set by uploadAction() around its own
        // import loop and is NEVER populated from request data — so the
        // CSRF skip below cannot be flipped by a cross-site caller
        // appending ?batch_import=YES.
        $batchContext = $this->internalBatchContext;

        // Under batchContext the document id arrives via a private property
        // populated by uploadAction(). External HTTP callers must send it on
        // the query string or in the body — Laminas's request bags, not
        // `$_REQUEST`, are the authoritative source for those.
        $rawDocId = $batchContext
            ? $this->internalBatchDocId
            : ($request->getQuery('document_id') ?? $request->getPost('document_id'));
        if ($rawDocId === null || $rawDocId === '') {
            AccessDeniedHelper::deny('CarecoordinationController::importAction: document_id required');
        }
        $queryId = is_numeric($rawDocId) ? (int) $rawDocId : 0;
        if ($queryId <= 0) {
            AccessDeniedHelper::deny('CarecoordinationController::importAction: invalid document_id');
        }

        if (!$batchContext) {
            $rawCsrf = $request->getQuery('csrf_token_form') ?? $request->getPost('csrf_token_form', '');
            $csrfToken = is_string($rawCsrf) ? $rawCsrf : '';
            if (!CsrfUtils::verifyCsrfToken($csrfToken, $session)) {
                AccessDeniedHelper::deny('CarecoordinationController::importAction: CSRF token invalid');
            }

            $document = new Document($queryId);
            if (!$document->get_id()) {
                AccessDeniedHelper::deny('CarecoordinationController::importAction: document not found');
            }
            if (!$document->can_access()) {
                AccessDeniedHelper::deny('CarecoordinationController::importAction: source document ACL denied');
            }
            // Carecoordination's import pipeline is designed to pull unassigned
            // CCDA uploads (foreign_id=0) into the per-patient audit tables.
            // Anything else is already assigned to a patient and must not be
            // reclassified through this path.
            if ((int) $document->get_foreign_id() !== 0) {
                AccessDeniedHelper::deny('CarecoordinationController::importAction: document already assigned to a patient');
            }
        }

        $_REQUEST["document_id"] = $queryId;

        // The import would take the demographics from an older CCD, drop most of
        // its clinical sections and report nothing, so it isn't imported at all.
        $content = $this->getCarecoordinationTable()->getDocument($queryId);
        $documentType = ClinicalDocumentType::tryFromContent($content);
        $imported = false;
        if ($documentType?->isImportable() === false) {
            $this->unimportedDocuments->setAside($queryId, $documentType, $content);
        } else {
            try {
                $imported = $this->importDocument($queryId);
            } catch (XmlParseException $e) {
                // Listed instead, or it would stop the import screen on every visit.
                $this->unimportedDocuments->reportUnreadable($queryId, $e);
            }
        }

        $view = new JsonModel(['imported' => $imported]);
        $view->setTerminal(true);
        return $view;
    }

    /**
     * Stages a document for review and moves it to the CCDA category.
     *
     * @return bool false if it was skipped: it was given to a patient, deleted or imported since it was selected
     */
    private function importDocument(int $documentId): bool
    {
        $category_details = $this->getCarecoordinationTable()->fetch_cat_id('CCDA');
        $ccdaCategoryId = (int) ($category_details[0]['id'] ?? 0);
        if ($ccdaCategoryId <= 0) {
            AccessDeniedHelper::deny('CarecoordinationController::importAction: CCDA category missing');
        }

        // Run the import parse FIRST so a malformed CCDA never reclassifies
        // the document. Only on parse success do we move the row into the
        // CCDA category — on failure the document stays in its original
        // category with no audit trail churn to clean up.
        if (!$this->getCarecoordinationTable()->importIntoCategory($documentId, $ccdaCategoryId)) {
            ServiceContainer::getLogger()->info('Clinical document not imported: it is no longer waiting for import', [
                'document_id' => $documentId,
            ]);
            return false;
        }

        [$authUser, $authProvider] = $this->auditIdentity();
        EventAuditLogger::getInstance()->newEvent(
            'carecoord-import',
            $authUser,
            $authProvider,
            1,
            "doc_id=$documentId"
        );
        return true;
    }

    public function revandapproveAction()
    {
        $request = $this->getRequest();
        $document_id = $request->getQuery('document_id') ?: $request->getPost('document_id', null);
        $audit_master_id = $request->getQuery('amid') ?: $request->getPost('amid', null);
        $pid = $request->getQuery('pid') ?: $request->getPost('pid', null);
        $amidInt = (int) $audit_master_id;
        $pidInt = (int) $pid;
        $docIdInt = (int) $document_id;

        $setval = $request->getPost('setval');
        if ($setval === 'approve' || $setval === 'discard') {
            CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);
        }
        // Authorize the amid/pid pair on every branch — the view-render path
        // below also reads cross-patient demographics / problems / allergies
        // for the request pid, so an attacker who skipped setval could
        // otherwise disclose a victim's parsed CCDA audit through the GET
        // response. isAuditMasterAccessible() rejects a claimed pid that
        // disagrees with the stored row, so the subsequent $pid lookups are
        // bound to a record the caller is authorized for.
        if (!$this->isAuditMasterAccessible($amidInt, $pidInt)) {
            AccessDeniedHelper::deny('CarecoordinationController::revandapprove: audit_master not accessible by caller');
        }

        // Resolve document_id and the stored pid from the authorized audit
        // row rather than trusting the request parameters. The write path
        // in insertApprovedData() runs `UPDATE documents SET foreign_id = ?
        // WHERE id = ?` and `UPDATE patient_data SET … WHERE pid = ?` using
        // whatever the POST bag supplies — if either id is not bound to
        // the authorized amid, the attacker can reassign an unrelated
        // document, zero out the foreign_id, or write to a pid other than
        // the one the request authorized against.
        $verifiedDocId = $this->resolveAuditMasterDocumentId($amidInt);
        $storedPid = $this->resolveAuditMasterStoredPid($amidInt);
        // For a bound audit row (storedPid > 0) the write stays on the
        // audit's own patient. For a pre-approval row (storedPid === 0)
        // the caller is binding a target pid; isAuditMasterAccessible()
        // already proved the caller is patient-authorized for pidInt.
        $writePid = $storedPid > 0 ? $storedPid : $pidInt;
        if ($setval === 'approve') {
            if ($verifiedDocId <= 0) {
                AccessDeniedHelper::deny('CarecoordinationController::revandapprove approve: audit_master has no linked document');
            }
            if ($writePid <= 0) {
                AccessDeniedHelper::deny('CarecoordinationController::revandapprove approve: no bound or claimed pid for the write');
            }
            // Bind the write-path identifiers to the values we just
            // authorized. The controller reads amid/pid as GET-first then
            // POST-fallback, so an attacker could otherwise pass authz
            // identifiers through the query string and write-path
            // identifiers through the POST body (insertApprovedData reads
            // amid/pid/document_id from the POST bag it receives).
            $post = $request->getPost();
            $postData = $post instanceof Parameters ? $post->toArray() : [];
            $postData['amid'] = $amidInt;
            $postData['pid'] = $writePid;
            $postData['document_id'] = $verifiedDocId;
            // Together, so a failure doesn't leave the document with a patient whose chart got nothing.
            $approved = QueryUtils::inOuterTransaction(fn(): bool => $this->getCarecoordinationTable()->insertApprovedData($postData));
            if (!$approved) {
                ServiceContainer::getLogger()->info('Clinical document not approved: another patient has it', [
                    'document_id' => $verifiedDocId,
                ]);
                return $this->redirect()->toRoute('carecoordination', [
                    'controller' => 'Carecoordination',
                    'action' => 'upload'], ['query' => ['has_other_patient' => '1']]);
            }
            [$authUser, $authProvider] = $this->auditIdentity();
            EventAuditLogger::getInstance()->newEvent(
                'carecoord-approve',
                $authUser,
                $authProvider,
                1,
                "amid=$amidInt doc_id=$verifiedDocId",
                $writePid
            );
            return $this->redirect()->toRoute('carecoordination', [
                'controller' => 'Carecoordination',
                'action' => 'upload']);
        }

        if ($setval === 'discard') {
            $this->getCarecoordinationTable()->discardCCDAData(['audit_master_id' => $amidInt]);
            [$authUser, $authProvider] = $this->auditIdentity();
            EventAuditLogger::getInstance()->newEvent(
                'carecoord-discard',
                $authUser,
                $authProvider,
                1,
                "amid=$amidInt",
                $pidInt > 0 ? $pidInt : null
            );
            return $this->redirect()->toRoute('carecoordination', [
                'controller' => 'Carecoordination',
                'action' => 'upload']);
        }

        $documentationOf = $this->getCarecoordinationTable()->getdocumentationOf($audit_master_id);
        $demographics = $this->getCarecoordinationTable()->getDemographics(['audit_master_id' => $audit_master_id]);
        $demographics_old = $this->getCarecoordinationTable()->getDemographicsOld(['pid' => $pid]);

        $problems = $this->getCarecoordinationTable()->getProblems(['pid' => $pid]);
        $problems_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'lists1');

        $allergies = $this->getCarecoordinationTable()->getAllergies(['pid' => $pid]);
        $allergies_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'lists2');

        $medications = $this->getCarecoordinationTable()->getMedications(['pid' => $pid]);
        $medications_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'lists3');

        $immunizations = $this->getCarecoordinationTable()->getImmunizations(['pid' => $pid]);
        $immunizations_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'immunization');

        $lab_results = $this->getCarecoordinationTable()->getLabResults(['pid' => $pid]);
        $lab_results_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'procedure_result');

        $vitals = $this->getCarecoordinationTable()->getVitals(['pid' => $pid]);
        $vitals_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'vital_sign');

        $social_history = $this->getCarecoordinationTable()->getSocialHistory(['pid' => $pid]);
        $social_history_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'social_history');

        $encounter = $this->getCarecoordinationTable()->getEncounterData(['pid' => $pid]);
        $encounter_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'encounter');

        $procedure = $this->getCarecoordinationTable()->getProcedure(['pid' => $pid]);
        $procedure_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'procedure');

        $care_plan = $this->getCarecoordinationTable()->getCarePlan(['pid' => $pid]);
        $care_plan_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'care_plan');

        $functional_cognitive_status = $this->getCarecoordinationTable()->getFunctionalCognitiveStatus(['pid' => $pid]);
        $functional_cognitive_status_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'functional_cognitive_status');

        $referral = $this->getCarecoordinationTable()->getReferralReason(['pid' => $pid]);
        $referral_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'referral');

        $discharge_medication_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'discharge_medication');

        $discharge_summary = []; // TODO: stephen what happened here?? no discharge summary review?
        $discharge_summary_audit = $this->getRevAndApproveAuditArray($audit_master_id, 'discharge_summary');

        $gender_list = $this->getCarecoordinationTable()->getList('sex');
        $country_list = $this->getCarecoordinationTable()->getList('country');
        $marital_status_list = $this->getCarecoordinationTable()->getList('marital');
        $religion_list = $this->getCarecoordinationTable()->getList('religious_affiliation');
        $race_list = $this->getCarecoordinationTable()->getList('race');
        $ethnicity_list = $this->getCarecoordinationTable()->getList('ethnicity');
        $state_list = $this->getCarecoordinationTable()->getList('state');
        $tobacco = $this->getCarecoordinationTable()->getList('smoking_status');

        $demographics_old[0]['sex'] = $this->getCarecoordinationTable()->getListTitle($demographics_old[0]['sex'], 'sex', '');
        $demographics_old[0]['country_code'] = $this->getCarecoordinationTable()->getListTitle($demographics_old[0]['country_code'], 'country', '');
        $demographics_old[0]['status'] = $this->getCarecoordinationTable()->getListTitle($demographics_old[0]['status'], 'marital', '');
        $demographics_old[0]['religion'] = $this->getCarecoordinationTable()->getListTitle($demographics_old[0]['religion'], 'religious_affiliation', '');
        $demographics_old[0]['race'] = $this->getCarecoordinationTable()->getListTitle($demographics_old[0]['race'], 'race', '');
        $demographics_old[0]['ethnicity'] = $this->getCarecoordinationTable()->getListTitle($demographics_old[0]['ethnicity'], 'ethnicity', '');
        $demographics_old[0]['state'] = $this->getCarecoordinationTable()->getListTitle($demographics_old[0]['state'], 'state', '');
        return new ViewModel([
            'carecoordinationTable' => $this->getCarecoordinationTable(),
            'commonplugin' => $this->CommonPlugin(), // this comes from the Application Module
            'demographics' => $demographics,
            'demographics_old' => $demographics_old,
            'problems' => $problems,
            'problems_audit' => $problems_audit,
            'allergies' => $allergies,
            'allergies_audit' => $allergies_audit,
            'medications' => $medications,
            'medications_audit' => $medications_audit,
            'immunizations' => $immunizations,
            'immunizations_audit' => $immunizations_audit,
            'lab_results' => $lab_results,
            'lab_results_audit' => $lab_results_audit,
            'vitals' => $vitals,
            'vitals_audit' => $vitals_audit,
            'social_history' => $social_history,
            'social_history_audit' => $social_history_audit,
            'encounter' => $encounter,
            'encounter_audit' => $encounter_audit,
            'procedure' => $procedure,
            'procedure_audit' => $procedure_audit,
            'care_plan' => $care_plan,
            'care_plan_audit' => $care_plan_audit,
            'functional_cognitive_status' => $functional_cognitive_status,
            'functional_cognitive_status_audit' => $functional_cognitive_status_audit,
            'referral' => $referral,
            'referral_audit' => $referral_audit,
            'discharge_medication_audit' => $discharge_medication_audit,
            'discharge_summary' => $discharge_summary,
            'discharge_summary_audit' => $discharge_summary_audit,
            'amid' => $audit_master_id,
            'pid' => $pid,
            'document_id' => $document_id,
            'gender_list' => $gender_list,
            'country_list' => $country_list,
            'marital_status_list' => $marital_status_list,
            'religion_list' => $religion_list,
            'race_list' => $race_list,
            'ethnicity_list' => $ethnicity_list,
            'tobacco' => $tobacco,
            'state_list' => $state_list,
            'listenerObject' => $this->listenerObject,
            'documentationOf' => $documentationOf,
        ]);
    }

    public function getCCDAComponentsAction()
    {
        $request = $this->getRequest();
        $id = $request->getQuery('id');
        $arr = explode("-", (string) $id);
        $amid = $arr[0];
        $pid = $arr[1];
        $components = $this->getCarecoordinationTable()->getCCDAComponents(1);
        $discharge_medication_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'discharge_medication');
        $discharge_summary_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'discharge_summary');
        if (count($discharge_medication_audit) > 0) {
            $components['discharge_medication'] = 'Dishcharge Medications';
        }

        if (count($discharge_summary_audit) > 0) {
            $components['discharge_summary'] = 'Dishcharge Summary';
        }

        $components = array_diff($components, ['instructions' => 'Instructions']);

        $temp = '<table>';
        foreach ($components as $key => $value) {
            $temp .= '<tr class="se_in_9">
<th colspan="1" id="expandCompDetails-' . CommonPlugin::escape($key . $amid . $pid) . '" class="expandCompDetails se_in_23" component="' . CommonPlugin::escape($key) . '" amid="' . CommonPlugin::escape($amid) . '" style="padding: 0px 5px!important;"></th>
<th colspan="8" style="padding: 0px 0px!important;"><label>' . CommonPlugin::escape($value) . '</th>
</tr>
<tr>
<td colspan="9" id="hideComp-' . CommonPlugin::escape($key . $amid . $pid) . '" class="imported_ccdaComp_details" style="display: none;"></td>
</tr>';
        }

        $temp .= '</table>';
        echo $temp;
        exit;
    }

    public function getEachCCDAComponentDetailsAction()
    {
        $request = $this->getRequest();
        $id = $request->getQuery('id');
        $component = $request->getQuery('component');
        $amid = $request->getQuery('amid');
        $temp = '';

        switch ($component) {
            case 'schematron':
                // Reject a missing or malformed audit id instead of reporting it as error-free
                if (!is_string($amid) || !ctype_digit($amid)) {
                    http_response_code(400);
                    echo xlt('Missing or invalid validation report id.');
                    exit;
                }
                $validate = new CdaValidateDocuments();
                $temp .= $validate->createSchematronHtml(intval($amid));
                break;
            case 'allergies':
                $allergies_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'lists2');
                if (count($allergies_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%!important;">
 <thead><tr class="narr_tr">
        <th class="narr_th">' . Listener::z_xlt('Substance') . '</th>
        <th class="narr_th">' . Listener::z_xlt('Reaction') . '</th>
        <th class="narr_th">' . Listener::z_xlt('Severity') . '</th>
        <th class="narr_th">' . Listener::z_xlt('Status') . '</th>
    </tr></thead>
 <tbody>';
                    foreach ($allergies_audit['lists2'] as $val) {
                        $severity_option_id = $this->getCarecoordinationTable()->getOptionId('severity_ccda', '', 'SNOMED-CT:' . $val['severity_al']);
                        $severity_text = $this->getCarecoordinationTable()->getListTitle($severity_option_id, 'severity_ccda', 'SNOMED-CT:' . $val['severity_al']);
                        $status = $val['enddate'] != 0 && $val['enddate'] != '' ? 'completed' : 'active';

                        $temp .= '<tr class="narr_tr">
            <td>' . CommonPlugin::escape($val['list_code_text']) . '</td>
            <td>' . Listener::z_xlt($val['reaction_text']) . '</td>
            <td>' . Listener::z_xlt($severity_text) . '</td>
            <td>' . Listener::z_xlt($status) . '</td>
           </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Allergies');
                }
                break;
            case 'medications':
                $medications_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'lists3');
                if (count($medications_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
    <thead><tr class="narr_tr">
            <th class="narr_th">' . Listener::z_xlt('Medication') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Directions') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Start Date') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Status') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Indications') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Fill Instructions') . '</th>
        </tr></thead>
    <tbody>';
                    foreach ($medications_audit['lists3'] as $val) {
                        $active = $val['enddate'] && $val['enddate'] != 0 ? 'completed' : 'active';

                        $temp .= '<tr class="narr_tr">
                <td>' . CommonPlugin::escape($val['drug_text']) . '</td>
                <td>' . CommonPlugin::escape($val['rate'] . " " . $val['rate_unit'] . " " . $val['route_display'] . " " . $val['dose'] . " " . $val['dose_unit']) . '</td>
                <td>' . ApplicationTable::fixDate(substr((string) $val['begdate'], 0, 4) . "-" . substr((string) $val['begdate'], 4, 2) . "-" . substr((string) $val['begdate'], 6, 2), $this->date_format, 'yyyy-mm-dd') . '</td>
                <td>' . Listener::z_xlt($active) . '</td>
                <td>' . CommonPlugin::escape($val['indication']) . '</td>
                <td>' . CommonPlugin::escape($val['note']) . '</td>
            </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Medications');
                }
                break;
            case 'problems':
                $problems_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'lists1');
                if (count($problems_audit) > 0) {
                    $temp .= '<div><ul>';
                    $i = 1;
                    foreach ($problems_audit['lists1'] as $val) {
                        $status = $val['enddate'] != 0 && $val['enddate'] != '' ? 'Resolved' : 'Active';

                        $temp .= '<li>' . $i . '. ' . CommonPlugin::escape($val['list_code_text']) . ',' . substr((string) $val['begdate'], 0, 4) . "-" . substr((string) $val['begdate'], 4, 2) . "-" . substr((string) $val['begdate'], 6, 2) . ', ' . Listener::z_xlt('Status') . ' :' . Listener::z_xlt($status) . '</li>';
                        $i++;
                    }

                    $temp .= '</ul></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Problems');
                }
                break;
            case 'immunizations':
                $immunizations_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'immunization');
                if (count($immunizations_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
    <thead><tr class="narr_tr">
            <th class="narr_th">' . Listener::z_xlt('Vaccine') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Date') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Status') . '</th>
        </tr></thead>
    <tbody>';
                    foreach ($immunizations_audit['immunization'] as $val) {
                        $temp .= '<tr class="narr_tr">
        <td>' . CommonPlugin::escape($val['cvx_code_text']) . '</td>
        <td>' . $this->getCarecoordinationTable()->getMonthString(substr((string) $val['administered_date'], 4, 2)) . ' ' . substr((string) $val['administered_date'], 0, 4) . '</td>
        <td>' . Listener::z_xlt('Completed') . '</td>
    </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Immunizations');
                }
                break;
            case 'procedures':
                $procedure_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'procedure');
                if (count($procedure_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
    <thead><tr class="narr_tr">
            <th class="narr_th">' . Listener::z_xlt('Procedure') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Date') . '</th>
        </tr></thead>
    <tbody>';
                    foreach ($procedure_audit['procedure'] as $val) {
                        $temp .= '<tr class="narr_tr">
        <td>' . CommonPlugin::escape($val['code_text']) . '</td>
        <td>' . ApplicationTable::fixDate(substr((string) $val['date'], 0, 4) . "-" . substr((string) $val['date'], 4, 2) . "-" . substr((string) $val['date'], 6, 2), $this->date_format, 'yyyy-mm-dd') . '</td>
    </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Procedures');
                }
                break;
            case 'results':
                $lab_results_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'procedure_result');
                if (count($lab_results_audit) > 0) {
                    $temp .= '<div>
    <table class="narr_table" border="1">
        <thead><tr class="narr_tr">
                <th class="narr_th">' . Listener::z_xlt('Laboratory Information') . '</th>
                <th class="narr_th">' . Listener::z_xlt('Result') . '</th>
                <th class="narr_th">' . Listener::z_xlt('Date') . '</th>
            </tr></thead>
        <tbody>';
                    foreach ($lab_results_audit['procedure_result'] as $val) {
                        if ($val['results_text']) {
                            $temp .= '<tr class="narr_tr">
        <td>' . CommonPlugin::escape($val['results_text']) . ($val['results_range'] != "-" ? "(" . CommonPlugin::escape($val['results_range']) . ")" : "") . '</td>
        <td>' . CommonPlugin::escape($val['results_value']) . " " . CommonPlugin::escape($val['results_unit']) . '</td>
        <td>' . ApplicationTable::fixDate(substr((string) $val['date'], 0, 4) . "-" . substr((string) $val['date'], 4, 2) . "-" . substr((string) $val['date'], 6, 2), $this->date_format, 'yyyy-mm-dd') . '</td>
     </tr>';
                        }
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Lab Results');
                }
                break;
            case 'plan_of_care':
                $care_plan_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'care_plan');
                if (count($care_plan_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
    <head><tr class="narr_tr">
    <th class="narr_th">' . Listener::z_xlt('Planned Activity') . '</th>
    <th class="narr_th">' . Listener::z_xlt('Planned Date') . '</th>
    </tr></thead>
    <tbody>';
                    foreach ($care_plan_audit['care_plan'] as $val) {
                        $temp .= '<tr class="narr_tr">
    <td>' . CommonPlugin::escape($val['code_text']) . '</td>
    <td>' . ApplicationTable::fixDate(substr((string) $val['date'], 0, 4) . "-" . substr((string) $val['date'], 4, 2) . "-" . substr((string) $val['date'], 6, 2), $this->date_format, 'yyyy-mm-dd') . '</td>
    </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Plan of Care');
                }
                break;
            case 'vitals':
                $vitals_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'vital_sign');
                if (count($vitals_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
 <thead><tr class="narr_tr">
 <th class="narr_th" align="right">' . Listener::z_xlt('Date / Time') . ': </th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<th class="narr_th">' . ApplicationTable::fixDate(substr((string) $val['date'], 0, 4) . "-" . substr((string) $val['date'], 4, 2) . "-" . substr((string) $val['date'], 6, 2), $this->date_format, 'yyyy-mm-dd') . '</th>';
                    }

                    $temp .= '</tr></thead><tbody>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Temperature') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['temperature']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Diastolic') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['bpd']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Systolic') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['bps']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Head Circumference') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['head_circ']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Pulse') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['pulse']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Height') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['height']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Oxygen Saturation') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['oxygen_saturation']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Breath') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['breath']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('Weight') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['weight']) . '</td>';
                    }

                    $temp .= '</tr>
 <tr class="narr_tr">
    <th class="narr_th" align="left">' . Listener::z_xlt('BMI') . '</th>';
                    foreach ($vitals_audit['vital_sign'] as $val) {
                        $temp .= '<td>' . CommonPlugin::escape($val['BMI']) . '</td>';
                    }

                    $temp .= '</tr></tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Vitals');
                }
                break;
            case 'social_history':
                $social_history_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'social_history');
                if (count($social_history_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
    <thead><tr class="narr_tr">
            <th class="narr_th">' . Listener::z_xlt('Social History Element') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Description') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Effective Dates') . '</th>
        </tr></thead>
    <tbody>';
                    foreach ($social_history_audit['social_history'] as $val) {
                        $array_his_tobacco = explode("|", (string) $val['smoking']);
                        $his_tob_date = '';
                        if ($array_his_tobacco[2] != 0 && $array_his_tobacco[2] != '') {
                            $his_tob_date = substr($array_his_tobacco[2], 0, 4) . "-" . substr($array_his_tobacco[2], 4, 2) . "-" . substr($array_his_tobacco[2], 6, 2);
                        }

                        $temp .= '<tr class="narr_tr">
        <td>' . Listener::z_xlt('Smoking') . '</td>
        <td>' . CommonPlugin::escape($array_his_tobacco[0]) . '</td>
        <td>' . ApplicationTable::fixDate($his_tob_date, $this->date_format, 'yyyy-mm-dd') . '</td>
    </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Social History');
                }
                break;
            case 'encounters':
                $encounter_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'encounter');
                if (count($encounter_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
    <thead><tr class="narr_tr">
            <th class="narr_th">' . Listener::z_xlt('Encounter') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Performer') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Location') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Date') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Encounter Diagnosis') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Status') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Reason for Visit') . '</th>
        </tr></thead>
    <tbody>';
                    foreach ($encounter_audit['encounter'] as $val) {
                        $encounter_activity = !empty($val['code_text']) ? 'Active' : '';

                        $enc_date = substr((string) $val['date'], 0, 4) . "-" . substr((string) $val['date'], 4, 2) . "-" . substr((string) $val['date'], 6, 2);
                        $temp .= '<tr class="narr_tr">
        <td>' . CommonPlugin::escape($val['pc_catname']) . '</td>
        <td>' . CommonPlugin::escape($val['provider_name']) . '</td>
        <td>' . CommonPlugin::escape($val['represented_organization_name']) . '</td>
        <td>' . ApplicationTable::fixDate($enc_date, $this->date_format, 'yyyy-mm-dd') . '</td>
        <td>' . (!empty($val['code_text']) ? CommonPlugin::escape($val['encounter_diagnosis_issue']) : '') . '</td>
        <td>' . Listener::z_xlt($encounter_activity) . '</td>
        <td>' . (!empty($val['code_text']) ? CommonPlugin::escape($val['code_text']) : '') . '</td>
        <td></td>
    </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Encounters');
                }
                break;
            case 'functional_status':
                $functional_cognitive_status_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'functional_cognitive_status');
                if (count($functional_cognitive_status_audit) > 0) {
                    $temp .= '<div><table class="narr_table" border="1" width="100%">
    <thead><tr class="narr_tr">
            <th class="narr_th">' . Listener::z_xlt('Functional Condition') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Effective Dates') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Condition Status') . '</th>
        </tr></thead>
    <tbody>';
                    foreach ($functional_cognitive_status_audit['functional_cognitive_status'] as $val) {
                        $temp .= '<tr class="narr_tr">
        <td>' . CommonPlugin::escape($val['description']) . '</td>
        <td>' . ApplicationTable::fixDate(substr((string) $val['date'], 0, 4) . "-" . substr((string) $val['date'], 4, 2) . "-" . substr((string) $val['date'], 6, 2), $this->date_format, 'yyyy-mm-dd') . '</td>
        <td>' . Listener::z_xlt('Active') . '</td>
    </tr>';
                    }

                    $temp .= '</tbody></table></div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Social Functional Status');
                }
                break;
            case 'referral':
                $referral_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'referral');
                if (count($referral_audit) > 0) {
                    $temp .= '<div>';
                    foreach ($referral_audit['referral'] as $val) {
                        $referal_data = explode("#$%^&*", (string) $val['body']);
                        foreach ($referal_data as $v) {
                            $temp .= '<p>' . CommonPlugin::escape($v) . '</p>';
                        }
                    }

                    $temp .= '</div>';
                } else {
                    $temp .= Listener::z_xlt('No Known Referrals');
                }
                break;
            case 'instructions':
                $temp .= Listener::z_xlt('No Known Clinical Instructions');
                break;
            case 'discharge_medication':
                $discharge_medication_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'discharge_medication');
                $temp .= '<div><table class="narr_table" border="1" width="100%">
    <thead><tr class="narr_tr">
            <th class="narr_th">' . Listener::z_xlt('Medication') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Directions') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Start Date') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Status') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Indications') . '</th>
            <th class="narr_th">' . Listener::z_xlt('Fill Instructions') . '</th>
        </tr></thead>
    <tbody>';
                foreach ($discharge_medication_audit['discharge_medication'] as $val) {
                    $active = $val['enddate'] && $val['enddate'] != 0 ? 'completed' : 'active';

                    $temp .= '<tr class="narr_tr">
                <td>' . CommonPlugin::escape($val['drug_text']) . '</td>
                <td>' . CommonPlugin::escape($val['rate'] . " " . $val['rate_unit'] . " " . $val['route_display'] . " " . $val['dose'] . " " . $val['dose_unit']) . '</td>
                <td>' . ApplicationTable::fixDate(substr((string) $val['begdate'], 0, 4) . "-" . substr((string) $val['begdate'], 4, 2) . "-" . substr((string) $val['begdate'], 6, 2), $this->date_format, 'yyyy-mm-dd') . '</td>
                <td>' . Listener::z_xlt($active) . '</td>
                <td>' . CommonPlugin::escape($val['indication']) . '</td>
                <td>' . CommonPlugin::escape($val['note']) . '</td>
            </tr>';
                }

                $temp .= '</tbody></table></div>';
                break;
            case 'discharge_summary':
                $discharge_summary_audit = $this->getCarecoordinationTable()->createAuditArray($amid, 'discharge_summary');
                $temp .= '<div>';
                foreach ($discharge_summary_audit['discharge_summary'] as $val) {
                    $text = str_replace("#$%", "<br />", CommonPlugin::escape($val['text']));
                    $temp .= $text;
                }

                $temp .= '</div>';
                break;
        }

        echo $temp;
        exit;
    }

    /**
     * Table gateway
     *
     * @return \Carecoordination\Model\CarecoordinationTable
     */
    public function getCarecoordinationTable()
    {
        return $this->carecoordinationTable;
    }

    /**
     * PHP 7 requires foreach iterables to not be null / undefined.  There's a ton of code in the revandapprove.phtml file that assumes
     * the arrays are not empty... so to skip over the foreach's we are giving them empty values.
     *
     * @return array
     */
    private function getRevAndApproveAuditArray($audit_master_id, string $table_name)
    {
        $audit = $this->getCarecoordinationTable()->createAuditArray($audit_master_id, $table_name);
        if (empty($audit[$table_name])) {
            $audit[$table_name] = []; // leave it empty so we don't fail in the template
        }
        return $audit;
    }

    private function sanitizeZip($zipLocation): void
    {
        // TODO: @adunsulag NOTE that zip files can be in any order... so we can't assume that this is alphabetical
        // to fix this may involve extracting the zip and re-ordering all of the entries...
        // another one would be to just create hash map indexes with patient names mapped to nested documents...
        // this will only be an issue if we are migrating documents as the CCDA files themselves are self-contained
        // TODO: fire off an event about sanitizing the zip file
        // should have sanitization settings and let someone filter them...
        // event response should have a boolean for skipSanitization in case a module has already done the sanitization

        $z = new \ZipArchive();
        // if a zip file exist we want to overwrite it when we save
        $z->open($zipLocation);
        $z->setArchiveComment(""); // remove any comments so we don't deal with buffer overflows on the zip extraction
        $patientCountHash = [];
        $patientCount = 0;
        $patientNameIndex = 1;
        $patientDocumentsIndex = 2;
        $maxPatients = 500;
        $maxDocuments = 500;
        $maxFileComponents = 5;

        for ($i = 0; $i < $z->numFiles; $i++) {
            $stat = $z->statIndex($i);
            // explode and make sure we have our three parts
            // our max directory structure is 4... anything more than that and we will bail
            $fileComponents = explode("/", str_replace('\\', '/', $stat['name']), 5);
            $componentCount = count($fileComponents);
            $shouldDeleteIndex = false;

            // now we need to do our document import for our ccda for this patient
            if ($componentCount <= $patientNameIndex) {
                $shouldDeleteIndex = false; // we don't want to delete if we are in folders before our patient name index
            } elseif ($componentCount == ($patientNameIndex + 1)) {
                // if they have more than maxDocuments in ccd files we need to break out of someone trying to directory
                // bomb the file system
                $patientCountHash[$patientNameIndex] ??= 0;

                // let's check for ccda
                if ($patientCount > $maxPatients) {
                    $shouldDeleteIndex = true; // no more processing of patient ccdas as we've reached our max import size
                } elseif ($patientCountHash[$patientNameIndex] > $maxDocuments) {
                    $shouldDeleteIndex = true;
                // can fire off events for modifying what files we keep / process...
                // we don't process anything but xml ccds
                } elseif (strrpos($fileComponents[$patientNameIndex], '.xml') === false) {
                    $shouldDeleteIndex = true;
                    // if we have a ccd we need to set our document count and increment our patient count
                    // note this logic allows multiple patient ccds to be here as long as they are in the same folder
                } elseif (!isset($patientCountHash[$fileComponents[$patientNameIndex]])) {
                    $patientCountHash[$patientNameIndex] = 0;
                    $patientCount++;
                } else {
                    $patientCountHash[$patientNameIndex];
                }
            } elseif ($componentCount == ($patientDocumentsIndex + 1)) {
                if (($patientCountHash[$patientNameIndex] ?? '') > $maxDocuments) {
                    $shouldDeleteIndex = true;
                } else {
                    if (!empty($patientCountHash[$patientNameIndex])) {
                        $patientCountHash[$patientNameIndex] += 1;
                    } else {
                        $patientCountHash[$patientNameIndex] = 0;
                    }
                }
            } else {
                $shouldDeleteIndex = true;
            }

            // TODO: fire off an event with the patient name, current index, file name, and zip archive object
            // we can filter on whether we should keep this and let module writers do their own thing if they want to
            // retain any of the documents or not for their own custom processing.
            if ($shouldDeleteIndex) {
                $z->deleteIndex($i);
            }
        }
        $z->close();
    }

    private function importZipUpload($request): void
    {
        // our file structure is
        // import_name / patient_name / ccda.xml
        // import_name / patient_name / ccda.html
        // import_name / patient_name / ccda.xsl

        // we will need to have these limit options configurable but we have to be careful to
        // we will limit our docsToImport to 500
        // we will limit our patientsToImport to 500

        $z = new \ZipArchive();
        $tmpFile = reset($_FILES);
        $tmpFileName = $tmpFile['tmp_name'];

        // make sure we only have our documents folder and our ccda file
        $this->sanitizeZip($tmpFileName);
        $z->open($tmpFileName);
        if (!\OpenEMR\Common\Zip\ZipExtractionGuard::isSafe($z)) {
            $z->close();
            $this->documentsController->uploadStore->reject('the CCDA import archive exceeds the extraction limits');
            return;
        }
        $category_details = $this->getCarecoordinationTable()->fetch_cat_id('CCDA');
        $catId = ValidationUtils::validateInt($category_details[0]['id'] ?? null, min: 1);
        if ($catId === false) {
            throw new \RuntimeException("Could not find document category id for category of CCDA");
        }
        for ($i = 0; $i < $z->numFiles; $i++) {
            $stat = $z->statIndex($i);
            // explode and make sure we have our three parts
            // our max directory structure is 4... anything more than that and we will bail
            $fileComponents = explode("/", str_replace('\\', '/', $stat['name']), 5);
            $componentCount = count($fileComponents);

            // now we need to do our document import for our ccda for this patient
            if ($componentCount > 0) {
                // let's process the ccda
                $file_name = basename($stat['name']);

                $pid = '00';
                $contents = $z->getFromIndex($i);
                if (stripos($file_name, '.xml') !== false) {
                    $documentType = ClinicalDocumentType::tryFromContent((string) $contents);
                    $isOlderType = $documentType?->isImportable() === false;
                    // Saved in its final category from the start, so an interrupted upload can't leave it unlisted.
                    $saveCategoryId = $isOlderType && ClinicalDocumentType::isValidXml((string) $contents)
                        ? $this->unimportedDocuments->categoryIdFor($documentType)
                        : $catId;
                    $documentId = $this->documentsController->uploadStore->store($pid, $saveCategoryId, $file_name, 'text/xml', (string) $contents);
                    if ($documentId === null) {
                        // Not stored, or stored remotely. The rest of the zip still imports.
                        continue;
                    }
                    if ($isOlderType) {
                        // Already in its category. This logs it, and lists it on this visit too.
                        $this->unimportedDocuments->setAside($documentId, $documentType, (string) $contents);
                        continue;
                    }

                    try {
                        $this->getCarecoordinationTable()->import($documentId);
                    } catch (XmlParseException $e) {
                        // The rest of the zip still imports.
                        $this->unimportedDocuments->reportUnreadable($documentId, $e);
                        continue;
                    }
                }
            }
        }
        $z->close();
    }
}
