<?php

/**
 * ObservationController handles observation form operations with QuestionnaireResponse linking
 * AI Generated: Enhanced to support QuestionnaireResponse linking functionality
 *
 * @package OpenEMR
 * @link    https://www.open-emr.org
 * @author  Stephen Nielson <snielson@discoverandchange.com>
 * @author  Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2025 Stephen Nielson <snielson@discoverandchange.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Controllers\Interface\Forms\Observation;

use InvalidArgumentException;
use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\Forms\EncounterFormAccess;
use OpenEMR\Common\Forms\ReasonStatusCodes;
use OpenEMR\Common\Http\QueryString;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Common\Uuid\UuidRegistry;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\FHIR\Config\ServerConfig;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\FormService;
use OpenEMR\Services\ObservationService;
use OpenEMR\Services\PatientService;
use OpenEMR\Services\Search\SearchModifier;
use OpenEMR\Services\Search\TokenSearchField;
use OpenEMR\Services\Search\TokenSearchValue;
use OpenEMR\Services\Utils\DateFormatterUtils;
use Psr\Log\LoggerAwareTrait;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Twig\Environment;

class ObservationController
{
    use LoggerAwareTrait;

    const DATE_FORMAT_SAVE = 'Y-m-d H:i:s';
    const DEFAULT_STATUS = 'preliminary';
    private const RECORDED_READ_ONLY = "This observation was recorded from a questionnaire's answers and can't be changed here; change the questionnaire's answers instead.";
    private Environment $twig;
    private CodeTypesService $codeTypeService;

    public function __construct(
        private ?ObservationService $observationService = new ObservationService(),
        private ?FormService $formService = new FormService(),
        ?Environment $twig = null,
        private ?PatientService $patientService = new PatientService()
    ) {
        $this->twig = $twig ?? ServiceContainer::getTwig();
        $this->codeTypeService = new CodeTypesService();
    }

    public function setCodeTypesService(CodeTypesService $service): void
    {
        $this->codeTypeService = $service;
    }

    public function getCodeTypesService(): CodeTypesService
    {
        return $this->codeTypeService;
    }

    /**
     * Handle observation new/edit form using Twig template
     * AI Generated: Enhanced to support QuestionnaireResponse linking
     */
    public function newAction(Request $request): Response
    {
        if (!$this->getFormService()->hasFormPermission("observation")) {
            return $this->createResponse(xlt("Unauthorized access"), Response::HTTP_UNAUTHORIZED);
        }
        $formId = $request->query->getInt('form_id');
        $id = $request->query->getInt('id', 0);
        if ($formId <= 0) {
            $formId = $id; // openemr sends us the form_id as the id param for new forms
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $pid = $session->get('pid') ?? 0;
        $encounter = $session->get('encounter') ?? 0;

        try {
            // Get observations for this form
            $observation = null;
            if ($id > 0) {
                $observation = $this->observationService->getObservationById($id, $pid, true);
                // The page checked access to the form, so show only an observation in it.
                if ($observation !== null && !$this->isInForm($observation, $formId, $this->formEncounter($formId, $pid, $encounter))) {
                    return $this->createResponse(xlt('Observation not found'), Response::HTTP_NOT_FOUND);
                }
            }

            // If no observations found, create a default empty observation
            if (empty($observation)) {
                $observation = $this->observationService->getNewObservationTemplate();
            }

            // Get observation types and reason code statii
            $reasonCodeStatii = ReasonStatusCodes::getCodesWithDescriptions();

            // AI Generated: Get patient UUID for FHIR API calls
            $patientUuid = null;
            if ($pid > 0) {
                $patientUuid = $this->patientService->getUuid($pid);
                $patientUuid = $patientUuid !== false ? UuidRegistry::uuidToString($patientUuid) : null;
            }

            $serverConfig = new ServerConfig();
            // Prepare template data
            $templateData = [
                'isEdit' => !empty($observation['id']),
                'formId' => $formId ?: $observation['id'],
                'observation' => $observation,
                'reasonCodeStatii' => $reasonCodeStatii,
                'csrf_token' => CsrfUtils::collectCsrfToken($session),
                'apiCsrfToken' => CsrfUtils::collectCsrfToken($session, 'api'),
                'title' => xl('Observation Form'),
                'reasonCodeTypes' => $this->codeTypeService->collectCodeTypes("medical_problem", "csv"),
                'linkedQuestionnaireResponse' => $observation['questionnaire_response'] ?? null,
                // AI Generated: FHIR configuration for QuestionnaireResponse dialog
                'fhir_config' => [
                    'base_url' => $serverConfig->getFhirUrl(),
                    'patient_uuid' => $patientUuid,
                ],
                'translations' => [
                    'CONFIRM_SUB_OBSERVATION_DELETE' => xl("Are you sure you want to delete this sub-observation?"),
                    'CONFIRM_QUESTIONNAIRE_REMOVE' => xl("Are you sure you want to remove the questionnaire link?"),
                    'QUESTIONNAIRE_LOAD_ERROR' => xl("Error loading questionnaire responses. Please try again."),
                    'QUESTIONNAIRE_SELECT_ERROR' => xl("Please select a questionnaire response."),
                    'VALIDATION_CODE_REQUIRED' => xl('Code is required'),
                    'VALIDATION_DESCRIPTION_REQUIRED' => xl('Description is required'),
                    'VALIDATION_DATE_REQUIRED' => xl('Date is required'),
                    'VALIDATION_VALUE_REQUIRED' => xl('Value is required for the selected observation'),
                    'VALIDATION_SUB_VALUE_REQUIRED' => xl('Value is required for the selected sub-observation'),
                    'VALIDATION_SUB_DESCRIPTION_REQUIRED' => xl('Description is required for the selected sub-observation'),
                    'RESPONSE_ANSWER_YES' => xl('Yes'),
                    'RESPONSE_ANSWER_NO' => xl('No'),
                    'RESPONSE_ANSWER_MISSING' => xl('No Answer'),
                    'RESPONSE_QUESTION_MISSING' => xl('Question'),
                    'QUESTIONNAIRE_DIALOG_TITLE' => xl('Select Questionnaire Response'),
                    'QUESTIONNAIRE_DIALOG_CANCEL' => xl('Cancel'),
                    'QUESTIONNAIRE_LOADING_RESPONSES' => xl('Loading questionnaire responses...'),
                    'QUESTIONNAIRE_ITEM_SUMMARY_DETAILS_SHOW' => xl('Show Details'),
                    'QUESTIONNAIRE_ITEM_SUMMARY_DETAILS_HIDE' => xl('Hide Details'),
                    'CLOSE_TAB_ERROR' => xl('Error closing tab, please close manually.'),
                ],
                'defaultStatusType' => self::DEFAULT_STATUS
            ];

            // Render the Twig template
            $content = $this->twig->render($this->getTemplatePath('observation_edit.html.twig'), $templateData);

            return $this->createResponse($content);
        } catch (\Throwable $e) {
            $this->logger()->error("Error rendering observation form", [
                'exception' => $e,
                'formId' => $formId,
                'pid' => $pid,
                'encounter' => $encounter
            ]);

            return $this->createResponse(
                "<div class='alert alert-danger'>" . xlt("An error occurred loading the observation form") . "</div>",
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Handle observation list view using Twig template
     * AI Generated: New method to render list view from observation_list_screen.html design
     */
    public function listAction(Request $request): Response
    {
        if (!$this->getFormService()->hasFormPermission("observation")) {
            return $this->createResponse(xlt("Unauthorized access"), Response::HTTP_UNAUTHORIZED);
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        $pid = $session->get('pid') ?? 0;
        // A form lists in its own encounter, where a save puts its observations, so a form opened
        // from another encounter still shows what was just saved in it.
        $openEncounter = $session->get('encounter') ?? 0;
        $encounter = $this->formEncounter($request->query->getInt('id'), $pid, $openEncounter) ?? $openEncounter;

        try {
            // Get observations with filtering
            // make sure we only get top-level observations (no parent_observation_id)
            $parentObservation = new TokenSearchField("parent_observation_id", [new TokenSearchValue(null)]);
            $parentObservation->setModifier(SearchModifier::MISSING);
            $result = $this->observationService->searchAndPopulateChildObservations(['pid' => $pid, 'encounter' => $encounter
                ,'parent_observation_id' => $parentObservation, 'form_id' => $request->query->get('id', null)]); // , 'parent_observation' => $parentObservation]);
            $observations = $result->getData();

            // Prepare template data
            $templateData = [
                'observations' => $observations,
                'formId' => $request->query->get('id', null),
                'csrf_token' => CsrfUtils::collectCsrfToken($session),
            ];
            if ($request->query->get('status') === 'saved') {
                $templateData['statusMessage'] = xl('Observation saved successfully.');
                $templateData['statusType'] = 'success';
                $templateData['refreshParent'] = true;
            } elseif ($request->query->get('status') === 'delete_success') {
                $templateData['statusMessage'] = xl('Observation deleted successfully.');
                $templateData['statusType'] = 'success';
                $templateData['refreshParent'] = true;
            } elseif ($request->query->get('status') === 'delete_refused') {
                $templateData['statusMessage'] = xl(self::RECORDED_READ_ONLY);
                $templateData['statusType'] = 'warning';
            } elseif ($request->query->get('status') === 'delete_failed') {
                $templateData['statusMessage'] = xl('Failed to delete observation. Please try again.');
                $templateData['statusType'] = 'danger';
            }

            // Render the Twig template
            $content = $this->twig->render($this->getTemplatePath('observation_list.html.twig'), $templateData);

            return $this->createResponse($content);
        } catch (\Throwable $e) {
            $this->logger()->error("Error rendering observation list", [
                'exception' => $e,
                'pid' => $pid,
                'encounter' => $encounter
            ]);

            return $this->createResponse(
                "<div class='alert alert-danger'>" . xlt("An error occurred loading the observation list") . "</div>",
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * Handle observation save with enhanced data structure
     * AI Generated: Enhanced to support Design 1 sub-observations and new schema, to handle QuestionnaireResponse linking
     */
    public function saveAction(Request $request): Response
    {
        if (!$this->getFormService()->hasFormPermission("observation")) {
            return $this->createResponse(xlt("Unauthorized access"), Response::HTTP_UNAUTHORIZED);
        }

        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if (!CsrfUtils::verifyCsrfToken($request->request->get('csrf_token_form'), session: $session)) {
            return $this->createResponse(
                xlt("Authentication Error"),
                Response::HTTP_UNAUTHORIZED
            );
        }

        // The edit template renders `?id=` (empty) for a fresh observation, so
        // use get()+cast rather than InputBag::getInt() which throws on
        // present-but-non-int values.
        $formId = (int) $request->query->get('id', 0);
        $postData = $request->request->all();

        try {
            // JS should catch validation errors before reaching here..
            $observation = $this->processEnhancedFormSave($formId, $postData);

            // we have to keep id as the formId due to backwards compatibility
            return $this->createRedirectResponse(
                $this->buildObservationFormUrl((int) $observation['form_id'], 'saved')
            );
        } catch (\DomainException) {
            // A recorded observation, which is read-only here; nothing was saved.
            return $this->createResponse(xlt(self::RECORDED_READ_ONLY), Response::HTTP_FORBIDDEN);
        } catch (\Throwable $e) {
            $this->logger()->error("Error saving observation", [
                'exception' => $e,
                'formId' => $formId,
                'postData' => $postData
            ]);
            return $this->createResponse(
                xlt("An error occurred saving the observation"),
                Response::HTTP_INTERNAL_SERVER_ERROR
            );
        }
    }

    /**
     * The encounter of the patient's Observation form with this form id; null when there is no
     * such form, or no form id.
     */
    private function formEncounter(int $formId, mixed $pid, mixed $openEncounter): ?int
    {
        if ($formId <= 0 || !is_numeric($pid) || (int) $pid <= 0) {
            return null;
        }

        return $this->observationService?->observationFormEncounter($formId, (int) $pid, EncounterFormAccess::canonicalId($openEncounter));
    }

    /**
     * Whether the observation is in this form, in the encounter the form is open in.
     *
     * @param array<mixed> $observation
     */
    private function isInForm(array $observation, int $formId, ?int $formEncounter): bool
    {
        return $formEncounter !== null
            && EncounterFormAccess::canonicalId($observation['form_id'] ?? null) === $formId
            && EncounterFormAccess::canonicalId($observation['encounter'] ?? null) === $formEncounter;
    }

    public function processEnhancedFormSave(int $formId, array $postData): array
    {
        // bundle everything in a transaction
        try {
            QueryUtils::startTransaction();
            // Extract main observation data
            $observationId = (int)($postData['observation_id'] ?? 0);
            $session = SessionWrapperFactory::getInstance()->getActiveSession();
            // No form id (or a negative one) starts a new form from the allocator.
            $formId = max(0, $formId);
            // A form id from the request must name one of this patient's Observation forms that
            // is not deleted; otherwise an observation could join another form, or reuse an id the
            // allocator never issued. The observation goes in that form's encounter, so a form
            // opened from another encounter (the patient's history, a report) saves where it is.
            // A new form goes in the open encounter.
            $sessionPid = $session->get('pid');
            $sessionEncounter = $session->get('encounter');
            $patientId = is_numeric($sessionPid) ? (int) $sessionPid : 0;
            $encounterId = $formId === 0
                ? (is_numeric($sessionEncounter) ? (int) $sessionEncounter : 0)
                : $this->formEncounter($formId, $patientId, $sessionEncounter);
            if ($encounterId === null) {
                throw new \Exception("Observation form {$formId} is not one of this patient's forms.");
            }
            // Observations recorded from questionnaire answers are read-only here, and so is the
            // form holding them, which holds only those. The answers are their source: recording
            // again rewrites them from the answers, so a hand edit would be silently undone, and
            // filing or deleting the questionnaire moves or takes back the whole form, so an
            // observation added by hand would be left behind or deleted with it. To change one,
            // change the questionnaire's answers.
            $formIsRecorded = $formId > 0 && $this->observationService?->holdsRecordedObservations($formId, $patientId) === true;
            $isRecorded = $observationId > 0 && $this->observationService?->isRecordedObservation($observationId, $patientId) === true;
            if ($formIsRecorded || $isRecorded) {
                throw new \DomainException(self::RECORDED_READ_ONLY);
            }
            if ($observationId > 0) {
                $observation = $this->observationService->getObservationById($observationId, $session->get('pid'));
                if (empty($observation)) {
                    throw new \Exception("Observation with ID {$observationId} not found for patient.");
                }
                if (!$this->isInForm($observation, $formId, $encounterId)) {
                    throw new \Exception("Observation with ID {$observationId} is not in form {$formId}.");
                }
            } else {
                $observation = $this->observationService->getNewObservationTemplate();
            }
            $observation['form_id'] = $formId;
            $observation['pid'] = $session->get('pid');
            $observation['encounter'] = $encounterId;
            $observation['user'] = $session->get('authUser');
            $observation['groupname'] = $session->get('authProvider');
            $observation['authorized'] = $session->get('userauthorized') ?? 0;

            // grab any ids before postData can overwrite them
            $subObservations = $observation['sub_observations'] ?? [];
            $subObservations = is_array($subObservations) ? array_filter($subObservations, is_array(...)) : [];
            $originalIds = array_filter(array_map(fn(array $sub) => $sub['id'] ?? 0, $subObservations));

            // Merge only the clinical fields the enhanced observation form
            // legitimately edits. Server-controlled identity + provenance
            // fields (id, pid, encounter, form_id, user, groupname, authorized,
            // uuid, parent_observation_id, questionnaire_response_id) are set
            // above and must not be overridden by request input.
            $allowedPostFields = [
                'code',
                'description',
                'ob_value',
                'ob_unit',
                'ob_status',
                'date',
                'date_end',
                'code_type',
                'table_code',
                'ob_type',
                'observation',
                'ob_reason_code',
                'ob_reason_status',
                'ob_reason_text',
            ];
            foreach ($postData as $fieldName => $value) {
                if (in_array($fieldName, $allowedPostFields, true)) {
                    $observation[$fieldName] = $value;
                }
            }
            $observation['date'] = $postData["date"];
            // AI Generated: Handle QuestionnaireResponse ID conversion
            if (!empty($postData['questionnaire_response_fhir_id'])) {
                $fhirId = $postData['questionnaire_response_fhir_id'];
                $localId = $this->convertFhirIdToLocalId($fhirId, $patientId);
                $observation['questionnaire_response_id'] = $localId;
            } else {
                $observation['questionnaire_response_id'] = null; // empty this out as there's no link
            }

            // Validate observation data
            $validationErrors = $this->observationService->validateObservationData($observation);
            if (!empty($validationErrors)) {
                throw new \Exception("Validation failed: " . implode(", ", $validationErrors));
            }
            // Format date for saving, no seconds on this one
            // TODO: @adunsulag do we want to preserve seconds on the observation?
            $observation['date'] = (DateFormatterUtils::dateStringToDateTime($observation['date']))->format(self::DATE_FORMAT_SAVE);

            // Extract sub-observations data
            $submittedObservations = $this->extractSubObservationsData($observation, $postData);
            // A submitted sub-observation id must already be one of this observation's own, so no
            // row is pulled in from another observation or form by naming its id (the save would
            // give it this observation's form and response).
            $ownSubIds = [];
            if ($observationId > 0) {
                foreach ($this->observationService?->getSubObservations($observationId) ?? [] as $own) {
                    $ownId = is_array($own) ? ($own['id'] ?? null) : null;
                    if (is_numeric($ownId)) {
                        $ownSubIds[] = (int) $ownId;
                    }
                }
            }
            // The raw value is judged, not a cast of it: the database would match '99junk' to row
            // 99. Only empty or zero (a new one) or a positive whole number it owns is accepted,
            // and the save gets that number.
            $checkedObservations = [];
            foreach ($submittedObservations as $submitted) {
                if (!is_array($submitted)) {
                    continue;
                }
                $submittedId = $submitted['id'] ?? null;
                $isNew = in_array($submittedId, [null, '', 0, '0'], true);
                $subId = match (true) {
                    $isNew => 0,
                    is_int($submittedId) && $submittedId > 0 => $submittedId,
                    is_string($submittedId) && ctype_digit($submittedId) => (int) $submittedId,
                    default => null,
                };
                if ($subId === null || ($subId > 0 && !in_array($subId, $ownSubIds, true))) {
                    throw new \Exception('A submitted sub-observation is not part of this observation.');
                }
                $submitted['id'] = $subId;
                $checkedObservations[] = $submitted;
            }
            $submittedObservations = $checkedObservations;
            // we cleanup the sub observations first so the final save will return the correct data structure
            $submittedIds = array_filter(array_column($submittedObservations, 'id'));
            $idsToDelete = array_diff($originalIds, $submittedIds);
            $pid = $session->get('pid');
            foreach ($idsToDelete as $idToDelete) {
                $this->observationService->deleteObservationById($idToDelete, $formId, $pid, $encounterId);
            }
            $observation['sub_observations'] = $submittedObservations;
            // Save main observation with sub-observations
            $observation = $this->observationService->saveObservation(
                $observation
            );
            QueryUtils::commitTransaction();
        } catch (\Throwable $e) {
            QueryUtils::rollbackTransaction();
            throw $e; // rethrow to be handled in save()
        }
        return $observation;
    }

    /**
     * AI Generated: Convert FHIR QuestionnaireResponse ID to local database ID
     *
     * @param string $fhirId FHIR ID like "QuestionnaireResponse/123" or just "123"
     * @param int $patientId the patient the response must belong to
     * @return int|null Local database ID
     */
    private function convertFhirIdToLocalId(string $fhirId, int $patientId): ?int
    {
        try {
            // Extract the numeric ID from FHIR format
            $numericId = str_replace('QuestionnaireResponse/', '', $fhirId);

            // Query the questionnaire_response table to get the local ID
            $sql = 'SELECT id FROM questionnaire_response WHERE patient_id = ? AND (response_id = ? OR id = ?)';
            $result = QueryUtils::fetchSingleValue($sql, 'id', [$patientId, $numericId, $numericId]);

            return $result ? intval($result) : null;
        } catch (\Throwable $e) {
            $this->logger()->error("Error converting FHIR ID to local ID", [
                'exception' => $e,
                'fhir_id' => $fhirId
            ]);
            return null;
        }
    }

    /**
     * AI Generated: Get QuestionnaireResponse details for display
     *
     * @param int $questionnaireResponseId Local database ID
     * @return array|null QuestionnaireResponse details
     */
    private function getQuestionnaireResponseDetails(int $questionnaireResponseId): ?array
    {
        try {
            $sql = "SELECT id, response_id, questionnaire_name, status, create_time, questionnaire_response
                   FROM questionnaire_response WHERE id = ?";
            $result = QueryUtils::fetchRecords($sql, [$questionnaireResponseId]);

            if (empty($result)) {
                return null;
            }

            $response = $result[0];

            // Parse questionnaire_response JSON for additional details
            $questionnaireData = null;
            if (!empty($response['questionnaire_response'])) {
                $questionnaireData = json_decode((string) $response['questionnaire_response'], true);
            }

            return [
                'id' => $response['id'],
                'response_id' => $response['response_id'],
                'name' => $response['questionnaire_name'],
                'status' => $response['status'],
                'date' => $response['create_time'],
                'questionnaire_data' => $questionnaireData
            ];
        } catch (\Throwable $e) {
            $this->logger()->error("Error getting QuestionnaireResponse details", [
                'exception' => $e,
                'questionnaire_response_id' => $questionnaireResponseId
            ]);
            return null;
        }
    }

    /**
     * Extract sub-observations data from form POST
     * AI Generated: New method to handle Design 1 sub-observations
     */
    private function extractSubObservationsData(array $mainObservation, array $postData): array
    {
        $subObservations = [];

        // Check if sub-observation data exists
        if (!empty($postData['sub_ob_value']) && is_array($postData['sub_ob_value'])) {
            foreach ($postData['sub_ob_value'] as $index => $value) {
                if (!empty($value) || !empty($postData['sub_description'][$index] ?? '')) {
                    $subObservations[] = [
                        'id' => $postData['sub_observation_id'][$index] ?? 0,
                        'form_id' => $mainObservation['form_id'],
                        'pid' => $mainObservation['pid'],
                        'encounter' => $mainObservation['encounter'],
                        'user' => $mainObservation['user'],
                        'groupname' => $mainObservation['groupname'],
                        'authorized' => $mainObservation['authorized'],
                        'parent_observation_id' => $mainObservation['id'],
                        'ob_value' => $value ?? '',
                        'ob_status' => $postData['sub_ob_status'][$index] ?? $mainObservation['ob_status'] ?? self::DEFAULT_STATUS,
                        'ob_unit' => $postData['sub_ob_unit'][$index] ?? '',
                        'description' => $postData['sub_description'][$index] ?? '',
                        'code' => $postData['sub_ob_code'][$index] ?? '',
                        'code_type' => $postData['sub_code_type'][$index] ?? '',
                        'ob_type' => $mainObservation['ob_type'],
                        'date' => $mainObservation['date'] ?? date(self::DATE_FORMAT_SAVE),
                        'date_end' => $mainObservation['date_end'] ?? date(self::DATE_FORMAT_SAVE),
                        'observation' => '', // Sub-observations do not have their own comments
                        'questionnaire_response_id' => $mainObservation['questionnaire_response_id']
                    ];
                }
            }
        }

        return $subObservations;
    }

    /**
     * Handle observation delete
     * AI Generated: Enhanced to handle sub-observations
     */
    public function deleteAction(Request $request): Response
    {
        if (!$this->getFormService()->hasFormPermission("observation")) {
            return $this->createResponse(xlt("Unauthorized access"), Response::HTTP_UNAUTHORIZED);
        }
        $session = SessionWrapperFactory::getInstance()->getActiveSession();
        if (!CsrfUtils::verifyCsrfToken($request->query->get('csrf_token'), session: $session)) {
            return $this->createResponse(
                xlt("Authentication Error"),
                Response::HTTP_UNAUTHORIZED
            );
        }
        $observationId = $request->query->getInt('id');
        $pid = $session->get('pid');
        $formId = $request->query->getInt('form_id', 0);
        // The form's own encounter, as a save uses, so a form opened from another encounter can
        // delete its observations.
        $openEncounter = $session->get('encounter');
        $encounter = $this->formEncounter($formId, $pid, $openEncounter) ?? $openEncounter;
        $committed = false;
        try {
            if ($observationId <= 0) {
                throw new InvalidArgumentException('Missing observation form id');
            }
            // first grab the observation
            QueryUtils::startTransaction();
            $observation = $this->observationService->getObservationById($observationId, $pid);
            if (!$observation) {
                // observation may have already been deleted, just redirect to list with success to avoid error loops
                return $this->createRedirectResponse(
                    $this->buildObservationFormUrl($formId, 'delete_success')
                );
            }
            if ($observation['form_id'] != $formId) {
                throw new InvalidArgumentException('Mismatched observation form id');
            }
            if ($observation['pid'] != $pid) {
                throw new InvalidArgumentException('Mismatched patient id');
            }
            if ($observation['encounter'] != $encounter) {
                throw new InvalidArgumentException('Mismatched encounter id');
            }
            if (is_numeric($pid) && $this->observationService?->isRecordedObservation($observationId, (int) $pid) === true) {
                // Read-only here; retrying can't change that, so the list says why.
                return $this->createRedirectResponse(
                    $this->buildObservationFormUrl($formId, 'delete_refused')
                );
            }
            $this->observationService->deleteObservationById($observationId, $formId, $pid, $encounter);
            QueryUtils::commitTransaction();
            $committed = true;
            return $this->createRedirectResponse(
                $this->buildObservationFormUrl($formId, 'delete_success')
            );
        } catch (\Throwable $e) {
            $this->logger()->error("Error deleting observation", [
                'exception' => $e,
                'formId' => $formId
            ]);
            return $this->createRedirectResponse(
                $this->buildObservationFormUrl($formId, 'delete_failed')
            );
        } finally {
            if (!$committed) {
                QueryUtils::rollbackTransaction();
            }
        }
    }

    /**
     * Handle observation report (unchanged from original)
     */
    public function reportAction(int $pid, int $encounter, int $cols, ?int $id): Response
    {
        if (!$this->getFormService()->hasFormPermission("observation")) {
            return $this->createResponse(xlt("Unauthorized access"), Response::HTTP_UNAUTHORIZED);
        }

        $content = $this->renderReport($pid, $encounter, $cols, $id);

        return $this->createResponse($content);
    }

    /**
     * Handle observation view (delegates to new)
     */
    public function viewAction(Request $request): Response
    {
        return $this->newAction($request);
    }

    /**
     * Create HTTP Response
     */
    private function createResponse(string $content, int $status = Response::HTTP_OK): Response
    {
        return new Response($content, $status, ['Content-Type' => 'text/html; charset=utf-8']);
    }

    private function createRedirectResponse(string $url, int $status = Response::HTTP_SEE_OTHER): RedirectResponse
    {
        return new RedirectResponse($url, $status);
    }

    private function buildObservationFormUrl(int|string $formId, string $status): string
    {
        return OEGlobalsBag::getInstance()->getWebRoot() . "/interface/forms/observation/new.php?" . QueryString::build(['id' => (string) $formId, 'status' => $status]);
    }

    /**
     * Generate form redirect HTML
     */
    private function getFormJumpHtml(string $title): string
    {
        return $this->twig->render($this->getTemplatePath('observation_formjump.html.twig'), ['title' => $title]);
    }

    /**
     * Render observation report (unchanged from original)
     */
    private function renderReport(int $pid, int $encounter, int $cols, ?int $id): string
    {
        if (!$id) {
            return "";
        }

        $parentObservation = new TokenSearchField("parent_observation_id", [new TokenSearchValue(null)]);
        $parentObservation->setModifier(SearchModifier::MISSING);
        $result = $this->observationService->searchAndPopulateChildObservations(['form_id' => $id, 'pid' => $pid, 'encounter' => $encounter,
            'parent_observation_id' => $parentObservation]);
        $observations = $result->getData();
        $formattedObs = array_map($this->formatObservationForDisplay(...), $observations);
        return $this->twig->render($this->getTemplatePath("observation_report.html.twig"), ['observations' => $formattedObs]);
    }


    /**
     * Format observation for display in list or report
     * AI Generated: New method to support consistent display formatting
     */
    public function formatObservationForDisplay(array $observation): array
    {
        return [
            'id' => $observation['id'],
            'form_id' => $observation['form_id'],
            'code' => $observation['code'] ?? '',
            'description' => $observation['description'] ?? xl('Untitled Observation'),
            'ob_type' => $observation['ob_type'] ?? '',
            'type' => $observation['ob_type_display'] ?? '',
            'status' => $observation['ob_status_display'] ?? '',
            'ob_value' => $observation['ob_value'] ?? '',
            'ob_unit' => $observation['ob_unit'] ?? '',
            'date' => $observation['date'] ?? '',
            'date_end' => $observation['date_end'] ?? '',
            'observation' => $observation['observation'] ?? '',
            'questionnaire_name' => $observation['questionnaire_name'] ?? '',
            'questionnaire_response_id' => $observation['questionnaire_response_id'] ?? null,
            'parent_observation_id' => $observation['parent_observation_id'] ?? null,
            'ob_reason_code' => $observation['ob_reason_code'] ?? '',
            'ob_reason_status' => $observation['ob_reason_status'] ?? '',
            'ob_reason_text' => $observation['ob_reason_text'] ?? '',
            'subObservations' => array_map($this->formatObservationForDisplay(...), $observation['sub_observations'] ?? [])
        ];
    }

    private function getTemplatePath(string $templateName): string
    {
        return '/forms/observation/templates/' . $templateName;
    }

    /**
     * Get ObservationService instance (for testing)
     */
    public function getObservationService(): ObservationService
    {
        return $this->observationService;
    }

    /**
     * Get FormService instance (for testing)
     */
    public function getFormService(): FormService
    {
        return $this->formService;
    }

    public function shouldShowListView(Request $request): bool
    {

        // if no id and no form_id provided we show the list view
        if (
            $request->query->getInt('id') <= 0
            && $request->query->getInt('form_id') <= 0
        ) {
            // no id provided and no form_id provided
            // show new / edit view
            return false;
        }

        // we have either a form_id (new observation) or both id and form_id provided (edit observation)
        // show the edit view
        // if we only have an id(form_id) provided we show the list view as data exists for this form
        return $request->query->getInt('form_id') <= 0;
    }

    private function logger(): LoggerInterface
    {
        return $this->logger ??= ServiceContainer::getLogger();
    }
}
