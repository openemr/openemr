<?php

/**
 * Qrda and Cda ParseService Class
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Jerry Padgett <sjpadgett@gmail.com>
 * @copyright Copyright (c) 2021-2025 Jerry Padgett <sjpadgett@gmail.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Services\Cda;

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\CDA\CDAPostParseEvent;
use OpenEMR\Events\CDA\CDAPreParseEvent;
use OpenEMR\Services\CodeTypesService;
use OpenEMR\Services\VitalsStorageUnits;
use Psr\Log\LoggerInterface;

class CdaTemplateParse
{
    /** The longest gap between two readings of one visit's record (see fetchVitalSignData()). */
    private const VISIT_GAP_SECONDS = 3600;

    /**
     * The unit each form_vitals column stores, for the vitals sent with a unit that can
     * differ from it.
     */
    private const VITAL_STORAGE_UNITS = [
        'weight' => 'lb',
        'height' => 'in',
        'head_circ' => 'in',
        'temperature' => 'degF',
    ];

    private $templateData;
    private readonly CodeTypesService $codeService;
    private $currentOid;
    protected $is_qrda_import;

    /**
     * @var \Symfony\Contracts\EventDispatcher\EventDispatcherInterface
     */
    private $ed;

    private readonly LoggerInterface $logger;

    public function __construct(public $conditionedXmlContent = "", ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? ServiceContainer::getLogger();
        $this->templateData = [];
        $this->is_qrda_import = false;
        $this->codeService = new CodeTypesService();
        $this->ed = OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher();
    }

    public function parseCDAEntryComponents($components): array
    {
        $components_oids = [
            '2.16.840.1.113883.10.20.22.4.7' => 'allergy',
            '2.16.840.1.113883.10.20.22.2.6.1' => 'allergy',
            '2.16.840.1.113883.10.20.22.2.6' => 'allergy',
            '2.16.840.1.113883.10.20.22.2.1' => 'medication',
            '2.16.840.1.113883.10.20.22.2.1.1' => 'medication',
            '2.16.840.1.113883.10.20.22.2.5.1' => 'medical_problem',
            '2.16.840.1.113883.10.20.22.2.5' => 'medical_problem',
            '2.16.840.1.113883.10.20.22.2.2' => 'immunization',
            '2.16.840.1.113883.10.20.22.2.2.1' => 'immunization',
            '2.16.840.1.113883.3.88.11.83.145' => 'procedure',
            '2.16.840.1.113883.10.20.22.2.7.1' => 'procedure',
            '2.16.840.1.113883.10.20.22.2.7' => 'procedure',
            '2.16.840.1.113883.10.20.22.2.3.1' => 'labResult',
            '2.16.840.1.113883.10.20.22.2.3' => 'labResult',
            '2.16.840.1.113883.10.20.22.2.4.1' => 'VitalSign',
            '2.16.840.1.113883.10.20.22.2.4' => 'VitalSign',
            '2.16.840.1.113883.10.20.22.2.17' => 'socialHistory',
            '2.16.840.1.113883.3.88.11.83.127' => 'encounter',
            '2.16.840.1.113883.10.20.22.2.22.1' => 'encounter',
            '2.16.840.1.113883.10.20.22.2.22' => 'encounter',
            '2.16.840.1.113883.10.20.22.4.49' => 'encounter',
            '2.16.840.1.113883.10.20.22.2.10' => 'carePlan',
            '2.16.840.1.113883.10.20.22.2.60' => 'carePlan',
            '2.16.840.1.113883.10.20.22.2.58' => 'carePlan',
            '2.16.840.1.113883.10.20.22.2.14' => 'functionalCognitiveStatus',
            '2.16.840.1.113883.10.20.22.2.56' => 'functionalCognitiveStatus',
            '1.3.6.1.4.1.19376.1.5.3.1.3.1' => 'referral',
            '2.16.840.1.113883.10.20.22.2.11.1' => 'dischargeMedications',
            '2.16.840.1.113883.10.20.22.2.41' => 'dischargeSummary',
            '2.16.840.1.113883.10.20.22.2.65' => 'clinicalNotes',
        ];

        $preParseEvent = new CDAPreParseEvent($components);
        $this->ed->dispatch($preParseEvent, CDAPreParseEvent::EVENT_HANDLE);

        foreach ($preParseEvent->getComponents() as $component) {
            if (!empty($component['section']['templateId']['root'])) {
                if (!empty($components_oids[$component['section']['templateId']['root']])) {
                    $this->currentOid = $component['section']['templateId']['root'];
                    $func_name = $components_oids[$component['section']['templateId']['root']];
                    $this->$func_name($component);
                    $postParseEvent = new CDAPostParseEvent($func_name, $this->currentOid, $component, $this->templateData);
                    $this->ed->dispatch($postParseEvent, CDAPostParseEvent::EVENT_HANDLE);
                }
            } elseif (empty($component['section']['templateId'])) {
                // uncomment for debugging information.
                error_log("section and template id empty for " . var_export($component, true));
            } elseif (count($component['section']['templateId']) > 1) {
                $this->currentOid = '';
                foreach ($component['section']['templateId'] as $key_1 => $value_1) {
                    if (!empty($components_oids[$component['section']['templateId'][$key_1]['root']])) {
                        $this->currentOid = $component['section']['templateId'][$key_1]['root'];
                        $func_name = $components_oids[$component['section']['templateId'][$key_1]['root']];
                        $this->$func_name($component);
                        $postParseEvent = new CDAPostParseEvent($func_name, $this->currentOid, $component, $this->templateData);
                        $this->ed->dispatch($postParseEvent, CDAPostParseEvent::EVENT_HANDLE);
                        break;
                    }
                }
            }

            if (!empty($postParseEvent) && $postParseEvent instanceof CDAPostParseEvent) {
                $this->templateData = $postParseEvent->getTemplateData();
            }
        }
        return $this->templateData;
    }

    /**
     * parsePatientDataSection
     *
     * @param $entryComponents //An array of QRDA entry templates
     */
    public function parseQRDAPatientDataSection($entryComponents): array
    {
        $this->is_qrda_import = true;
        $qrda_oids = [
            '2.16.840.1.113883.10.20.24.3.147' => 'fetchAllergyIntoleranceObservation',
            '2.16.840.1.113883.10.20.24.3.41' => 'fetchMedicationData',  // active medication @todo verify status all meds
            '2.16.840.1.113883.10.20.24.3.42' => 'fetchMedicationData',  // Medication Administered Act @todo honor end dates
            '2.16.840.1.113883.10.20.24.3.139' => 'fetchMedicationData', // Medication Dispensed Act @todo set med type
            '2.16.840.1.113883.10.20.24.3.105' => 'fetchMedicationData', // Medication Discharge Act
            '2.16.840.1.113883.10.20.24.3.137' => 'fetchMedicalProblemData',// diagnosis
            '2.16.840.1.113883.10.20.24.3.138' => 'fetchMedicalProblemData',// concern symptom
            '2.16.840.1.113883.10.20.24.3.140' => 'fetchImmunizationData',  // Immunization Administered (V3)
            '2.16.840.1.113883.10.20.22.4.14' => 'fetchProcedureActivityData', // procedure activity-performed 2.16.840.1.113883.10.20.24.3.64
            '2.16.840.1.113883.10.20.24.3.7' => 'fetchProcedureDeviceData', // procedure performed Device Applied
            '2.16.840.1.113883.10.20.24.3.32' => 'fetchProcedurePreformedActivity',// procedure activity-intervention
            '2.16.840.1.113883.10.20.24.3.38' => 'fetchQrdaLabResultData',  // lab test performed
            '2.16.840.1.113883.10.20.24.3.133' => 'fetchEncounterPerformed',
            '2.16.840.1.113883.10.20.24.3.143' => 'fetchCarePlanData',  // Immunization Order Substance Order @todo this is planned or goal MOVE
            '2.16.840.1.113883.10.20.24.3.47' => 'fetchCarePlanData', // Plan of Care Medication Substance Observation Activity Ordered
            '2.16.840.1.113883.10.20.24.3.130' => 'fetchCarePlanData', // Plan of Care Activity Supply CDA 2.16.840.1.113883.10.20.24.3.43
            '2.16.840.1.113883.10.20.24.3.31' => 'fetchCarePlanData', // Plan of Care Activity (act) Intervention Order
            '2.16.840.1.113883.10.20.24.3.37' => 'fetchCarePlanData', // Plan of Care Activity Observation Lab order
            '2.16.840.1.113883.10.20.24.3.17' => 'fetchCarePlanData', // Plan of Care Activity Observation Diagnostic Study, Order
            /**
             * CCDA 2.16.840.1.113883.10.20.22.4.13 - Procedure Activity Observation.
             * QRDA 2.16.840.1.113883.10.20.24.3.18 Diagnostic Study, Performed,
             * QRDA 2.16.840.1.113883.10.20.24.3.59 Physical Exam, Performed
             * QRDA '2.16.840.1.113883.10.20.24.3.54' Deceased Observation (V3) is handled in patient data parse.
             * */
            '2.16.840.1.113883.10.20.24.3.59' => 'fetchPhysicalExamPerformedData', // Physical Exam, Performed observation Vitals
            '2.16.840.1.113883.10.20.24.3.18' => 'fetchObservationPerformedData', //
            '2.16.840.1.113883.10.20.24.3.144' => 'fetchObservationPerformedData', // Assessment Performed
            '2.16.840.1.113883.10.20.24.3.54' => 'fetchDeceasedObservationData', // Deceased Observation (V3)
            '2.16.840.1.113883.10.20.24.3.55' => 'fetchPaymentSourceData', // Patient Characteristic Payer
        ];
        foreach ($entryComponents['section']['entry'] as $entry) {
            $key = array_keys($entry)[0]; // need the entry template type i.e. observation, activity, substance etc.
            if (!empty($entry[$key]['templateId']['root'])) {
                if (!empty($qrda_oids[$entry[$key]['templateId']['root']])) {
                    $this->currentOid = $entry[$key]['templateId']['root'];
                    $func_name = $qrda_oids[$entry[$key]['templateId']['root']] ?? null;
                    if (!empty($func_name)) {
                        $this->$func_name($entry);
                    }
                } else {
                    $text = $entry[$key]['templateId']['root'] . ' ' . ($entry[$key]['text'] ?: $entry[$key]['code']['displayName']);
                    error_log('Root Missing QDM: ' . $text);
                }
            } elseif (count($entry[$key]['templateId'] ?? []) > 1) {
                $key_1 = 1;
                if (!empty($qrda_oids[$entry[$key]['templateId'][$key_1]['root']])) {
                    $this->currentOid = $entry[$key]['templateId'][$key_1]['root'];
                    $func_name = $qrda_oids[$entry[$key]['templateId'][$key_1]['root']] ?? null;
                    if (!empty($func_name)) {
                        $this->$func_name($entry);
                    } else {
                        $text = $entry[$key]['templateId'][$key_1]['root'] . " Key: $key_1 " . ($entry[$key]['text'] ?: $entry[$key]['code']['displayName']);
                        error_log('Missing Function for: ' . $text);
                    }
                } elseif (count($entry[$key]['templateId'] ?? []) > 1) {
                    $key_1 = 0;
                    if (!empty($qrda_oids[$entry[$key]['templateId'][$key_1]['root']])) {
                        $this->currentOid = $entry[$key]['templateId'][$key_1]['root'];
                        $func_name = $qrda_oids[$entry[$key]['templateId'][$key_1]['root']] ?? null;
                        if (!empty($func_name)) {
                            $this->$func_name($entry);
                        } else {
                            $text = $entry[$key]['templateId'][$key_1]['root'] . " Key: $key_1 " . ($entry[$key]['text'] ?: $entry[$key]['code']['displayName']);
                            error_log('Missing  Function for: ' . $text);
                        }
                    } else {
                        $text = $entry[$key]['templateId'][$key_1]['root'] . " Key: $key_1 " . ($entry[$key]['text'] ?: $entry[$key]['code']['displayName']);
                        error_log('Missing QDM: ' . $text);
                    }
                } else {
                    $text = $entry[$key]['templateId'][$key_1]['root'] . ' ' . ($entry[$key]['text'] ?: $entry[$key]['code']['displayName']);
                    error_log('Missing QDM: ' . $text);
                }
            } elseif (!empty($entry[$key]['root'])) {
                if (!empty($qrda_oids[$entry[$key]['root']])) {
                    $this->currentOid = $entry[$key]['root'];
                    $func_name = $qrda_oids[$entry[$key]['root']] ?? null;
                    if (!empty($func_name)) {
                        $this->$func_name($entry);
                    }
                } else {
                    $text = $entry[$key]['root'] . ' ' . ($entry[$key]['text'] ?: $entry[$key]['code']['displayName']);
                    error_log('Root Missing QDM: ' . $text);
                }
            }
        }
        if (empty($this->templateData)) {
            error_log('Could not find any QDMs in document!');
        }
        return $this->templateData ?? [];
    }

    public function parseUnstructuredComponents($xml): array
    {
        $components = $xml['component'];
        $uuid = $xml['recordTarget']['patientRole']['id']['extension'] ?? null;
        if (!empty($components[0])) {
            foreach ($components as $component) {
                $item = $component['nonXMLBody']['text'];
                $this->fetchFileForImport($item, $uuid);
            }
        } else {
            $item = $components['nonXMLBody']['text'];
            $this->fetchFileForImport($item, $uuid);
        }

        return $this->templateData ?? [];
    }

    public function fetchFileForImport($component, $uuid): void
    {
        $i = 1;
        if (!empty($this->templateData['field_name_value_array']['import_file'])) {
            $i += count($this->templateData['field_name_value_array']['import_file']);
        }
        $this->templateData['field_name_value_array']['import_file'][$i]['uuid'] = $uuid;
        $this->templateData['field_name_value_array']['import_file'][$i]['hash'] = $component['hash'] ?? '';
        $this->templateData['field_name_value_array']['import_file'][$i]['mediaType'] = $component['mediaType'] ?? '';
        $this->templateData['field_name_value_array']['import_file'][$i]['category'] = $component['category'] ?? '';
        $this->templateData['field_name_value_array']['import_file'][$i]['file_name'] = $component['name'] ?? '';
        $this->templateData['field_name_value_array']['import_file'][$i]['compression'] = $component['compression'] ?? '';
        $this->templateData['field_name_value_array']['import_file'][$i]['content'] = $component['_'] ?? '';

        $this->templateData['entry_identification_array']['import_file'][$i] = $i;
    }

    public function fetchDeceasedObservationData($entry)
    {
        // handled in patient data parse.
        // leave this function to prevent parse errors.
    }

    public function fetchPaymentSourceData($entry)
    {
        if (!empty($entry['observation']['effectiveTime']['low']['value'] ?? null)) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['payer'])) {
                $i += count($this->templateData['field_name_value_array']['payer']);
            }
            $this->templateData['field_name_value_array']['payer'][$i]['status'] = $entry['observation']['statusCode']['code'] ?? null;
            $this->templateData['field_name_value_array']['payer'][$i]['code'] = $entry['observation']['value']['code'] ?? null;
            $this->templateData['field_name_value_array']['payer'][$i]['low_date'] = $entry['observation']['effectiveTime']['low']['value'] ?? null;
            $this->templateData['field_name_value_array']['payer'][$i]['high_date'] = $entry['observation']['effectiveTime']['high']['value'] ?? null;

            $this->templateData['entry_identification_array']['payer'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchObservationPerformedData($entry): void
    {
        // was also called from fetchPhysicalExamPerformedData()
        if (
            !empty($entry['observation']['value']['code'] ?? null)
            || !empty($entry['observation']['code']['code'] ?? null)
            || (!empty($entry['observation']['value']['nullFlavor'] ?? null) && empty($entry['observation']['value']['code'] ?? null))
            || (!empty($entry['observation']['entryRelationship']['observation']['value']['code'] ?? null) && ($entry['observation']['entryRelationship']['typeCode'] ?? null) === 'RSON')
        ) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['observation_preformed'])) {
                $i += count($this->templateData['field_name_value_array']['observation_preformed']);
            }
            $is_negated = !empty($entry['observation']['negationInd'] ?? false);
            $ob_type = 'assessment'; // default and 2.16.840.1.113883.10.20.24.3.144
            if ($this->currentOid === '2.16.840.1.113883.10.20.24.3.18') {
                $ob_type = 'procedure_diagnostic';
            } elseif ($this->currentOid === '2.16.840.1.113883.10.20.24.3.59') {
                $ob_type = 'physical_exam_performed';
            }

            $ob_code = $entry['observation']['code']['code'];
            $ob_system = $entry['observation']['code']['codeSystemName'] ?: ($entry['observation']['code']['codeSystem'] ?? '');
            $ob_code_text = $entry['observation']['code']['displayName'] ?? '';
            if (($entry['observation']['code']['codeSystemName'] ?? null) == 'CPT4' && !empty($entry['observation']['code']['translation']['code'])) {
                $ob_code = $entry['observation']['code']['translation']['code'];
                $ob_system = $entry['observation']['code']['translation']['codeSystemName'] ?: $entry['observation']['value']['codeSystem'] ?? '';
                $ob_code_text = $entry['observation']['code']['translation']['displayName'] ?? '';
            }
            $code = $this->codeService->resolveCode($ob_code, $ob_system, $ob_code_text);

            $result_code = [];
            $result_status = $entry['observation']['statusCode']['code'] ?? '';
            $reason_code = [];
            $reason_status = '';
            if (!empty($entry['observation']['value']['nullFlavor'])) {
                $result_code['formatted_code'] = null;
                $result_code['code_text'] = null;
                $result_status = $entry['observation']['statusCode']['code'] ?? '';
            } elseif (($entry['observation']['value']['type'] ?? '') === 'CD') {
                $ob_code = $entry['observation']['value']['code'];
                $ob_system = $entry['observation']['value']['codeSystemName'] ?: $entry['observation']['value']['codeSystem'] ?? '';
                $ob_code_text = $entry['observation']['value']['displayName'] ?? '';
                $result_code = $this->codeService->resolveCode($ob_code, $ob_system, $ob_code_text);
                $result_status = $entry['observation']['statusCode']['code'] ?? '';
            } elseif (($entry['observation']['value']['type'] ?? '') === 'PQ') {
                $result_code['formatted_code'] = 'PQ';
                $result_code['code_text'] = $entry['observation']['value']['value'] ?? '';
                $result_unit = $entry['observation']['value']['unit'] ?? '';
                $result_status = $entry['observation']['statusCode']['code'] ?? '';
            }
            if (!empty($entry['observation']['entryRelationship']['observation']['value']['code'] ?? null)) {
                // @todo inter to this moodcode RSON in full template!
                $ob_code = $entry['observation']['entryRelationship']['observation']['value']['code'];
                $ob_system = $entry['observation']['entryRelationship']['observation']['value']['codeSystemName'] ?: $entry['observation']['entryRelationship']['observation']['value']['codeSystem'] ?? '';
                $ob_code_text = $entry['observation']['entryRelationship']['observation']['value']['displayName'] ?? '';
                $reason_code = $this->codeService->resolveCode($ob_code, $ob_system, $ob_code_text);
                $reason_status = $entry['observation']['entryRelationship']['observation']['statusCode']['code'] ?? '';
            }

            $this->templateData['field_name_value_array']['observation_preformed'][$i]['observation_type'] = $ob_type;
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['extension'] = $entry['observation']['id']['extension'] ?? '';
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['root'] = $entry['observation']['id']['root'] ?? '';
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['date'] = $entry['observation']['effectiveTime']['value'] ?? '';
            if (!empty($entry['observation']['effectiveTime']['low'])) {
                $this->templateData['field_name_value_array']['observation_preformed'][$i]['date'] = $entry['observation']['effectiveTime']['low'];
                $this->templateData['field_name_value_array']['observation_preformed'][$i]['date_end'] = $entry['observation']['effectiveTime']['high'] ?? null;
            }

            if (!empty($entry['observation']['code']["nullFlavor"]) && !empty($entry['observation']['code']["valueSet"])) {
                $code['code'] = $entry['observation']['code']["valueSet"] ?? null;
                $code['formatted_code'] = 'OID:' . $entry['observation']['code']["valueSet"] ?? null;
                $code['code_text'] = $entry['observation']['text'] ?? '';
            }
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['observation_status'] = $result_status ?? '';
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['observation'] = $entry['observation']['text'] ?: $code['code_text'] ?? null;
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['code'] = $code['formatted_code'] ?? null;
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['code_text'] = $code['code_text'] ?? '';

            $this->templateData['field_name_value_array']['observation_preformed'][$i]['result_status'] = $result_status ?? '';
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['result_code'] = $result_code['formatted_code'] ?? '';
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['result_code_text'] = $result_code['code_text'] ?? '';
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['result_code_unit'] = $result_unit ?? '';

            $this->templateData['field_name_value_array']['observation_preformed'][$i]['reason_status'] = $is_negated ? 'negated' : ($reason_status ?? '');
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['reason_code'] = $reason_code['formatted_code'] ?? '';
            $this->templateData['field_name_value_array']['observation_preformed'][$i]['reason_code_text'] = $reason_code['code_text'] ?? '';

            $this->templateData['entry_identification_array']['observation_preformed'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchEncounterPerformed($entry): void
    {
        if ($this->is_qrda_import) {
            $entry = $entry['act']['entryRelationship'];
        }
        $parser = new CdaTextParser($this->conditionedXmlContent, "Imported Encounter Notes.");
        $note = $parser->parseSectionByCode("46240-8");
        $note_text = !empty($note) ? $parser->generateConsolidatedTextNote($note) : '';

        // TODO: ensure all entryRelationships are handled. These describe the various actions or codes.
        if (!empty($entry['encounter']['effectiveTime']['value']) || !empty($entry['encounter']['effectiveTime']['low']['value'])) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['encounter'])) {
                $i += count($this->templateData['field_name_value_array']['encounter']);
            }

            $this->templateData['field_name_value_array']['encounter'][$i]['extension'] = $entry['encounter']['id']['extension'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['root'] = $entry['encounter']['id']['root'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['date'] = ($entry['encounter']['effectiveTime']['value'] ?? null) ?: $entry['encounter']['effectiveTime']['low']['value'] ?? null;
            $this->templateData['field_name_value_array']['encounter'][$i]['date_end'] = $entry['encounter']['effectiveTime']['high']['value'] ?? null;

            $code_type = $entry['encounter']['code']['codeSystemName'] ?? '' ?: $entry['encounter']['code']['codeSystem'] ?? '';
            $code_text = $entry['encounter']['code']['displayName'] ?? '';
            $code = $this->codeService->resolveCode($entry['encounter']['code']['code'], $code_type, $code_text);
            if (empty($code['code'])) {
                $code['codeSystemName'] = $entry['encounter']['code']['translation']['codeSystemName'] ?? '';
                $code['code'] = $entry['encounter']['code']['translation']['code'] ?? '';
                $code['formatted_code'] = $code['codeSystemName'] . ':' . $entry['encounter']['code']['translation']['code'];
                $code['code_text'] = $entry['encounter']['code']['translation']['displayName'] ?? '';
            } elseif (empty($code['code'])) {
                $code['code_text'] = xlt("Encounter code was not provided. Encounter reason is unknown.");
            }
            if ($code == '99211') {
                $code['code_text'] = 'Office or other outpatient visit for evaluation.';
            }
            $this->templateData['field_name_value_array']['encounter'][$i]['code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['encounter'][$i]['code_text'] = $code['code_text'];

            $this->templateData['field_name_value_array']['encounter'][$i]['provider_npi'] = $entry['encounter']['performer']['assignedEntity']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['encounter'][$i]['provider_name'] = $entry['encounter']['performer']['assignedEntity']['assignedPerson']['name']['given'] ?? ''; // first
            $this->templateData['field_name_value_array']['encounter'][$i]['provider_family'] = $entry['encounter']['performer']['assignedEntity']['assignedPerson']['name']['family'] ?? ''; // last
            $this->templateData['field_name_value_array']['encounter'][$i]['provider_address'] = $entry['encounter']['performer']['assignedEntity']['addr']['streetAddressLine'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['provider_city'] = $entry['encounter']['performer']['assignedEntity']['addr']['city'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['provider_state'] = $entry['encounter']['performer']['assignedEntity']['addr']['state'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['provider_postalCode'] = $entry['encounter']['performer']['assignedEntity']['addr']['postalCode'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['provider_country'] = $entry['encounter']['performer']['assignedEntity']['addr']['country'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['represented_organization_name'] = $entry['encounter']['participant']['participantRole']['playingEntity']['name'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['represented_organization_address'] = $entry['encounter']['participant']['participantRole']['addr']['streetAddressLine'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['represented_organization_city'] = $entry['encounter']['participant']['participantRole']['addr']['city'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['represented_organization_state'] = $entry['encounter']['participant']['participantRole']['addr']['state'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['represented_organization_zip'] = $entry['encounter']['participant']['participantRole']['addr']['postalCode'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['represented_organization_country'] = $entry['encounter']['participant']['participantRole']['addr']['country'] ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['represented_organization_telecom'] = $entry['encounter']['participant']['participantRole']['telecom'] ?? '';
            // encounter diagnosis to issues list
            if (count($entry['encounter']['entryRelationship'] ?? []) > 1 && !empty($entry['encounter']['entryRelationship'][0]['act'])) {
                foreach ($entry['encounter']['entryRelationship'] as $act) {
                    $code = $this->codeService->resolveCode(
                        $act['act']['entryRelationship']['observation']['value']['code'] ?? '',
                        ($act['act']['entryRelationship']['observation']['value']['codeSystemName'] ?? '') ?: $act['act']['entryRelationship']['observation']['value']['codeSystem'] ?? '',
                        $act['act']['entryRelationship']['observation']['value']['displayName'] ?? ''
                    );
                    $this->templateData['field_name_value_array']['encounter'][$i]['encounter_diagnosis_code'][] = $code['formatted_code'];
                    $this->templateData['field_name_value_array']['encounter'][$i]['encounter_diagnosis_issue'][] = $code['code_text'];
                    $this->templateData['field_name_value_array']['encounter'][$i]['encounter_diagnosis_date'][] = $act['act']['entryRelationship']['observation']['effectiveTime']['low']['value'] ?? $this->templateData['field_name_value_array']['encounter'][$i]['date'] ?? null;
                }
            } else {
                $code = $this->codeService->resolveCode(
                    $entry['encounter']['entryRelationship']['act']['entryRelationship']['observation']['value']['code'] ?? '',
                    ($entry['encounter']['entryRelationship']['act']['entryRelationship']['observation']['value']['codeSystemName'] ?? '') ?: $entry['encounter']['entryRelationship']['act']['entryRelationship']['observation']['value']['codeSystem'] ?? '',
                    $entry['encounter']['entryRelationship']['act']['entryRelationship']['observation']['value']['displayName'] ?? ''
                );
                $this->templateData['field_name_value_array']['encounter'][$i]['encounter_diagnosis_date'] = $entry['encounter']['entryRelationship']['act']['entryRelationship']['observation']['effectiveTime']['low']['value'] ?? $this->templateData['field_name_value_array']['encounter'][$i]['date'] ?? null;
                if (empty($code['code'])) {
                    $code = $this->codeService->resolveCode(
                        $entry["encounter"]["entryRelationship"]["observation"]["value"]["code"] ?? '',
                        ($entry["encounter"]["entryRelationship"]["observation"]["value"]['codeSystemName'] ?? '') ?: $entry["encounter"]["entryRelationship"]["observation"]["value"]['codeSystem'] ?? '',
                        $entry["encounter"]["entryRelationship"]["observation"]["value"]['displayName'] ?? ''
                    );
                    $this->templateData['field_name_value_array']['encounter'][$i]['encounter_diagnosis_date'] = $this->templateData['field_name_value_array']['encounter'][$i]['date'] ?? null;
                }
                $this->templateData['field_name_value_array']['encounter'][$i]['encounter_diagnosis_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['encounter'][$i]['encounter_diagnosis_issue'] = $code['code_text'];
            }

            $discharge = $entry['encounter']['sdtc:dischargeDispositionCode'] ?? null;
            $code = '';
            if (!empty($discharge)) {
                $code = $this->codeService->getCodeWithType(($discharge['code'] ?? ''), ($discharge['codeSystemName'] ?? ''), true) ?? '';
                $option = $this->codeService->dischargeOptionIdFromCode($code) ?? '';
                if (empty($option)) {
                    $code = str_replace(" ", "-", $code); // Because "SNOMED CT" is "SNOMED-CT" in list options
                    $option = $this->codeService->dischargeOptionIdFromCode($code) ?? '';
                }
            }
            $this->templateData['field_name_value_array']['encounter'][$i]['encounter_discharge_code'] = $option ?? '';
            $this->templateData['field_name_value_array']['encounter'][$i]['reason'] = $note_text;

            $this->templateData['entry_identification_array']['encounter'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchMedicalProblemData($entry): void
    {
        if (!empty($entry['act']['entryRelationship']['observation']['value']['code']) || !empty($entry['act']['entryRelationship']['observation']['value']['codeSystem'])) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['lists1'])) {
                $i += count($this->templateData['field_name_value_array']['lists1']);
            }
            $classification = 'diagnosis';
            if ($this->currentOid == '2.16.840.1.113883.10.20.24.3.138') {
                $classification = 'concern';
            }
            $this->templateData['field_name_value_array']['lists1'][$i]['subtype'] = $classification;

            $code = [];
            if (!empty($entry['act']['entryRelationship']['observation']['value']['code'])) {
                $code = $this->codeService->resolveCode(
                    $entry['act']['entryRelationship']['observation']['value']['code'],
                    ($entry['act']['entryRelationship']['observation']['value']['codeSystemName'] ?? '') ?: $entry['act']['entryRelationship']['observation']['value']['codeSystem'] ?? '',
                    $entry['act']['entryRelationship']['observation']['value']['displayName']
                );
            } elseif (!empty($entry['act']['entryRelationship']['observation']['value']['translation']['code'])) {
                $code = $this->codeService->resolveCode(
                    $entry['act']['entryRelationship']['observation']['value']['translation']['code'],
                    ($entry['act']['entryRelationship']['observation']['value']['translation']['codeSystemName'] ?? '') ?: $entry['act']['entryRelationship']['observation']['value']['translation']['codeSystem'] ?? '',
                    $entry['act']['entryRelationship']['observation']['value']['translation']['displayName']
                );
            }
            $this->templateData['field_name_value_array']['lists1'][$i]['list_code'] = ($code['formatted_code'] ?? '') ?: $entry['act']['entryRelationship']['observation']['value']['code'] ?? '';
            $this->templateData['field_name_value_array']['lists1'][$i]['list_code_text'] = ($code['code_text'] ?? '') ?: $entry['act']['entryRelationship']['observation']['value']['displayName'] ?? '';

            $this->templateData['field_name_value_array']['lists1'][$i]['type'] = 'medical_problem';
            $this->templateData['field_name_value_array']['lists1'][$i]['extension'] = $entry['act']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['lists1'][$i]['root'] = $entry['act']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['lists1'][$i]['begdate'] = $entry['act']['effectiveTime']['low']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists1'][$i]['enddate'] = $entry['act']['effectiveTime']['high']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists1'][$i]['observation'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][1]['observation']['value']['code'] ?? null;
            $this->templateData['field_name_value_array']['lists1'][$i]['observation_text'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][1]['observation']['value']['displayName'] ?? null;
            $this->templateData['field_name_value_array']['lists1'][$i]['status'] = ($entry['act']['entryRelationship']['observation']['entryRelationship'][2]['observation']['value']['displayName'] ?? '') ?: $entry['act']['entryRelationship']['observation']['statusCode'] ?? null;
            $this->templateData['field_name_value_array']['lists1'][$i]['modified_time'] = $entry['act']['entryRelationship']['observation']['performer']['assignedEntity']['time']['value'] ?? null;
            $this->templateData['entry_identification_array']['lists1'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchAllergyIntoleranceObservation($entry)
    {
        $isNull = !empty($entry['act']['entryRelationship']['observation']['participant']['participantRole']['playingEntity']['code']['nullFlavor']);
        if (
            !empty($entry['act']['entryRelationship']['observation']['participant']['participantRole']['playingEntity']['code']['code'])
            || ($isNull && $entry['act']['effectiveTime']['low']['value'])
        ) {
            $i = 1;
            // if there are already items here we want to add to them.
            if (!empty($this->templateData['field_name_value_array']['lists2'])) {
                $i += count($this->templateData['field_name_value_array']['lists2']);
            }
            $this->templateData['field_name_value_array']['lists2'][$i]['type'] = 'allergy';
            $this->templateData['field_name_value_array']['lists2'][$i]['extension'] = $entry['act']['id']['extension'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['begdate'] = $entry['act']['effectiveTime']['low']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['enddate'] = $entry['act']['effectiveTime']['high']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['list_code'] = $entry['act']['entryRelationship']['observation']['participant']['participantRole']['playingEntity']['code']['code'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['list_code_text'] = $entry['act']['entryRelationship']['observation']['participant']['participantRole']['playingEntity']['code']['displayName'];
            $this->templateData['field_name_value_array']['lists2'][$i]['codeSystemName'] = $entry['act']['entryRelationship']['observation']['participant']['participantRole']['playingEntity']['code']['codeSystemName'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['outcome'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][1]['observation']['value']['code'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['severity_al_code'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][2]['observation']['value']['code'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['severity_al'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][2]['observation']['value']['code'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['status'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][0]['observation']['value']['displayName'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['reaction'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][1]['observation']['value']['code'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['reaction_text'] = $entry['act']['entryRelationship']['observation']['entryRelationship'][1]['observation']['value']['displayName'] ?? '';
            $this->templateData['field_name_value_array']['lists2'][$i]['modified_time'] = $entry['act']['entryRelationship']['observation']['performer']['assignedEntity']['time']['value'] ?? null;
            $this->templateData['entry_identification_array']['lists2'][$i] = $i;
        } elseif (!empty($entry['observation']['participant']['participantRole']['playingEntity']['code']['code'])) {
            $i = 1;
            // if there are already items here we want to add to them.
            if (!empty($this->templateData['field_name_value_array']['lists2'])) {
                $i += count($this->templateData['field_name_value_array']['lists2']);
            }

            $this->templateData['field_name_value_array']['lists2'][$i]['type'] = 'allergy';
            $this->templateData['field_name_value_array']['lists2'][$i]['extension'] = $entry['observation']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['begdate'] = $entry['observation']['effectiveTime']['low']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['enddate'] = $entry['observation']['effectiveTime']['high']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['status'] = $entry['observation']['statusCode']['code'] ?? null;

            $code = $this->codeService->resolveCode(
                $entry['observation']['participant']['participantRole']['playingEntity']['code']['code'] ?? null,
                $entry['observation']['participant']['participantRole']['playingEntity']['code']['codeSystemName'] ?? null,
                $entry['observation']['participant']['participantRole']['playingEntity']['code']['displayName'] ?: $entry['observation']['participant']['participantRole']['playingEntity']['name'] ?? null
            );
            $this->templateData['field_name_value_array']['lists2'][$i]['list_code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['lists2'][$i]['list_code_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['lists2'][$i]['codeSystemName'] = $code['formatted_code_type'];

            $this->templateData['field_name_value_array']['lists2'][$i]['outcome'] = $entry['observation']['entryRelationship'][1]['observation']['value']['code'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['severity_al_code'] = $entry['observation']['entryRelationship'][2]['observation']['value']['code'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['severity_al'] = $entry['observation']['entryRelationship'][2]['observation']['value']['code'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['status'] = $entry['observation']['entryRelationship'][0]['observation']['value']['displayName'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['reaction'] = $entry['observation']['entryRelationship'][1]['observation']['value']['code'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['reaction_text'] = $entry['observation']['entryRelationship'][1]['observation']['value']['displayName'] ?? null;
            $this->templateData['field_name_value_array']['lists2'][$i]['modified_time'] = $entry['observation']['performer']['assignedEntity']['time']['value'] ?? null;
            $this->templateData['entry_identification_array']['lists2'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchMedicationData($entry): void
    {
        // @todo provider not correct.
        if (!empty($entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'])) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['lists3'])) {
                $i += count($this->templateData['field_name_value_array']['lists3']);
            }

            $substanceAdministration_oids = [
                '2.16.840.1.113883.10.20.24.3.41' => 'active',
                '2.16.840.1.113883.10.20.24.3.42' => 'administered',
                '2.16.840.1.113883.10.20.24.3.139' => 'dispensed',
                '2.16.840.1.113883.10.20.24.3.105' => 'discharge',
            ];
            $request_type = '';
            if ($this->is_qrda_import) {
                if (!empty($entry['substanceAdministration']['templateId']['root'])) {
                    $request_type = $substanceAdministration_oids[$entry['substanceAdministration']['templateId']['root']];
                } elseif (!empty($entry['substanceAdministration']['templateId'][1]['root'])) {
                    $request_type = $substanceAdministration_oids[$entry['substanceAdministration']['templateId'][1]['root']];
                }
            }

            $code = $this->codeService->resolveCode(
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'],
                'RXNORM',
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['displayName']
            );

            $this->templateData['field_name_value_array']['lists3'][$i]['type'] = 'medication';
            $this->templateData['field_name_value_array']['lists3'][$i]['request_type'] = $request_type;
            $this->templateData['field_name_value_array']['lists3'][$i]['extension'] = $entry['substanceAdministration']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['root'] = $entry['substanceAdministration']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['completion_status'] = $entry['substanceAdministration']['statusCode']['code'] ?? null;

            $this->templateData['field_name_value_array']['lists3'][$i]['begdate'] = date('Y-m-d');
            if (!empty($entry['substanceAdministration']['effectiveTime'][0]['low']['value'])) {
                $this->templateData['field_name_value_array']['lists3'][$i]['begdate'] = $entry['substanceAdministration']['effectiveTime'][0]['low']['value'];
                $this->templateData['field_name_value_array']['lists3'][$i]['enddate'] = $entry['substanceAdministration']['effectiveTime'][0]['high']['value'] ?? null;
            } elseif (!empty($entry['substanceAdministration']['effectiveTime']['low']['value'])) {
                $this->templateData['field_name_value_array']['lists3'][$i]['begdate'] = $entry['substanceAdministration']['effectiveTime']['low']['value'];
                $this->templateData['field_name_value_array']['lists3'][$i]['enddate'] = $entry['substanceAdministration']['effectiveTime']['high']['value'] ?? null;
            }

            $this->templateData['field_name_value_array']['lists3'][$i]['route'] = $entry['substanceAdministration']['routeCode']['code'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['route_display'] = $entry['substanceAdministration']['routeCode']['displayName'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['dose'] = number_format((float)$entry['substanceAdministration']['doseQuantity']['value'], 2, '.', '');

            $this->templateData['field_name_value_array']['lists3'][$i]['dose_unit'] = $entry['substanceAdministration']['doseQuantity']['unit'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['rate'] = $entry['substanceAdministration']['rateQuantity']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['rate_unit'] = $entry['substanceAdministration']['rateQuantity']['unit'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['drug_code'] = $code['code'];
            $this->templateData['field_name_value_array']['lists3'][$i]['drug_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['lists3'][$i]['note'] = $entry['substanceAdministration']['text']['reference']['value'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['indication'] = $entry['substanceAdministration']['entryRelationship'][0]['observation']['value']['displayName'] ?? ($entry['substanceAdministration']['entryRelationship']['observation']['value']['displayName'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['prn'] = $entry['substanceAdministration']['precondition']['criterion']['value']['displayName'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['modified_time'] = $entry['substanceAdministration']['entryRelationship'][1]['supply']['author']['time']['value'] ?? null;

            $this->templateData['field_name_value_array']['lists3'][$i]['provider_title'] = $entry['substanceAdministration']['performer']['assignedEntity']['assignedPerson']['name']['prefix'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['assignedPerson']['name']['prefix'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_fname'] = $entry['substanceAdministration']['performer']['assignedEntity']['assignedPerson']['name']['given'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['assignedPerson']['name']['given'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_lname'] = $entry['substanceAdministration']['performer']['assignedEntity']['assignedPerson']['name']['family'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['assignedPerson']['name']['family'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_root'] = $entry['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_address'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['streetAddressLine'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['streetAddressLine'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_city'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['city'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['city'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_state'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['state'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['state'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_postalCode'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['postalCode'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['postalCode'] ?? null);
            $this->templateData['field_name_value_array']['lists3'][$i]['provider_country'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['country']['value'] ?? ($entry['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['country'] ?? null);

            $this->templateData['entry_identification_array']['lists3'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchImmunizationData($entry): void
    {
        if (
            !empty($entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'])
            || !empty($entry['substanceAdministration']['negationInd']) == "true"
        ) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['immunization'])) {
                $i += count($this->templateData['field_name_value_array']['immunization']);
            }
            $this->templateData['field_name_value_array']['immunization'][$i]['extension'] = $entry['substanceAdministration']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['root'] = $entry['substanceAdministration']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['administered_date'] = $entry['substanceAdministration']['effectiveTime']['value'] ?: $entry['substanceAdministration']['effectiveTime']['low']['value'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['route_code'] = $entry['substanceAdministration']['routeCode']['code'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['route_code_text'] = $entry['substanceAdministration']['routeCode']['displayName'] ?? null;

            $code = $this->codeService->resolveCode(
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'] ?? null,
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['codeSystemName'] ?? null,
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['displayName']
            );
            $code = $this->codeService->resolveCode(
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'],
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['codeSystemName'] ?? $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['codeSystem'],
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['displayName']
            );
            if (!empty($entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']["nullFlavor"])) {
                $code['code'] = 'OID:' . $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']["valueSet"] ?? null;
                $code['formatted_code'] = 'OID:' . $code['code'];
                $code['code_text'] = $entry['substanceAdministration']['text'] ?? '';
            }
            $this->templateData['field_name_value_array']['immunization'][$i]['cvx_code'] = $code['code'];
            $this->templateData['field_name_value_array']['immunization'][$i]['cvx_code_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['immunization'][$i]['amount_administered'] = $entry['substanceAdministration']['doseQuantity']['value'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['amount_administered_unit'] = $entry['substanceAdministration']['doseQuantity']['unit'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['completion_status'] = $entry['substanceAdministration']['statusCode']['code'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['manufacturer'] = $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturerOrganization']['name'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_npi'] = $entry['substanceAdministration']['performer']['assignedEntity']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_name'] = $entry['substanceAdministration']['performer']['assignedEntity']['assignedPerson']['name']['given'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_family'] = $entry['substanceAdministration']['performer']['assignedEntity']['assignedPerson']['name']['family'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_address'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['streetAddressLine'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_city'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['city'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_state'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['state'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_postalCode'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['postalCode'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_country'] = $entry['substanceAdministration']['performer']['assignedEntity']['addr']['country'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['provider_telecom'] = $entry['substanceAdministration']['performer']['assignedEntity']['telecom']['value'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['represented_organization'] = $entry['substanceAdministration']['performer']['assignedEntity']['representedOrganization']['name'] ?? null;
            $this->templateData['field_name_value_array']['immunization'][$i]['represented_organization_tele'] = $entry['substanceAdministration']['performer']['assignedEntity']['representedOrganization']['telecom'] ?? null;

            if (($entry['substanceAdministration']['entryRelationship'] ?? '') && ($entry['substanceAdministration']['entryRelationship']['observation']['value']['code'] ?? '')) {
                $code = $this->codeService->resolveCode(
                    $entry['substanceAdministration']['entryRelationship']['observation']['value']['code'],
                    $entry['substanceAdministration']['entryRelationship']['observation']['value']['codeSystemName'] ?: $entry['substanceAdministration']['entryRelationship']['observation']['value']['codeSystem'] ?? '',
                    $entry['substanceAdministration']['entryRelationship']['observation']['value']['displayName']
                );
                $this->templateData['field_name_value_array']['immunization'][$i]['reason_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['immunization'][$i]['reason_code_text'] = $code['code_text'];
                $this->templateData['field_name_value_array']['immunization'][$i]['reason_description'] = $code['code_text'] ?? $entry['observation']['text'];
                $date_low = $entry['substanceAdministration']['entryRelationship']['observation']['effectiveTime']['low']['value'] ?? null;
                $date_high = $entry['substanceAdministration']['entryRelationship']['observation']['effectiveTime']['high']['value'] ?? null;
                $this->templateData['field_name_value_array']['immunization'][$i]['reason_date_low'] = $date_low;
                $this->templateData['field_name_value_array']['immunization'][$i]['reason_date_high'] = $date_high;
            }

            $this->templateData['field_name_value_array']['immunization'][$i]['reason_status'] = (($entry['substanceAdministration']['negationInd'] ?? 'false') == 'true') ? 'negated' : null;
            $this->templateData['entry_identification_array']['immunization'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchProcedureActivityData($entry): void
    {
        if (
            (!empty($entry['procedure']['code']['code']) || !empty($entry['procedure']['code']["nullFlavor"] ?? ''))
            && ($entry['procedure']['code']["nullFlavor"] ?? '') != 'NI'
        ) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['procedure'])) {
                $i += count($this->templateData['field_name_value_array']['procedure']);
            }

            $code = $this->codeService->resolveCode(
                $entry['procedure']['code']['code'] ?? '',
                ($entry['procedure']['code']['codeSystemName'] ?? '') ?: $entry['procedure']['code']['codeSystem'] ?? null,
                $entry['procedure']['code']['displayName'] ?? ''
            );
            if (!empty($entry['procedure']['code']["nullFlavor"]) && !empty($entry['procedure']['code']["valueSet"])) {
                $code['code'] = $entry['procedure']['code']["valueSet"] ?? null;
                $code['formatted_code'] = 'OID:' . $entry['procedure']['code']["valueSet"] ?? null;
                $code['code_text'] = $entry['procedure']['text'] ?? '';
            }

            $procedure_type = 'order';

            $this->templateData['field_name_value_array']['procedure'][$i]['extension'] = $entry['procedure']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['root'] = $entry['procedure']['id']['root'] ?? null;

            $this->templateData['field_name_value_array']['procedure'][$i]['code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['procedure'][$i]['code_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['procedure'][$i]['codeSystemName'] = $code['formatted_code_type'];

            $this->templateData['field_name_value_array']['procedure'][$i]['procedure_type'] = $procedure_type;
            $this->templateData['field_name_value_array']['procedure'][$i]['status'] = $entry['procedure']['statusCode']['code'] ?? '';

            if (!empty($entry['procedure']['effectiveTime']['low']['value'])) {
                $this->templateData['field_name_value_array']['procedure'][$i]['date'] = $entry['procedure']['effectiveTime']['low']['value'] ?? null;
                $this->templateData['field_name_value_array']['procedure'][$i]['date_end'] = $entry['procedure']['effectiveTime']['high']['value'] ?? null;
            } else {
                $this->templateData['field_name_value_array']['procedure'][$i]['date'] = $entry['procedure']['effectiveTime']['value'] ?? null;
            }

            // check for a reason code if observation.
            if (is_array($entry['procedure']['entryRelationship'] ?? '')) {
                $entryRelationship = $entry['procedure']['entryRelationship'][1];
            } else {
                $entryRelationship = $entry['procedure']['entryRelationship'] ?? '';
            }
            if ($entryRelationship['observation']['value']['code'] ?? '') {
                $code = $this->codeService->resolveCode(
                    $entryRelationship['observation']['value']['code'],
                    $entryRelationship['observation']['value']['codeSystemName'] ?: $entryRelationship['observation']['value']['codeSystem'] ?? '',
                    $entryRelationship['observation']['value']['displayName']
                );
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_code_text'] = $code['code_text'];
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_description'] = $code['code_text'] ?? $entry['observation']['text'];
                $date_low = $entryRelationship['observation']['effectiveTime']['low']['value'] ?? null;
                $date_high = $entryRelationship['observation']['effectiveTime']['high']['value'] ?? null;
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_date_low'] = $date_low;
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_date_high'] = $date_high;
            }

            $this->templateData['field_name_value_array']['procedure'][$i]['reason_status'] = (($entry['procedure']['negationInd'] ?? 'false') == 'true') ? 'negated' : null;

            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization1'] = $entry['procedure']['performer']['assignedEntity']['representedOrganization']['name'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_address1'] = $entry['procedure']['performer']['assignedEntity']['addr']['streetAddressLine'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_city1'] = $entry['procedure']['performer']['assignedEntity']['addr']['city'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_state1'] = $entry['procedure']['performer']['assignedEntity']['addr']['state'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_postalcode1'] = $entry['procedure']['performer']['assignedEntity']['addr']['postalCode'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_country1'] = $entry['procedure']['performer']['assignedEntity']['addr']['country'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_telecom1'] = $entry['procedure']['performer']['assignedEntity']['telecom']['value'] ?? null;

            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization2'] = $entry['procedure']['participant']['participantRole']['playingEntity']['name'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_address2'] = $entry['procedure']['participant']['participantRole']['addr']['streetAddressLine'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_city2'] = $entry['procedure']['participant']['participantRole']['addr']['city'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_state2'] = $entry['procedure']['participant']['participantRole']['addr']['state'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_postalcode2'] = $entry['procedure']['participant']['participantRole']['addr']['postalCode'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['represented_organization_country2'] = $entry['procedure']['participant']['participantRole']['addr']['country'] ?? null;

            $this->templateData['entry_identification_array']['procedure'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchProcedureDeviceData($entry): void
    {
        if (!empty($entry['procedure']['code']['code']) && (($entry['procedure']['negationInd'] ?? 'false') != 'true')) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['procedure'])) {
                $i += count($this->templateData['field_name_value_array']['procedure']);
            }

            // future may need device status code
            /*$code_proc_type = $this->codeService->resolveCode(
                $entry['procedure']['code']['code'] ?? '',
                $entry['procedure']['code']['codeSystemName'] ?: $entry['procedure']['code']['codeSystem'] ?? null,
                $entry['procedure']['code']['displayName'] ?? ''
            );*/

            $code = $this->codeService->resolveCode(
                $entry['procedure']['participant']['participantRole']['playingDevice']['code']['code'] ?? '',
                $entry['procedure']['participant']['participantRole']['playingDevice']['code']['codeSystem'] ?? null,
                $entry['procedure']['participant']['participantRole']['playingDevice']['code']['displayName'] ?? ''
            );

            $this->templateData['field_name_value_array']['procedure'][$i]['procedure_type'] = 'device';

            $this->templateData['field_name_value_array']['procedure'][$i]['status'] = $entry['procedure']['statusCode']['code'] ?? '';

            $this->templateData['field_name_value_array']['procedure'][$i]['extension'] = $entry['procedure']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['root'] = $entry['procedure']['id']['root'] ?? null;

            $this->templateData['field_name_value_array']['procedure'][$i]['code'] = $code['code'];
            $this->templateData['field_name_value_array']['procedure'][$i]['code_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['procedure'][$i]['codeSystemName'] = $code['formatted_code_type'];

            if (!empty($entry['procedure']['effectiveTime']['low']['value'])) {
                $this->templateData['field_name_value_array']['procedure'][$i]['date'] = $entry['procedure']['effectiveTime']['low']['value'] ?? null;
            } else {
                $this->templateData['field_name_value_array']['procedure'][$i]['date'] = $entry['procedure']['effectiveTime']['value'] ?? null;
            }

            $this->templateData['entry_identification_array']['procedure'][$i] = $i;
        }
    }

    /**
     * @param $entry
     */
    public function fetchProcedurePreformedActivity($entry): void
    {
        if (!empty($entry['act']['code']['code']) || (($entry['act']['negationInd'] ?? 'false') == 'true')) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['procedure'])) {
                $i += count($this->templateData['field_name_value_array']['procedure']);
            }

            $procedure_type = 'intervention';
            if (!empty($entry['act']['templateId'][1]['root']) && $entry['act']['templateId'][1]['root'] == '2.16.840.1.113883.10.20.24.3.32') {
                $procedure_type = 'intervention';
            }

            $code = $this->codeService->resolveCode(
                $entry['act']['code']['code'] ?? '',
                $entry['act']['code']['codeSystemName'] ?: $entry['act']['code']['codeSystem'] ?? null,
                $entry['act']['code']['displayName'] ?? $entry['act']['text']
            );
            // negated oid
            if (!empty($entry["act"]["code"]["nullFlavor"]) && !empty($entry['act']['code']["valueSet"])) {
                $code['code'] = 'OID:' . $entry["act"]["code"]["valueSet"] ?? null;
                $code['formatted_code'] = 'OID:' . $entry["act"]["code"]["valueSet"] ?? null;
                $code['code_text'] = $entry['act']['text'] ?? '';
            }

            $this->templateData['field_name_value_array']['procedure'][$i]['procedure_type'] = $procedure_type;

            $this->templateData['field_name_value_array']['procedure'][$i]['status'] = $entry['act']['statusCode']['code'] ?? '';

            $this->templateData['field_name_value_array']['procedure'][$i]['extension'] = $entry['act']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['procedure'][$i]['root'] = $entry['act']['id']['root'] ?? null;

            $this->templateData['field_name_value_array']['procedure'][$i]['code'] = $code['code'] ?? '';
            $this->templateData['field_name_value_array']['procedure'][$i]['code_text'] = $entry['act']['text'] ?? $code['code_text'] ?? '';
            $this->templateData['field_name_value_array']['procedure'][$i]['codeSystemName'] = $code['formatted_code_type'] ?? '';

            if (!empty($entry['act']['effectiveTime']['low']['value'])) {
                $this->templateData['field_name_value_array']['procedure'][$i]['date'] = $entry['act']['effectiveTime']['low']['value'] ?? null;
                $this->templateData['field_name_value_array']['procedure'][$i]['date_end'] = $entry['act']['effectiveTime']['high']['value'] ?? null;
            } else {
                $this->templateData['field_name_value_array']['procedure'][$i]['date'] = $entry['act']['effectiveTime']['value'] ?? null;
            }

            $reason_code = $entry["act"]["entryRelationship"]["observation"]["value"]["code"] ?? null;
            if ($reason_code) {
                $reason_system = $entry["act"]["entryRelationship"]["observation"]["value"]["codeSystem"];
                $reason_name = $entry["act"]["entryRelationship"]["observation"]["value"]["codeSystemName"];
                $code = $this->codeService->resolveCode(
                    $reason_code,
                    $reason_name ?: $reason_system ?? '',
                    ''
                );
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_code_text'] = $code['code_text'];
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_description'] = $code['code_text'] ?? $entry['act']['text'];
                $date_low = $entry["act"]["entryRelationship"]["observation"]['effectiveTime']['low']['value'] ?? null;
                $date_high = $entry["act"]["entryRelationship"]["observation"]['effectiveTime']['high']['value'] ?? null;
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_date_low'] = $date_low;
                $this->templateData['field_name_value_array']['procedure'][$i]['reason_date_high'] = $date_high;
            }
            $this->templateData['field_name_value_array']['procedure'][$i]['reason_status'] = (($entry['act']['negationInd'] ?? 'false') == 'true') ? 'negated' : null;
            $this->templateData['entry_identification_array']['procedure'][$i] = $i;
        }
    }

    public function allergy($component)
    {
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchAllergyIntoleranceObservation($value);
            }
        } else {
            $this->fetchAllergyIntoleranceObservation($component['section']['entry'] ?? null);
        }
    }

    public function medication($component)
    {
        $component['section']['text'] = '';
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchMedicationData($value);
            }
        } else {
            $this->fetchMedicationData($component['section']['entry'] ?? null);
        }
    }

    public function medical_problem($component)
    {
        $component['section']['text'] = '';
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchMedicalProblemData($value);
            }
        } else {
            $this->fetchMedicalProblemData($component['section']['entry'] ?? null);
        }
    }

    public function immunization($component)
    {
        $component['section']['text'] = '';
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchImmunizationData($value);
            }
        } else {
            $this->fetchImmunizationData($component['section']['entry'] ?? '');
        }
    }

    public function procedure($component)
    {
        $component['section']['text'] = '';
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $key => $value) {
                if ($key % 3 != 0) {
                    // TODO add two additional templates for type if needed in future.
                    //continue; //every third entry section has the procedure details
                }

                $this->fetchProcedureActivityData($value);
            }
        } else {
            $this->fetchProcedureActivityData($component['section']['entry'] ?? null);
        }
    }

    public function labResult($component): void
    {
        $component['section']['text'] = '';

        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchLabResultData($value);
            }
        } else {
            $this->fetchLabResultData($component['section']['entry'] ?? null);
        }
    }

    public function fetchLabResultData($lab_result_data): void
    {
        $i = 1;
        if (!empty($this->templateData['field_name_value_array']['procedure_result'])) {
            $i += count($this->templateData['field_name_value_array']['procedure_result']);
        }
        if (!empty($lab_result_data['organizer']['component'])) {
            foreach ($lab_result_data['organizer']['component'] as $key => $value) {
                if (empty($value['observation'])) {
                    $value = [$key => $value];
                }
                if (!empty($value['observation']['code']['code'])) {
                    $code = $this->codeService->resolveCode(
                        $lab_result_data['organizer']['code']['code'] ?? '',
                        ($lab_result_data['organizer']['code']['codeSystemName'] ?? '') ?: $lab_result_data['organizer']['code']['codeSystem'] ?? '',
                        $lab_result_data['organizer']['code']['displayName'] ?? ''
                    );
                    if (empty($lab_result_data['organizer']['id']['extension'])) {
                        $lab_result_data['organizer']['id']['extension'] = $lab_result_data['organizer']['id']['root'] ?? null;
                    }
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['extension'] = $lab_result_data['organizer']['id']['extension'] ?? null;
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['root'] = $lab_result_data['organizer']['id']['root'] ?? null;
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['proc_code'] = $code['formatted_code'] ?? null;
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['proc_text'] = $code['code_text'] ?? null;
                    if (!empty($value['observation']['effectiveTime']['low']['value'])) {
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['date'] = $value['observation']['effectiveTime']['low']['value'];
                    } else {
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['date'] = $value['observation']['effectiveTime']['value'] ?? null;
                    }

                    $this->templateData['field_name_value_array']['procedure_result'][$i]['status'] = $lab_result_data['organizer']['statusCode']['code'] ?? null;

                    if (empty($value['observation']['id']['extension'])) {
                        $value['observation']['id']['extension'] = $value['observation']['id']['root'] ?? null;
                    }
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['results_extension'] = $value['observation']['id']['extension'] ?? null;
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['results_root'] = $value['observation']['id']['root'] ?? null;
                    // @TODO code lookup here
                    $code = $this->codeService->resolveCode(
                        $value['observation']['code']['code'],
                        $value['observation']['code']['codeSystemName'] ?? 'LOINC',
                        $value['observation']['code']['displayName'] ?? ''
                    );
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['results_code'] = $code['code'] ?? null;
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['results_text'] = $code['code_text'] ?? null;
                    $this->templateData['field_name_value_array']['procedure_result'][$i]['results_date'] = $value['observation']['effectiveTime']['value'] ?? null;
                    if ($value['observation']['value']['type'] == 'ST') {
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_value'] = $value['observation']['value']['_'] ?? null;
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_unit'] = 'UNK'; // must be set to save
                    } elseif ($value['observation']['value']['type'] == 'CO') {
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_value'] = $value['observation']['value']['displayName'] ?? null;
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_unit'] = $value['observation']['value']['unit'] ?: 'UNK';
                    } else {
                        $quantity = self::quantity($value['observation']['value'] ?? null);
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_value'] = $quantity['value'];
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_unit'] = $quantity['unit'] ?: 'UNK';
                    }
                    if (!empty($value['observation']['referenceRange']['observationRange']['text'])) {
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_range'] = $value['observation']['referenceRange']['observationRange']['text'];
                    } else {
                        $low = self::quantity($value['observation']['referenceRange']['observationRange']['value']['low'] ?? null);
                        $high = self::quantity($value['observation']['referenceRange']['observationRange']['value']['high'] ?? null);
                        $this->templateData['field_name_value_array']['procedure_result'][$i]['results_range'] = ($low['value'] ?? '') . ' ' . ($high['value'] ?? '') . ' ' . $low['unit'];
                    }

                    $this->templateData['entry_identification_array']['procedure_result'][$i] = $i;
                    $i++;
                }
            }
        }
    }

    /**
     * A physical quantity's number and unit. A unit that isn't UCUM comes as nullFlavor="OTH"
     * with the number and the unit's text in a translation, as in HL7's "Results Unit Non-UCUM"
     * example; that is how OpenEMR's own export sends one.
     *
     * @return array{value: ?string, unit: string}
     */
    private static function quantity(mixed $pq): array
    {
        if (!is_array($pq)) {
            return ['value' => null, 'unit' => ''];
        }
        $unit = is_string($pq['unit'] ?? null) ? $pq['unit'] : '';
        if (is_string($pq['value'] ?? null)) {
            return ['value' => $pq['value'], 'unit' => $unit];
        }
        // One translation comes as that translation, several as a list; take the first with a number.
        $translations = $pq['translation'] ?? null;
        if (is_array($translations) && !array_is_list($translations)) {
            $translations = [$translations];
        }
        foreach (is_array($translations) ? $translations : [] as $translation) {
            if (is_array($translation) && is_string($translation['value'] ?? null)) {
                $text = $translation['originalText'] ?? null;
                return ['value' => $translation['value'], 'unit' => is_string($text) ? trim($text) : ''];
            }
        }
        return ['value' => null, 'unit' => $unit];
    }

    public function fetchQrdaLabResultData($entry)
    {
        $i = 1;
        if (!empty($this->templateData['field_name_value_array']['procedure_result'])) {
            $i += count($this->templateData['field_name_value_array']['procedure_result']);
        }
        if (!empty($entry['observation']['code']['code'])) {
            $code = $this->codeService->resolveCode(
                $entry['observation']['code']['code'] ?? '',
                $entry['observation']['code']['codeSystemName'] ?: $entry['observation']['code']['codeSystem'] ?? '',
                $entry['observation']['code']['displayName'] ?? ''
            );

            $this->templateData['field_name_value_array']['procedure_result'][$i]['extension'] = $entry['observation']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['procedure_result'][$i]['root'] = $entry['observation']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['procedure_result'][$i]['proc_code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['procedure_result'][$i]['proc_text'] = $code['code_text'];

            if (!empty($entry['observation']['effectiveTime']['low']['value'])) {
                $this->templateData['field_name_value_array']['procedure_result'][$i]['date'] = $entry['observation']['effectiveTime']['low']['value'];
            } else {
                $this->templateData['field_name_value_array']['procedure_result'][$i]['date'] = $entry['observation']['effectiveTime']['value'] ?? null;
            }
            $this->templateData['field_name_value_array']['procedure_result'][$i]['status'] = $entry['observation']['statusCode']['code'] ?? null;

            $value = $entry['observation']['entryRelationship'] ?? null;
            if (!empty($value)) {
                // find the result template
                foreach ($entry['observation'] as $find_value) {
                    // check if a ccda result template
                    $flag = false;
                    foreach ($find_value as $val) {
                        if (is_array($val)) {
                            if ($val['templateId'][0]['root'] == '2.16.840.1.113883.10.20.22.4.2') {
                                $flag = true;
                                break;
                            }
                            if ($val['observation']['templateId'][0]['root'] == '2.16.840.1.113883.10.20.22.4.2') {
                                $flag = true;
                                $value = $val;
                                break;
                            }
                        }
                    }
                    if ($flag) {
                        break;
                    }
                }
            }
            if (empty($value)) {
                $this->templateData['entry_identification_array']['procedure_result'][$i] = $i;
                return;
            }
            $code = $this->codeService->resolveCode(
                $value['observation']['code']['code'] ?? null,
                $value['observation']['code']['codeSystemName'] ?? $value['observation']['code']['codeSystem'] ?? '',
                $value['observation']['code']['displayName'] ?? ''
            );
            $this->templateData['field_name_value_array']['procedure_result'][$i]['results_code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['procedure_result'][$i]['results_text'] = $code['code_text'];

            $this->templateData['field_name_value_array']['procedure_result'][$i]['results_extension'] = $value['observation']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['procedure_result'][$i]['results_root'] = $value['observation']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['procedure_result'][$i]['results_date'] = $value['observation']['effectiveTime']['value'] ?? null;
            if ($value['observation']['value']['type'] == 'ST') {
                $this->templateData['field_name_value_array']['procedure_result'][$i]['results_value'] = $value['observation']['value']['_'] ?? null;
                $this->templateData['field_name_value_array']['procedure_result'][$i]['results_unit'] = 'UNK'; // must be set to save
            } else {
                $this->templateData['field_name_value_array']['procedure_result'][$i]['results_value'] = $value['observation']['value']['value'] ?? null;
                $this->templateData['field_name_value_array']['procedure_result'][$i]['results_unit'] = $value['observation']['value']['unit'] ?: 'UNK';
            }

            if (!empty($value['observation']['referenceRange']['observationRange']['text'])) {
                $this->templateData['field_name_value_array']['procedure_result'][$i]['results_range'] = $value['observation']['referenceRange']['observationRange']['text'];
            } else {
                $this->templateData['field_name_value_array']['procedure_result'][$i]['results_range'] = ($value['observation']['referenceRange']['observationRange']['value']['low']['value'] ?? '') . '-' . ($value['observation']['referenceRange']['observationRange']['value']['high']['value'] ?? '') . ' ' . ($value['observation']['referenceRange']['observationRange']['value']['low']['unit'] ?? '');
            }

            $this->templateData['entry_identification_array']['procedure_result'][$i] = $i;
        }
    }

    public function VitalSign($component)
    {
        $component['section']['text'] = '';
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchVitalSignData($value);
            }
        } else {
            $this->fetchVitalSignData($component['section']['entry'] ?? null);
        }
    }

    public function fetchVitalSignData($vital_sign_data)
    {
        $components = self::withIntervalStartTimes(self::organizerComponents($vital_sign_data));
        $firstTime = null;
        foreach ($components as $component) {
            $firstTime ??= self::componentTime($component);
        }
        if ($firstTime !== null) {
            $organizer = is_array($vital_sign_data) ? ($vital_sign_data['organizer'] ?? null) : null;
            $id = is_array($organizer) && is_array($organizer['id'] ?? null) ? $organizer['id'] : [];
            $vitals_array = [
                '8310-5' => 'temperature',
                '8462-4' => 'bpd',
                '8480-6' => 'bps',
                '8287-5' => 'head_circ',
                '9843-4' => 'head_circ', // Head occipital-frontal circumference, the FHIR and US Core code
                '8867-4' => 'pulse',
                '8302-2' => 'height',
                '2710-2' => 'oxygen_saturation',
                '59408-5' => 'oxygen_saturation',
                '9279-1' => 'respiration',
                '3141-9' => 'weight',
                '29463-7' => 'weight', // Body weight, the FHIR and US Core vital signs code
                '39156-5' => 'BMI'
            ];

            // Every component (OpenEMR's own export writes respiration, temperature and oxygen saturation after
            // the ninth), read first by time. At one time an oxygen saturation, weight or head circumference joins
            // the group holding the same value under its other code (2710-2 and 59408-5, 3141-9 and 29463-7,
            // 8287-5 and 9843-4); any reading joins the first group with none of its
            // measures, else starts another group; and afterwards a group whose every value one earlier group at
            // that time already holds (a reading sent twice) folds into it. So a blood pressure taken twice under
            // one day-only time keeps each pair, whichever half repeats. Then the groups are read in time order
            // as visits: a group joins the latest record when it's within an hour of that record's last reading
            // (or one time is the other at less precision: a day, an hour) and holds none of its measures, else
            // starts a record dated by its own time. Readings
            // of different measures minutes apart are one record (C-CDA dates an organizer by an interval around
            // them), a measure taken again is another, a later visit is its own record, and an organizer of
            // several dates (Synthea writes all of a patient's vital signs into one, #12302) is a record per
            // date. Nothing is merged over a value. A component with no time of its own is read with the
            // organizer's first.
            $times = [];
            $readings = [];
            $codes = [];
            foreach ($components as $component) {
                $time = self::componentTime($component) ?? $firstTime;
                $values = $this->componentValues($component, $vitals_array);
                if ($values === []) {
                    continue;
                }
                $code = self::componentCode($component);
                $target = self::groupFor($times, $readings, $codes, $time, $values, $code);
                if ($target === null) {
                    $times[] = $time;
                    $readings[] = [];
                    $codes[] = [];
                    $target = count($times) - 1;
                }
                foreach ($values as $column => $value) {
                    if ($value !== null && !array_key_exists($column, $codes[$target])) {
                        $codes[$target][$column] = $code;
                    }
                }
                $readings[$target] = self::withReadings($readings[$target], $values);
            }
            [$times, $readings] = self::withoutCopies($times, $readings);
            $order = array_keys($times);
            usort($order, fn(int $a, int $b): int => [self::paddedTime($times[$a]), $a] <=> [self::paddedTime($times[$b]), $b]);
            $groupTimes = $times;
            $groupReadings = $readings;
            $times = [];
            $readings = [];
            $lastTime = null;
            foreach ($order as $g) {
                $last = count($times) - 1;
                $read = $last >= 0 ? array_filter($readings[$last], fn($v): bool => $v !== null) : [];
                $joins = $last >= 0 && $lastTime !== null
                    && self::sameVisitTime($groupTimes[$g], $lastTime)
                    && array_intersect_key(array_filter($groupReadings[$g], fn($v): bool => $v !== null), $read) === [];
                if (!$joins) {
                    $times[] = $groupTimes[$g];
                    $readings[] = [];
                    $last = count($times) - 1;
                }
                $readings[$last] = self::withReadings($readings[$last], $groupReadings[$g]);
                $lastTime = $groupTimes[$g];
            }
            $extension = is_string($id['extension'] ?? null) && $id['extension'] !== '' ? $id['extension'] : null;
            $saved = 0;
            $savedAtTime = [];
            // Ids already given in this document: OpenEMR's own export gives every Vitals form of an encounter
            // the encounter's id, and two records with one id would be saved as one.
            $templateData = is_array($this->templateData) ? $this->templateData : [];
            $fields = is_array($templateData['field_name_value_array'] ?? null) ? $templateData['field_name_value_array'] : [];
            // external_id is compared as the database compares it (utf8mb4_general_ci: case and trailing
            // spaces ignored).
            $used = array_map(self::idKey(...), array_column(is_array($fields['vital_sign'] ?? null) ? $fields['vital_sign'] : [], 'extension'));
            foreach ($times as $k => $time) {
                $values = $readings[$k];
                // A record with nothing the Vitals form records isn't saved as an empty form.
                if (array_filter($values, fn($v): bool => $v !== null) === []) {
                    continue;
                }
                // The organizer's id finds an entry imported before (external_id), so importing the document again
                // updates it. The first record saved keeps the id when it fits external_id's 20 characters (a
                // longer one would be cut on saving and never match); every other gets one made from the id, its
                // time and, for a second record at one time, its place there: the same on every import.
                $atTime = $savedAtTime[$time] = ($savedAtTime[$time] ?? -1) + 1;
                $external = null;
                if ($extension !== null) {
                    $external = $saved === 0 && strlen($extension) <= 20
                        ? $extension
                        : substr(hash('sha256', $extension . '|' . $time . ($atTime > 0 ? '|' . $atTime : '')), 0, 20);
                    for ($taken = 1; in_array(self::idKey($external), $used, true); $taken++) {
                        $external = substr(hash('sha256', $extension . '|' . $time . '|' . $atTime . '|taken ' . $taken), 0, 20);
                    }
                    $used[] = self::idKey($external);
                }
                $record = ['extension' => $external, 'root' => $id['root'] ?? null, 'date' => $time] + $values;
                $i = 1 + count($this->templateData['field_name_value_array']['vital_sign'] ?? []);
                $this->templateData['field_name_value_array']['vital_sign'][$i] = $record;
                $this->templateData['entry_identification_array']['vital_sign'][$i] = $i;
                $saved++;
            }
        }
    }

    /**
     * The Vitals form columns a component reads, with their values: a blood pressure's two, or one measure's;
     * none for a measure the form doesn't record.
     *
     * @param array<string, string> $vitalsArray LOINC code => form_vitals column
     * @return array<string, mixed>
     */
    private function componentValues(mixed $component, array $vitalsArray): array
    {
        $observation = is_array($component) && is_array($component['observation'] ?? null) ? $component['observation'] : [];
        $code = is_array($observation['code'] ?? null) ? ($observation['code']['code'] ?? null) : null;
        if (is_array($observation['entryRelationship'] ?? null)) {
            // A blood pressure's two readings come as entry relationships: each read by its code (8480-6
            // systolic, 8462-4 diastolic), and one without either code by its position (first systolic, second
            // diastolic), as before. An observation the form records by its own code (a weight with a comment)
            // isn't a blood pressure unless a relationship carries one of those codes.
            $relationships = $observation['entryRelationship'];
            $relationships = array_key_exists('observation', $relationships) || array_key_exists('act', $relationships)
                ? [$relationships]
                : array_values($relationships);
            $values = [];
            $readAt = [];
            foreach ($relationships as $i => $relationship) {
                $related = is_array($relationship) && is_array($relationship['observation'] ?? null) ? $relationship['observation'] : [];
                $relatedCode = is_array($related['code'] ?? null) ? ($related['code']['code'] ?? null) : null;
                $column = is_string($relatedCode) ? (['8480-6' => 'bps', '8462-4' => 'bpd'][$relatedCode] ?? null) : null;
                if ($column !== null && !array_key_exists($column, $values)) {
                    $values[$column] = self::relatedValue($relationship);
                    $readAt[] = $i;
                }
            }
            $ownMeasure = is_string($code) && array_key_exists($code, $vitalsArray);
            // The observation's own reading too, when the form records it (a systolic with its diastolic nested).
            if ($values !== [] && $ownMeasure && !array_key_exists($vitalsArray[$code], $values)) {
                $values[$vitalsArray[$code]] = $this->vitalValue($vitalsArray[$code], $observation['value'] ?? null);
            }
            // By position only for two readings or more: one observation nested under a code the form doesn't
            // record (a flow rate under an oxygen concentration) is no blood pressure.
            $observations = count(array_filter($relationships, fn($relationship): bool => is_array($relationship) && is_array($relationship['observation'] ?? null)));
            if ($values !== [] || (!$ownMeasure && $observations >= 2)) {
                // A reading without either code fills the column the codes left, from the first relationship not
                // read yet, in order: systolic, then diastolic.
                foreach (['bps', 'bpd'] as $column) {
                    if (array_key_exists($column, $values)) {
                        continue;
                    }
                    foreach (array_keys($relationships) as $position) {
                        $isObservation = is_array($relationships[$position]) && is_array($relationships[$position]['observation'] ?? null);
                        if ($isObservation && !in_array($position, $readAt, true)) {
                            $values[$column] = self::relatedValue($relationships[$position]);
                            $readAt[] = $position;
                            break;
                        }
                    }
                }
                if ($values !== []) {
                    return $values;
                }
            }
        }
        if (!is_string($code) || !array_key_exists($code, $vitalsArray)) {
            return [];
        }
        return [$vitalsArray[$code] => $this->vitalValue($vitalsArray[$code], $observation['value'] ?? null)];
    }

    /**
     * The group a reading joins at its time (see fetchVitalSignData()), or null when it starts one.
     *
     * @param list<string>                    $times    each group's time
     * @param array<int, array<string, mixed>> $readings each group's values, by column
     * @param array<int, array<string, mixed>> $codes    the code each group's values were read under, by column
     * @param array<string, mixed>            $values   the reading's values, by column
     */
    private static function groupFor(array $times, array $readings, array $codes, string $time, array $values, ?string $code): ?int
    {
        $present = array_filter($values, fn($v): bool => $v !== null);
        $atTime = array_keys(array_filter($times, fn(string $groupTime): bool => $groupTime === $time));
        // A measure with two codes of its own (oxygen saturation, weight, head circumference) sent under both is
        // one reading; a blood pressure sent twice folds in withoutCopies().
        $measure = count($present) === 1 ? array_key_first($present) : null;
        // Every one of its values held, not blank, and the same.
        $holdsSame = function (int $k) use ($present, $readings): bool {
            foreach ($present as $column => $value) {
                $held = $readings[$k][$column] ?? null;
                if ($held === null || !self::sameReading($value, $held)) {
                    return false;
                }
            }
            return $present !== [];
        };
        if (is_string($measure) && in_array($measure, ['oxygen_saturation', 'weight', 'head_circ'], true)) {
            foreach ($atTime as $k) {
                if ($holdsSame($k) && ($codes[$k][$measure] ?? null) !== $code) {
                    return $k;
                }
            }
        }
        foreach ($atTime as $k) {
            if (array_intersect_key($present, $readings[$k]) === []) {
                return $k;
            }
        }
        return null;
    }

    /**
     * The groups with each one whose every value an earlier group at its time already holds (a reading sent
     * twice) folded into that group.
     *
     * @param list<string>                    $times
     * @param array<int, array<string, mixed>> $readings
     * @return array{list<string>, list<array<string, mixed>>}
     */
    private static function withoutCopies(array $times, array $readings): array
    {
        $keptTimes = [];
        $keptReadings = [];
        foreach ($times as $k => $time) {
            $present = array_filter($readings[$k] ?? [], fn($v): bool => $v !== null);
            $into = null;
            foreach ($keptTimes as $j => $keptTime) {
                if ($keptTime !== $time) {
                    continue;
                }
                $holds = true;
                foreach ($present as $column => $value) {
                    $held = $keptReadings[$j][$column] ?? null;
                    $holds = $holds && $held !== null && self::sameReading($value, $held);
                }
                if ($holds) {
                    $into = $j;
                    break;
                }
            }
            if ($into === null) {
                $keptTimes[] = $time;
                $keptReadings[] = $readings[$k] ?? [];
            } else {
                $keptReadings[$into] = self::withReadings($keptReadings[$into], $readings[$k] ?? []);
            }
        }
        return [$keptTimes, $keptReadings];
    }

    /**
     * Whether two readings' times are within one visit: one the other at less precision (a day, or an hour,
     * given alone), or both with an hour and an hour apart at most.
     */
    private static function sameVisitTime(string $a, string $b): bool
    {
        $digitsA = preg_match('/^\d+/', $a, $m) === 1 ? $m[0] : '';
        $digitsB = preg_match('/^\d+/', $b, $m) === 1 ? $m[0] : '';
        if ($digitsA !== '' && $digitsB !== '' && (str_starts_with($digitsA, $digitsB) || str_starts_with($digitsB, $digitsA))) {
            return true;
        }
        // The hour applies to two times that both carry an hour; a day-only reading could be from any hour.
        return strlen($digitsA) >= 10 && strlen($digitsB) >= 10 && abs(self::instant($a) - self::instant($b)) <= self::VISIT_GAP_SECONDS;
    }

    /**
     * An HL7 time's digits before any fraction or zone offset (202603011600-0500), padded to fourteen, for
     * ordering times of different precision.
     */
    private static function paddedTime(string $time): string
    {
        return str_pad(preg_match('/^\d{1,14}/', $time, $digits) === 1 ? $digits[0] : '', 14, '0');
    }

    /** An HL7 time as seconds, its zone offset left out, for the gap between two readings. */
    private static function instant(string $time): int
    {
        $parsed = \DateTimeImmutable::createFromFormat('!YmdHis', self::paddedTime($time), new \DateTimeZone('UTC'));
        return $parsed === false ? 0 : $parsed->getTimestamp();
    }

    /** The code a component's observation is read under. */
    private static function componentCode(mixed $component): ?string
    {
        $observation = is_array($component) && is_array($component['observation'] ?? null) ? $component['observation'] : [];
        $code = is_array($observation['code'] ?? null) ? ($observation['code']['code'] ?? null) : null;
        return is_string($code) ? $code : null;
    }

    /**
     * A record's values with more readings added. A measure sent twice (2710-2 and 59408-5), or a reading left
     * out for its unit, doesn't replace one already read.
     *
     * @param array<string, mixed> $held
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private static function withReadings(array $held, array $values): array
    {
        foreach ($values as $column => $value) {
            if ($value !== null || !array_key_exists($column, $held)) {
                $held[$column] = $value;
            }
        }
        return $held;
    }

    private static function idKey(mixed $id): string
    {
        return is_string($id) ? strtolower(rtrim($id)) : '';
    }

    private static function sameReading(mixed $a, mixed $b): bool
    {
        if (is_numeric($a) && is_numeric($b)) {
            return (float) $a === (float) $b;
        }
        return $a === $b;
    }

    /**
     * The value of an entry relationship's observation: a blood pressure's systolic or diastolic reading; null
     * for a blank one.
     */
    private static function relatedValue(mixed $relationship): mixed
    {
        $observation = is_array($relationship) ? ($relationship['observation'] ?? null) : null;
        $value = is_array($observation) ? ($observation['value'] ?? null) : null;
        $reading = is_array($value) ? ($value['value'] ?? null) : null;
        return is_string($reading) && trim($reading) === '' ? null : $reading;
    }

    /**
     * A component's time, as the reader leaves it once an interval's start stands in for a missing value.
     */
    private static function componentTime(mixed $component): ?string
    {
        $observation = is_array($component) ? ($component['observation'] ?? null) : null;
        $time = is_array($observation) && is_array($observation['effectiveTime'] ?? null) ? ($observation['effectiveTime']['value'] ?? null) : null;
        return is_string($time) && $time !== '' ? $time : null;
    }

    /**
     * Each component whose time is the start of an interval (effectiveTime/low), which C-CDA
     * allows in place of a value, given that start as its time's value, which is what the
     * import reads.
     *
     * @param list<mixed> $components
     * @return list<mixed>
     */
    private static function withIntervalStartTimes(array $components): array
    {
        foreach ($components as $k => $component) {
            if (!is_array($component) || !is_array($component['observation'] ?? null)) {
                continue;
            }
            $observation = $component['observation'];
            $time = $observation['effectiveTime'] ?? null;
            if (!is_array($time) || ($time['value'] ?? '') !== '' || !is_array($time['low'] ?? null)) {
                continue;
            }
            $start = $time['low']['value'] ?? null;
            if (!is_string($start) || $start === '') {
                continue;
            }
            $time['value'] = $start;
            $observation['effectiveTime'] = $time;
            $component['observation'] = $observation;
            $components[$k] = $component;
        }
        return $components;
    }

    /**
     * A vital signs organizer's components as a list. The XML reader returns a single
     * component as that component rather than as a list of one.
     *
     * @return list<mixed>
     */
    private static function organizerComponents(mixed $entry): array
    {
        $organizer = is_array($entry) ? ($entry['organizer'] ?? null) : null;
        $components = is_array($organizer) ? ($organizer['component'] ?? null) : null;
        if (!is_array($components)) {
            return [];
        }
        return array_key_exists('observation', $components) ? [$components] : array_values($components);
    }

    public function fetchPhysicalExamPerformedData($entry)
    {
        // create an observation for this exam.
        $this->fetchObservationPerformedData($entry);
        // and a vital in vital forms, dated by the start of the exam's period when it has no single time.
        $entry = self::withIntervalStartTimes([$entry])[0] ?? $entry;
        if (
            (!empty($entry['observation']['effectiveTime']['value']) && !empty($entry['observation']['value']['value']))
            || (!empty($entry['observation']['entryRelationship']['observation']['value']['code'] ?? null) && ($entry['observation']['entryRelationship']['typeCode'] ?? null) === 'RSON')
        ) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['vital_sign'])) {
                $cnt = count($this->templateData['field_name_value_array']['vital_sign'] ?? []);
                $v_date = $entry['observation']['effectiveTime']['value'] ?? null;
                for ($c = 1; $c <= $cnt; $c++) {
                    if ($this->templateData['field_name_value_array']['vital_sign'][$c]['date'] == $v_date) {
                        $i = 0;
                        $cnt = $c;
                        break;
                    }
                }
                $i += $cnt;
            }
            $this->templateData['field_name_value_array']['vital_sign'][$i]['extension'] = $entry['organizer']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['vital_sign'][$i]['root'] = $entry['organizer']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['vital_sign'][$i]['date'] = $entry['observation']['effectiveTime']['value'] ?? null;
            $vitals_array = [
                '8310-5' => 'temperature',
                '8462-4' => 'bpd',
                '8480-6' => 'bps',
                '8287-5' => 'head_circ',
                '9843-4' => 'head_circ', // Head occipital-frontal circumference, the FHIR and US Core code
                '8867-4' => 'pulse',
                '8302-2' => 'height',
                '2710-2' => 'oxygen_saturation', // deprecated code
                '59408-5' => 'oxygen_saturation',
                '9279-1' => 'respiration',
                '3141-9' => 'weight',
                '29463-7' => 'weight', // with clothes
                '39156-5' => 'BMI'
            ];
            $is_negated = !empty($entry['observation']['negationInd'] ?? false);
            $code = $entry['observation']['code']['code'] ?? null;
            if ($code !== null && array_key_exists($code, $vitals_array)) {
                $vital = $this->vitalValue($vitals_array[$code], $entry['observation']['value'] ?? null);
                if ($vital !== null || !self::hasVital($this->templateData, $i, $vitals_array[$code])) {
                    $this->templateData['field_name_value_array']['vital_sign'][$i][$vitals_array[$code]] = $vital;
                }
                $this->templateData['field_name_value_array']['vital_sign'][$i]['vital_column'] = $vitals_array[$code];
            } else {
                // log missed exam
                $this->logger->warning('Missed Physical Exam code (likely vital)', ['code' => $code]);
            }

            if (!empty($entry['observation']['entryRelationship']['observation']['value']['code'] ?? null)) {
                // @todo inter to this moodcode RSON in full template!
                $ob_code = $entry['observation']['entryRelationship']['observation']['value']['code'];
                $ob_system = $entry['observation']['entryRelationship']['observation']['value']['codeSystemName'] ?: $entry['observation']['entryRelationship']['observation']['value']['codeSystem'] ?? '';
                $ob_code_text = $entry['observation']['entryRelationship']['observation']['value']['displayName'] ?? '';
                $reason_code = $this->codeService->resolveCode($ob_code, $ob_system, $ob_code_text);
                $reason_status = $entry['observation']['entryRelationship']['observation']['statusCode']['code'] ?? '';
            }

            $this->templateData['field_name_value_array']['vital_sign'][$i]['reason_status'] = $is_negated ? 'negated' : ($reason_status ?? '');
            $this->templateData['field_name_value_array']['vital_sign'][$i]['reason_code'] = $reason_code['formatted_code'] ?? '';
            $this->templateData['field_name_value_array']['vital_sign'][$i]['reason_code_text'] = $reason_code['code_text'] ?? '';

            $this->templateData['entry_identification_array']['vital_sign'][$i] = $i;
        }
    }

    /**
     * Whether a vital sign record already holds a reading for a column. A reading left out (null)
     * doesn't replace one: an organizer, or QRDA exams on one date, can carry a measure twice.
     */
    private static function hasVital(mixed $templateData, int $i, string $column): bool
    {
        if (!is_array($templateData)) {
            return false;
        }
        $fields = $templateData['field_name_value_array'] ?? null;
        if (!is_array($fields)) {
            return false;
        }
        $records = $fields['vital_sign'] ?? null;
        if (!is_array($records)) {
            return false;
        }
        $record = $records[$i] ?? null;
        return is_array($record) && ($record[$column] ?? null) !== null;
    }

    /**
     * A vital's value in the unit its form_vitals column stores, read with the unit it was
     * sent in. Sent in kilograms, centimetres or Celsius, it was saved as that number of
     * pounds, inches or degrees Fahrenheit. A value with no unit is kept as it was, as before;
     * one in a unit that doesn't convert, or that isn't a number, is left out, not saved as if
     * it were in the column's unit.
     *
     * @param mixed $value the observation's value element (value and unit attributes)
     */
    private function vitalValue(string $column, mixed $value): float|string|null
    {
        $number = is_array($value) ? ($value['value'] ?? null) : null;
        $unit = is_array($value) && is_string($value['unit'] ?? null) ? trim($value['unit']) : '';
        $storageUnit = self::VITAL_STORAGE_UNITS[$column] ?? null;
        if ($storageUnit === null || $unit === '') {
            // A blank value is no reading, so it neither replaces one read nor makes a record of zeros.
            return is_string($number) && trim($number) !== '' ? $number : null;
        }
        if (!is_numeric($number)) {
            // MySQL would keep the digits it can read ("70,3" kg as 70) in the column's unit.
            if ($number !== null && $number !== '') {
                $this->logger->warning('Vital sign left out: its value is not a number', ['column' => $column, 'unit' => $unit]);
            }
            return null;
        }
        $converted = VitalsStorageUnits::convert((float)$number, $unit, $storageUnit);
        if ($converted === null) {
            $this->logger->warning('Vital sign left out: its unit does not convert to the Vitals form\'s', ['column' => $column, 'unit' => $unit]);
        }
        return $converted;
    }

    public function socialHistory($component)
    {
        $component['section']['text'] = '';
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchSocialHistoryData($value);
            }
        } else {
            $this->fetchSocialHistoryData($component['section']['entry'] ?? null);
        }
    }

    public function fetchSocialHistoryData($social_history_data)
    {
        $entry = CdaSocialHistoryEntry::read($social_history_data);
        if ($entry === null) {
            return;
        }
        $field = $entry['field'];
        $rows = $this->templateData['field_name_value_array']['social_history'] ?? [];
        $rows = is_array($rows) ? $rows : [];
        // One entry per document. The patient's history keeps one current value per field, and every version an
        // import writes is dated when it's written, so older statuses would only be versions of the same moment:
        // the field keeps its newest status, by the document's date; undated ones give way to dated ones.
        $row = $rows[0] ?? [];
        $row = is_array($row) ? $row : [];
        if (strcmp(self::recordInstant($entry['record']), self::recordInstant($row[$field] ?? null)) >= 0) {
            $row[$field] = $entry['record'];
        }
        $rows = [0 => $row];

        // Each social history entry is identified by its own index, as every section's are.
        $this->templateData['field_name_value_array']['social_history'] = $rows;
        $this->templateData['entry_identification_array']['social_history'] = array_combine(array_keys($rows), array_keys($rows));
    }

    /**
     * A social history record's date as a UTC instant that sorts as text (YmdHis), or '' when it has none or it
     * doesn't parse. C-CDA writes YYYYMMDD[HHMM[SS[.S]]] with an optional +/-ZZZZ offset, so 20240121 and
     * 202401201900-0800 can't be compared as written. A missing time is the start of the day. A missing offset
     * means the sender's local time, which the document doesn't name, so it's read in OpenEMR's own time zone, as
     * the rest of the import reads dates. An offset beyond +/-14:59 and a date PHP would roll over (20230229 to
     * March 1) don't parse.
     */
    private static function recordInstant(mixed $record): string
    {
        $date = is_array($record) ? ($record['begdate'] ?? null) : null;
        if (!is_string($date) || preg_match('/^(\d{4})(\d{2})?(\d{2})?(\d{2})?(\d{2})?(\d{2})?(?:\.\d+)?([+-]\d{4})?$/', $date, $m) !== 1) {
            return '';
        }
        $part = static fn(int $i, string $default): string => ($m[$i] ?? '') !== '' ? $m[$i] : $default;
        $text = $part(1, '') . '-' . $part(2, '01') . '-' . $part(3, '01') . ' ' . $part(4, '00') . ':' . $part(5, '00') . ':' . $part(6, '00');
        $offset = $part(7, '');
        if ($offset !== '' && ((int) substr($offset, 1, 2) > 14 || (int) substr($offset, 3, 2) > 59)) {
            return '';
        }
        $zone = new \DateTimeZone($offset !== '' ? $offset : date_default_timezone_get());
        $instant = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $text, $zone);
        $problems = \DateTimeImmutable::getLastErrors();
        if ($instant === false || ($problems !== false && ($problems['warning_count'] > 0 || $problems['error_count'] > 0))) {
            return '';
        }
        return $instant->setTimezone(new \DateTimeZone('UTC'))->format('YmdHis');
    }

    public function encounter($component)
    {
        $component['section']['text'] = '';
        if (($component['section']['entry'][0] ?? '')) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchEncounterPerformed($value);
            }
        } else {
            $this->fetchEncounterPerformed($component['section']['entry']);
        }

        unset($component);
        return;
    }

    public function carePlan($component)
    {
        if ($this->currentOid != '2.16.840.1.113883.10.20.22.2.58' && $this->currentOid != "2.16.840.1.113883.10.20.22.2.10") {
            $component['section']['text'] = null;
        }
        if (!empty($component['section']['entry'][0])) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchCarePlanData($value, $component['section']['text']);
            }
        } elseif (empty($component['section']['entry']) && !empty($component['section']['text'])) {
            $this->fetchCarePlanNote($component['section']);
        } else {
            $this->fetchCarePlanData($component['section']['entry'] ?? null, $component['section']['text']);
        }
    }

    public function fetchCarePlanNote($section): void
    {
        $plan_type = 'plan_of_care';
        // Care Plan Note
        if ($section['code']['code'] == '18776-5') {
            $parser = new CdaTextParser($this->conditionedXmlContent);
            $note = $parser->parseSectionByCode("18776-5");
            if (empty($note)) {
                return;
            }
            $note_text = $parser->generateConsolidatedTextNote($note);
        } else {
            return;
        }

        $i = 1;
        if (!empty($this->templateData['field_name_value_array']['care_plan_notes'])) {
            $i += count($this->templateData['field_name_value_array']['care_plan_notes']);
        }

        $code = $this->codeService->resolveCode(
            $section['code']['code'] ?? '',
            $section['code']['codeSystemName'] ?? null,
            $section['code']['displayName'] ?? ''
        );
        $this->templateData['field_name_value_array']['care_plan'][$i]['plan_type'] = $plan_type;
        $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = date("Y-m-d");
        $this->templateData['field_name_value_array']['care_plan'][$i]['code'] = $code['formatted_code'];
        $this->templateData['field_name_value_array']['care_plan'][$i]['code_text'] = $code['code_text'];
        $this->templateData['field_name_value_array']['care_plan'][$i]['description'] = $note_text;

        $this->templateData['entry_identification_array']['care_plan'][$i] = $i;
    }

    public function fetchCarePlanData($entry, $section_text = '')
    {
        $plan_type = 'plan_of_care';
        if ($this->currentOid == '2.16.840.1.113883.10.20.24.3.31') {
            $plan_type = 'intervention';
        } elseif ($this->currentOid == '2.16.840.1.113883.10.20.24.3.37') {
            $plan_type = 'test_or_order';
        } elseif ($this->currentOid == '2.16.840.1.113883.10.20.24.3.143' || $this->currentOid == '2.16.840.1.113883.10.20.24.3.47') {
            $plan_type = 'planned_medication_activity';
        } elseif ($this->currentOid == '2.16.840.1.113883.10.20.24.3.130') {
            $plan_type = 'supply_order';
            if (($entry["act"]["entryRelationship"]["supply"]["templateId"][1]["root"] ?? null) == '2.16.840.1.113883.10.20.24.3.9') {
                $plan_type = 'device_order';
            }
        } elseif ($this->currentOid == '2.16.840.1.113883.10.20.22.2.60') {
            $plan_type = 'goal';
        } elseif ($this->currentOid == '2.16.840.1.113883.10.20.22.2.58') {
            $plan_type = 'health_concern';
        }

        $i = 1;

        if (
            (!empty($entry['act']['code']['code']) && $plan_type == 'device_order')
            || (($entry['act']['negationInd'] ?? 'false') == 'true' && $plan_type == 'device_order')
        ) {
            if (!empty($this->templateData['field_name_value_array']['care_plan'])) {
                $i += count($this->templateData['field_name_value_array']['care_plan']);
            }

            $device_code = $entry["act"]["entryRelationship"]["supply"]["participant"]["participantRole"]["playingDevice"]["code"]["code"];
            $device_system = $entry["act"]["entryRelationship"]["supply"]["participant"]["participantRole"]["playingDevice"]["code"]["codeSystem"];
            $device_name = $entry["act"]["entryRelationship"]["supply"]["participant"]["participantRole"]["playingDevice"]["code"]["codeSystemName"];

            $code = $this->codeService->resolveCode(
                $device_code,
                $device_name ?: $device_system ?? null,
                ''
            );

            $this->templateData['field_name_value_array']['care_plan'][$i]['plan_type'] = $plan_type;
            $this->templateData['field_name_value_array']['care_plan'][$i]['extension'] = $entry['act']['templateId']['extension'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['root'] = $entry['act']['templateId']['root'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['code_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['description'] = $entry["act"]["entryRelationship"]["supply"]['text'] ?? $code['code_text'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = $entry['act']['effectiveTime']['center']['value'] ?? $entry["act"]["entryRelationship"]["supply"]['author']['time']['value'] ?? null;

            // reason
            $reason_code = $entry["act"]["entryRelationship"]["supply"]["entryRelationship"]["observation"]["value"]["code"] ?? null;
            if ($reason_code) {
                $reason_system = $entry["act"]["entryRelationship"]["supply"]["entryRelationship"]["observation"]["value"]["codeSystem"];
                $reason_name = $entry["act"]["entryRelationship"]["supply"]["entryRelationship"]["observation"]["value"]["codeSystemName"];
                $code = $this->codeService->resolveCode(
                    $reason_code,
                    $reason_name ?: $reason_system ?? '',
                    ''
                );
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code_text'] = $code['code_text'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_description'] = $code['code_text'] ?? $entry['act']['text'];
                $date_low = $entry["act"]["entryRelationship"]["supply"]["entryRelationship"]["observation"]['effectiveTime']['low']['value'] ?? null;
                $date_high = $entry["act"]["entryRelationship"]["supply"]["entryRelationship"]["observation"]['effectiveTime']['high']['value'] ?? null;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_low'] = $date_low;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_high'] = $date_high;
            }
            $this->templateData['field_name_value_array']['care_plan'][$i]['reason_status'] = (($entry['act']['negationInd'] ?? 'false') == 'true') ? 'negated' : null;
            $this->templateData['entry_identification_array']['care_plan'][$i] = $i;
        } elseif (!empty($entry['act']['code']['code']) || ($entry['act']['negationInd'] ?? 'false') == 'true') {
            if (!empty($this->templateData['field_name_value_array']['care_plan'])) {
                $i += count($this->templateData['field_name_value_array']['care_plan']);
            }

            $code = $this->codeService->resolveCode(
                $entry['act']['code']['code'] ?? '',
                ($entry['act']['code']['codeSystemName'] ?? null) ?: $entry['act']['code']['codeSystem'] ?? null,
                $entry['act']['code']['displayName'] ?? $entry['act']['text']
            );
            if (!empty($entry["act"]["code"]["nullFlavor"]) && !empty($entry['act']['code']["valueSet"])) {
                $code['code'] = $entry["act"]["code"]["valueSet"] ?? null;
                $code['formatted_code'] = 'OID:' . $entry["act"]["code"]["valueSet"] ?? null;
                $code['code_text'] = $entry['act']['text'] ?? '';
            }
            $this->templateData['field_name_value_array']['care_plan'][$i]['plan_type'] = $plan_type;
            $this->templateData['field_name_value_array']['care_plan'][$i]['extension'] = $entry['act']['templateId']['extension'] ?? '';
            $this->templateData['field_name_value_array']['care_plan'][$i]['root'] = $entry['act']['templateId']['root'] ?? '';
            $this->templateData['field_name_value_array']['care_plan'][$i]['code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['code_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['description'] = $entry['act']['text'] ?? $code['code_text'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = $entry['act']['effectiveTime']['center']['value'] ?? $entry['act']['author']['time']['value'] ?? null;

            // negate
            if ($entry['act']['entryRelationship']['observation']['value']['code']) {
                $code = $this->codeService->resolveCode(
                    $entry['act']['entryRelationship']['observation']['value']['code'],
                    $entry['act']['entryRelationship']['observation']['value']['codeSystemName'] ?: $entry['act']['entryRelationship']['observation']['value']['codeSystem'] ?? '',
                    $entry['act']['entryRelationship']['observation']['value']['displayName'] ?? ''
                );
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code_text'] = $code['code_text'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_description'] = $code['code_text'] ?? $entry['act']['text'];
                $date_low = $entry['act']['entryRelationship']['observation']['effectiveTime']['low']['value'] ?? null;
                $date_high = $entry['act']['entryRelationship']['observation']['effectiveTime']['high']['value'] ?? null;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_low'] = $date_low;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_high'] = $date_high;
            }
            $this->templateData['field_name_value_array']['care_plan'][$i]['reason_status'] = (($entry['act']['negationInd'] ?? 'false') == 'true') ? 'negated' : null;
            $this->templateData['entry_identification_array']['care_plan'][$i] = $i;
        } elseif (!empty($entry['observation']['code']['code']) || ($entry['observation']['negationInd'] ?? 'false') == 'true') { // it's an observation template
            if (!empty($this->templateData['field_name_value_array']['care_plan'])) {
                $i += count($this->templateData['field_name_value_array']['care_plan']);
            }

            $code = $this->codeService->resolveCode(
                $entry['observation']['code']['code'] ?? null,
                $entry['observation']['code']['codeSystemName'] ?? $value['observation']['code']['codeSystem'] ?? '',
                $entry['observation']['code']['displayName'] ?? ''
            );
            if (!empty($entry['observation']['code']["nullFlavor"]) && !empty($entry['observation']['code']["valueSet"])) {
                $code['code'] = $entry['observation']['code']["valueSet"] ?? null;
                $code['formatted_code'] = 'OID:' . $entry['observation']['code']["valueSet"] ?? null;
                $code['code_text'] = $entry['observation']['text'] ?? '';
            }
            $this->templateData['field_name_value_array']['care_plan'][$i]['plan_type'] = $plan_type;
            $this->templateData['field_name_value_array']['care_plan'][$i]['extension'] = $entry['observation']['id']['extension'] ?? null;
            $this->templateData['field_name_value_array']['care_plan'][$i]['root'] = $entry['observation']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['care_plan'][$i]['code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['code_text'] = $code['code_text'];

            $text = $section_text ?: ($entry['observation']['text'] ?? null);
            if (empty($text)) {
                if ($entry['observation']['value']['type'] == 'ST') {
                    $text = $entry['observation']['value']['_'];
                } elseif ($entry['observation']['value']['type'] == 'CO') {
                    $text = $entry['observation']['value']['displayName'];
                }
            }
            $this->templateData['field_name_value_array']['care_plan'][$i]['description'] = $text ?: ($code['code_text'] ?? null);
            // TODO unsure why the author was used for plan date just be aware
            //$this->templateData['field_name_value_array']['care_plan'][$i]['date'] = $entry['observation']['author']['time']['value'] ?? null;
            $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = $entry['observation']['effectiveTime']['value'] ?? $entry['observation']['author']['time']['value'] ?? null;

            // check for a reason code if observation.
            if ($entry['observation']['entryRelationship']['observation']['value']['code']) {
                $code = $this->codeService->resolveCode(
                    $entry['observation']['entryRelationship']['observation']['value']['code'],
                    $entry['observation']['entryRelationship']['observation']['value']['codeSystemName'] ?: $entry['observation']['entryRelationship']['observation']['value']['codeSystem'] ?? '',
                    $entry['observation']['entryRelationship']['observation']['value']['displayName']
                );
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code_text'] = $code['code_text'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_description'] = $code['code_text'] ?? $entry['observation']['text'];
                $date_low = $entry['observation']['entryRelationship']['observation']['effectiveTime']['low']['value'] ?? null;
                $date_high = $entry['observation']['entryRelationship']['observation']['effectiveTime']['high']['value'] ?? null;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_low'] = $date_low;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_high'] = $date_high;
            }

            $this->templateData['field_name_value_array']['care_plan'][$i]['reason_status'] = (($entry['observation']['negationInd'] ?? 'false') == 'true') ? 'negated' : null;
            $this->templateData['entry_identification_array']['care_plan'][$i] = $i;
        } elseif (
            !empty($entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'])
            || ($entry['substanceAdministration']['negationInd'] ?? 'false') == 'true'
        ) {
            if (!empty($this->templateData['field_name_value_array']['care_plan'])) {
                $i += count($this->templateData['field_name_value_array']['care_plan']);
            }

            //$plan_type = 'substance_medication_order';
            $code = $this->codeService->resolveCode(
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'] ?? '',
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['codeSystemName'] ?? ($entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['codeSystem'] ?? ''),
                $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['displayName'] ?? ''
            );
            if (!empty($entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']["nullFlavor"])) {
                $code['code'] = $entry['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']["valueSet"] ?? null;
                $code['formatted_code'] = 'OID:' . $code['code'];
                $code['code_text'] = $entry['substanceAdministration']['text'] ?? '';
            }

            $this->templateData['field_name_value_array']['care_plan'][$i]['plan_type'] = $plan_type;
            $this->templateData['field_name_value_array']['care_plan'][$i]['extension'] = $entry['substanceAdministration']['id']['extension'] ?? null;
            ;
            $this->templateData['field_name_value_array']['care_plan'][$i]['root'] = $entry['substanceAdministration']['id']['root'] ?? null;
            $this->templateData['field_name_value_array']['care_plan'][$i]['code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['code_text'] = $code['code_text'];
            $this->templateData['field_name_value_array']['care_plan'][$i]['description'] = $entry['substanceAdministration']['text'] ?? $code['code_text'];

            $this->templateData['field_name_value_array']['care_plan'][$i]['end_date'] = null;
            if (!empty($entry['substanceAdministration']['effectiveTime']['low']['value'])) {
                $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = $entry['substanceAdministration']['effectiveTime']['low']['value'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['end_date'] = $entry['substanceAdministration']['effectiveTime']['high']['value'] ?? null;
            } elseif (!empty($entry['substanceAdministration']['effectiveTime'][0]['low']['value'])) {
                $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = $entry['substanceAdministration']['effectiveTime'][0]['low']['value'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['end_date'] = $entry['substanceAdministration']['effectiveTime'][0]['high']['value'] ?? null;
            } elseif (!empty($entry['substanceAdministration']['effectiveTime']['value'])) {
                $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = $entry['substanceAdministration']['effectiveTime']['value'];
            } else {
                $this->templateData['field_name_value_array']['care_plan'][$i]['date'] = date('Y-m-d');
            }

            if ($entry['substanceAdministration']['entryRelationship']['observation']['value']['code']) {
                $code = $this->codeService->resolveCode(
                    $entry['substanceAdministration']['entryRelationship']['observation']['value']['code'],
                    $entry['substanceAdministration']['entryRelationship']['observation']['value']['codeSystemName'] ?: $entry['substanceAdministration']['entryRelationship']['observation']['value']['codeSystem'] ?? '',
                    $entry['substanceAdministration']['entryRelationship']['observation']['value']['displayName'] ?? ''
                );
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code'] = $code['formatted_code'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_code_text'] = $code['code_text'];
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_description'] = $code['code_text'] ?? $entry['observation']['text'];
                $date_low = $entry['substanceAdministration']['entryRelationship']['observation']['effectiveTime']['low']['value'] ?? null;
                $date_high = $entry['substanceAdministration']['entryRelationship']['observation']['effectiveTime']['high']['value'] ?? null;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_low'] = $date_low;
                $this->templateData['field_name_value_array']['care_plan'][$i]['reason_date_high'] = $date_high;
            }

            $this->templateData['field_name_value_array']['care_plan'][$i]['reason_status'] = (($entry['substanceAdministration']['negationInd'] ?? 'false') == 'true') ? 'negated' : null;
            $this->templateData['entry_identification_array']['care_plan'][$i] = $i;
        }
    }

    public function clinicalNotes($component)
    {
        // section level parse. All entries will belong to the same encounter
        $type_code = $component['section']["code"]["code"];
        $this->fetchClinicalNoteData($component, $type_code);
    }

    public function fetchClinicalNoteData($entry, $note_type_code): void
    {
        $parser = new ClinicalNoteParser();
        $progressNotes = $parser->parseClinicalNotesByCode($this->conditionedXmlContent, $note_type_code);

        $i = 1;
        if (!empty($this->templateData['field_name_value_array']['clinical_notes'])) {
            $i += count($this->templateData['field_name_value_array']['clinical_notes']);
        }

        if (isset($progressNotes['clinical_notes']) && is_array($progressNotes['clinical_notes'])) {
            foreach ($progressNotes['clinical_notes'] as $note) {
                $this->templateData['field_name_value_array']['clinical_notes'][$i]['encounter_root'] = $note['encounter_root'] ?? '';
                $this->templateData['field_name_value_array']['clinical_notes'][$i]['encounter_extension'] = $note['encounter_extension'] ?? ''; // reference to the encounter
                $this->templateData['field_name_value_array']['clinical_notes'][$i]['plan_type'] = $note['plan_type'] ?? '';
                $this->templateData['field_name_value_array']['clinical_notes'][$i]['date'] = $note['effective_time'] ?? '';
                $this->templateData['field_name_value_array']['clinical_notes'][$i]['code'] = ($note['plan_code_system_name'] ?? 'LOINC') . ':' . $note['plan_code'] ?? '';
                $this->templateData['field_name_value_array']['clinical_notes'][$i]['code_text'] = $note['plan_display_name'] ?? $progressNotes['section_metadata']['displayName'] ?? '';
                $this->templateData['field_name_value_array']['clinical_notes'][$i]['code_system'] = $note['plan_code_system_name'] ?? $progressNotes['section_metadata']['codeSystemName'] ?? '';
                if (isset($note['author_details'])) {
                    $author = $note['author_details'];
                    $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_name'] = $author['name'] ?? '';
                    if (isset($author['wp_address'])) {
                        $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_address_street'] = $note['author_details']['wp_address']['street'] ?? '';
                        $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_address_city'] = $note['author_details']['wp_address']['city'] ?? '';
                        $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_address_state'] = $note['author_details']['wp_address']['state'] ?? '';
                        $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_address_postal_code'] = $note['author_details']['wp_address']['postalCode'] ?? '';
                        $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_address_country'] = $note['author_details']['wp_address']['country'] ?? '';
                        // Populate concatenated address
                        $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_address'] = implode(', ', array_filter([
                            $note['author_details']['wp_address']['street'] ?? '',
                            $note['author_details']['wp_address']['city'] ?? '',
                            $note['author_details']['wp_address']['state'] ?? '',
                            $note['author_details']['wp_address']['postalCode'] ?? '',
                            $note['author_details']['wp_address']['country'] ?? '',
                        ]));
                    }
                    $this->templateData['field_name_value_array']['clinical_notes'][$i]['author_phone'] = $author['wp_phone'] ?? '';
                    $addAuthor = "AUTHOR: {$author['name']} {$this->templateData['field_name_value_array']['clinical_notes'][$i]['author_address']}\nPHONE: {$author['wp_phone']}\n\n";
                    $this->templateData['field_name_value_array']['clinical_notes'][$i]['description'] = $addAuthor . $note['content'] ?? '';
                }
                // track the entry id
                $this->templateData['entry_identification_array']['clinical_notes'][$i] = $i;
                $i++;
            }
            $status = 'done';
        }
    }

    public function functionalCognitiveStatus($component)
    {
        if ($this->currentOid != '2.16.840.1.113883.10.20.22.2.56') {
            $component['section']['text'] = '';
        }
        $ccnt = 0;
        if ($component['section']['entry'][0] ?? '') {
            foreach ($component['section']['entry'] as $value) {
                if (!empty($component['section']['text'][$ccnt])) {
                    $this->fetchFunctionalCognitiveStatusData($value, $component['section']['text'][$ccnt]);
                }
                $ccnt++;
            }
        } else {
            $this->fetchFunctionalCognitiveStatusData($component['section']['entry'] ?? '', $component['section']['text']);
        }
    }

    public function fetchFunctionalCognitiveStatusData($entry, $section_text = null)
    {
        $cognitive = '0';

        if ($this->currentOid == '2.16.840.1.113883.10.20.22.2.56') {
            $cognitive = '1';
            return;
        }
        if (!empty($entry['observation']['value']['code'])) {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['functional_cognitive_status'])) {
                $i += count($this->templateData['field_name_value_array']['functional_cognitive_status']);
            }

            $code = $this->codeService->resolveCode(
                $entry['observation']['value']['code'] ?? null,
                $value['observation']['value']['codeSystemName'] ?? $value['observation']['code']['codeSystem'] ?? '',
                $value['observation']['value']['displayName'] ?? ''
            );
            $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['cognitive'] = $cognitive;
            $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['extension'] = $entry['observation']['id']['extension'];
            $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['root'] = $entry['observation']['id']['root'];
            $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['date'] = $entry['observation']['effectiveTime']['low']['value'];
            $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['code'] = $code['formatted_code'];
            $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['code_text'] = $section_text ?: $code['code_text'];
            $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['description'] = $section_text ?: $code['code_text'];
            $this->templateData['entry_identification_array']['functional_cognitive_status'][$i] = $i;
        } elseif (!empty($entry['organizer']['code']['code'])) {
            // a CCDA template
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['functional_cognitive_status'])) {
                $i += count($this->templateData['field_name_value_array']['functional_cognitive_status']);
            }

            foreach ($entry['organizer']['component'] as $fscomponent) {
                // patient self-status @todo why am I sending an independent status by default.
                if (($fscomponent["observation"]["templateId"]["root"] ?? null) == "2.16.840.1.113883.10.20.22.4.128") {
                    continue;
                }
                $code = $this->codeService->resolveCode(
                    $fscomponent['observation']['value']['code'] ?? null,
                    $fscomponent['observation']['value']['codeSystem'] ?? '',
                    $fscomponent['observation']['value']['displayName'] ?? ''
                );

                $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['cognitive'] = $cognitive;
                $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['extension'] = $fscomponent['observation']['id']['extension'];
                $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['root'] = $fscomponent['observation']['id']['root'];
                $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['date'] = $fscomponent['observation']['effectiveTime']['value'];
                $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['code'] = $fscomponent['observation']['value']['code'] ?? $code['formatted_code'] ?? null;
                $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['code_text'] = $fscomponent['observation']['value']['displayName'] ?? $code['code_text'] ?? null;
                $this->templateData['field_name_value_array']['functional_cognitive_status'][$i]['description'] = $fscomponent['observation']['value']['displayName'] ?? $code['code_text'] ?? null;
                ;
                $this->templateData['entry_identification_array']['functional_cognitive_status'][$i] = $i;
            }
        }
    }

    public function referral($component)
    {
        if ($component['section']['entry'][0] ?? '') {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchReferralData($value);
            }
        } else {
            $this->fetchReferralData($component['section']);
        }
    }

    public function fetchReferralData($referral_data)
    {
        if (!empty($referral_data['text']['paragraph']) && is_array($referral_data['text']['paragraph'])) {
            $i = 1;
            foreach ($referral_data['text']['paragraph'] as $value) {
                if ($value) {
                    $this->templateData['field_name_value_array']['referral'][$i]['body'] = preg_replace('/\s+/', ' ', (string) $value);
                    $this->templateData['entry_identification_array']['referral'][$i] = $i;
                    $i++;
                }
            }
        } else {
            $i = 1;
            if (!empty($this->templateData['field_name_value_array']['referral'])) {
                $i += count($this->templateData['field_name_value_array']['referral']);
            }
            $this->templateData['field_name_value_array']['referral'][$i]['root'] = $referral_data['templateId']['root'] ?? '';
            $this->templateData['field_name_value_array']['referral'][$i]['body'] = (!empty($referral_data['text']['paragraph'])) ? preg_replace('/\s+/', ' ', (string) $referral_data['text']['paragraph']) : '';

            $this->templateData['entry_identification_array']['referral'][$i] = $i;
        }

        return;
    }

    public function dischargeMedications($component)
    {
        $component['section']['text'] = '';
        if ($component['section']['entry'][0]) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchDischargeMedicationsData($value);
            }
        } else {
            $this->fetchDischargeMedicationsData($component['section']['entry']);
        }
    }

    public function fetchDischargeMedicationsData($discharge_medications_data)
    {
        $i = 1;
        if (!empty($this->templateData['field_name_value_array']['discharge_medication'])) {
            $i += count($this->templateData['field_name_value_array']['discharge_medication']);
        }
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['extension'] = $discharge_medications_data['act']['id']['extension'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['root'] = $discharge_medications_data['act']['id']['root'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['begdate'] = $discharge_medications_data['act']['effectiveTime']['low']['value'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['enddate'] = $discharge_medications_data['act']['effectiveTime']['high']['value'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['route'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['routeCode']['code'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['route_display'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['routeCode']['displayName'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['dose'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['doseQuantity']['value'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['dose_unit'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['doseQuantity']['unit'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['rate'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['rateQuantity']['value'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['rate_unit'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['rateQuantity']['unit'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['drug_code'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['code'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['drug_text'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['consumable']['manufacturedProduct']['manufacturedMaterial']['code']['displayName'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['note'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['text']['reference']['value'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['indication'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][0]['observation']['value']['displayName'] ?: $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship']['observation']['value']['displayName'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['prn'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['precondition']['criterion']['value']['displayName'];

        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_title'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['assignedPerson']['name']['prefix'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_fname'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['assignedPerson']['name']['given'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_lname'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['assignedPerson']['name']['family'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_root'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['author']['assignedAuthor']['id']['root'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_address'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['streetAddressLine'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_city'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['city'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_state'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['state'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_postalCode'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['postalCode'];
        $this->templateData['field_name_value_array']['discharge_medication'][$i]['provider_country'] = $discharge_medications_data['act']['entryRelationship']['substanceAdministration']['entryRelationship'][1]['supply']['performer']['assignedEntity']['addr']['country'];
        $this->templateData['entry_identification_array']['discharge_medication'][$i] = $i;
        unset($discharge_medications_data);
        return;
    }

    public function dischargeSummary($component)
    {
        if ($component['section']['entry'][0]) {
            foreach ($component['section']['entry'] as $value) {
                $this->fetchDischargeSummaryData($value);
            }
        } else {
            $this->fetchDischargeSummaryData($component['section']);
        }

        unset($component);
        return;
    }

    public function fetchDischargeSummaryData($discharge_summary_data)
    {
        $i = 1;
        if (!empty($this->templateData['field_name_value_array']['discharge_summary'])) {
            $i += count($this->templateData['field_name_value_array']['discharge_summary']);
        }
        $this->templateData['field_name_value_array']['discharge_summary'][$i]['root'] = $discharge_summary_data['templateId']['root'];
        $text = preg_replace('/\s+/', ' ', (string) $discharge_summary_data['text']['content']);
        for ($j = 0, $jMax = count($discharge_summary_data['text']['list']['item']); $j < $jMax; $j++) {
            if (is_array($discharge_summary_data['text']['list']['item'][$j])) {
                for ($k = 0, $kMax = count($discharge_summary_data['text']['list']['item'][$j]['list']['item']); $k < $kMax; $k++) {
                    $text .= '#$%' . preg_replace('/\s+/', ' ', (string) $discharge_summary_data['text']['list']['item'][$j]['list']['item'][$k]);
                }
            } else {
                $text .= '#$%' . preg_replace('/\s+/', ' ', (string) $discharge_summary_data['text']['list']['item'][$j]);
            }
        }

        $this->templateData['field_name_value_array']['discharge_summary'][$i]['text'] = $text;

        $this->templateData['entry_identification_array']['discharge_summary'][$i] = $i;
    }
}
