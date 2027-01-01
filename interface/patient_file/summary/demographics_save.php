<?php

/**
 * demographics_save.php
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Stephen Nielson <snielson@discoverandchange.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2018 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2024 Care Management Solutions, Inc. <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2026 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once("../../globals.php");
$srcdir = \OpenEMR\Core\OEGlobalsBag::getInstance()->getSrcDir();
require_once($srcdir . "/options.inc.php");

use OpenEMR\BC\ServiceContainer;
use OpenEMR\Common\Acl\AccessDeniedHelper;
use OpenEMR\Common\Acl\AclMain;
use OpenEMR\Common\Csrf\CsrfUtils;
use OpenEMR\Common\Session\SessionWrapperFactory;
use OpenEMR\Core\OEGlobalsBag;
use OpenEMR\Events\Patient\PatientUpdatedEventAux;
use OpenEMR\Patient\UnsavedContactData;
use OpenEMR\Services\ContactAddressService;
use OpenEMR\Services\ContactRelationService;
use OpenEMR\Services\ContactService;
use OpenEMR\Services\ContactTelecomService;
use OpenEMR\Services\EmployerService;

// Initialize logger
$logger = ServiceContainer::getLogger();

$session = SessionWrapperFactory::getInstance()->getActiveSession();
CsrfUtils::checkCsrfInput(INPUT_POST, dieOnFail: true);

global $pid;

// Check authorization
if ($pid) {
    if (!AclMain::aclCheckCore('patients', 'demo', '', 'write')) {
        AccessDeniedHelper::deny('Updating demographics is not authorized');
    }
} else {
    if (!AclMain::aclCheckCore('patients', 'demo', '', ['write','addonly'])) {
        AccessDeniedHelper::deny('Adding demographics is not authorized');
    }
}

$patientFormUnreadable = false;
try {
    \OpenEMR\Common\Http\RawPostParser::fromGlobals()->applyToGlobals();
} catch (\OpenEMR\Common\Http\RawPostParserException $rawPostFailure) {
    \OpenEMR\BC\ServiceContainer::getLogger()->error('Patient form could not be read', [
        'exception' => $rawPostFailure,
    ]);
    $patientFormUnreadable = true;
}
if ($patientFormUnreadable) {
    (new \OpenEMR\Common\Http\RequestTerminator())->error(
        \Symfony\Component\HttpFoundation\Response::HTTP_BAD_REQUEST,
        xlt('Save did not complete. Please contact your administrator.'),
    );
}


foreach ($_POST as $key => $val) {
    if ($val == "MM/DD/YYYY") {
        $_POST[$key] = "";
    }
}

// Update patient_data and employer_data
$newdata = [];
$newdata['patient_data']['id'] = $_POST['db_id'];

// Arrays to hold special field types for processing after main data save
$addressFieldsToSave = [];
$telecomFieldsToSave = [];
$relationFieldsToSave = [];

// Parts of the contact data the user must be told about because they were not saved
$unsavedContactData = [];

$fres = sqlStatement("SELECT * FROM layout_options " .
  "WHERE form_id = 'DEM' AND uor > 0 AND field_id != '' " .
  "ORDER BY group_id, seq");

while ($frow = sqlFetchArray($fres)) {
    $data_type = $frow['data_type'];

    // Skip data type 52 (provider list)
    if ((int)$data_type === 52) {
        continue;
    }

    $field_id = $frow['field_id'];
    $colname = $field_id;
    $table = 'patient_data';
    if (str_starts_with((string) $field_id, 'em_')) {
        $colname = substr((string) $field_id, 3);
        $table = 'employer_data';
    }

    // Handle address list fields (data_type 54)
    if ($data_type == 54) {
        try {
            // Try get_layout_form_value first
            $addressFieldsToSave[$field_id] = get_layout_form_value($frow);

            $logger->debug("Address field collected via get_layout_form_value", [
                'field_id' => $field_id,
                'data_type' => $data_type,
                'is_array' => is_array($addressFieldsToSave[$field_id]),
                'raw_data_keys' => is_array($addressFieldsToSave[$field_id]) ? array_keys($addressFieldsToSave[$field_id]) : 'not_array'
            ]);

            // Check if POST data exists and is different
            $post_field_name = "form_" . $field_id;
            if (isset($_POST[$post_field_name])) {
                $logger->debug("Raw POST data for address field EXISTS", [
                    'field_id' => $field_id,
                    'post_field_name' => $post_field_name,
                    'post_keys' => array_keys($_POST[$post_field_name])
                ]);

                // If get_layout_form_value returned empty or wrong format, use POST directly
                if (empty($addressFieldsToSave[$field_id]) || !is_array($addressFieldsToSave[$field_id]) || !isset($addressFieldsToSave[$field_id]['data_action'])) {
                    $logger->warning("get_layout_form_value returned invalid data, using POST directly");
                    $addressFieldsToSave[$field_id] = $_POST[$post_field_name];
                }
            } else {
                $logger->warning("POST data not found for field", [
                    'field_id' => $field_id,
                    'expected_post_key' => $post_field_name,
                    'available_post_keys' => array_keys($_POST)
                ]);
            }
        } catch (\Throwable $e) {
            $unsavedContactData[] = UnsavedContactData::Addresses;
            $logger->error("Error collecting address field", [
                'field_id' => $field_id,
                'error' => $e->getMessage()
            ]);
        }
    } elseif ($data_type == 55) {
        // Handle telecom list fields (data_type 55)
        try {
            $telecomFieldsToSave[$field_id] = get_layout_form_value($frow);

            $logger->debug("Telecom field collected via get_layout_form_value", [
                'field_id' => $field_id,
                'data_type' => $data_type,
                'is_array' => is_array($telecomFieldsToSave[$field_id]),
                'raw_data_keys' => is_array($telecomFieldsToSave[$field_id]) ? array_keys($telecomFieldsToSave[$field_id]) : 'not_array'
            ]);

            $post_field_name = "form_" . $field_id;
            if (isset($_POST[$post_field_name])) {
                if (empty($telecomFieldsToSave[$field_id]) || !is_array($telecomFieldsToSave[$field_id]) || !isset($telecomFieldsToSave[$field_id]['data_action'])) {
                    $logger->warning("get_layout_form_value returned invalid data for telecom, using POST directly");
                    $telecomFieldsToSave[$field_id] = $_POST[$post_field_name];
                }
            }
        } catch (\Throwable $e) {
            $unsavedContactData[] = UnsavedContactData::Telecoms;
            $logger->error("Error collecting telecom field", [
                'field_id' => $field_id,
                'error' => $e->getMessage()
            ]);
        }
    } elseif ($data_type == 56) {
        // Handle relation list fields (data_type 56)
        try {
            $relationFieldsToSave[$field_id] = get_layout_form_value($frow);

            $logger->debug("Relation field collected via get_layout_form_value", [
                'field_id' => $field_id,
                'data_type' => $data_type,
                'is_array' => is_array($relationFieldsToSave[$field_id]),
                'raw_data_keys' => is_array($relationFieldsToSave[$field_id]) ? array_keys($relationFieldsToSave[$field_id]) : 'not_array'
            ]);

            $post_field_name = "form_" . $field_id;
            if (isset($_POST[$post_field_name])) {
                // grab address and telecom data
                if (empty($relationFieldsToSave[$field_id]) || !is_array($relationFieldsToSave[$field_id]) || !isset($relationFieldsToSave[$field_id]['data_action'])) {
                    $logger->warning("get_layout_form_value returned invalid data for relation, using POST directly");
                    $relationFieldsToSave[$field_id] = $_POST[$post_field_name];
                }
            }
        } catch (\Throwable $e) {
            $unsavedContactData[] = UnsavedContactData::RelatedPersons;
            $logger->error("Error collecting relation field", [
                'field_id' => $field_id,
                'error' => $e->getMessage()
            ]);
        }
    } elseif (isset($_POST["form_$field_id"]) || $data_type == 21) {
        $newdata[$table][$colname] = get_layout_form_value($frow);
    }
}

// Save patient and employer data
try {
    updatePatientData($pid, $newdata['patient_data']);
    if (!OEGlobalsBag::getInstance()->getBoolean('omit_employers')) {
        (new EmployerService())->updateEmployerData($pid, $newdata['employer_data'], false, $newdata['patient_data']);
    }
} catch (\Throwable $e) {
    $logger->error("Error updating patient/employer data", [
        'pid' => $pid,
        'error' => $e->getMessage()
    ]);
    die("Error updating patient data: " . $e->getMessage());
}

// Handle address fields through ContactAddressService
if (!empty($addressFieldsToSave)) {
    try {
        $contactService = new ContactService();
        $contactAddressService = new ContactAddressService();

        $logger->info("Starting address save process", [
            'pid' => $pid,
            'field_count' => count($addressFieldsToSave)
        ]);

        foreach ($addressFieldsToSave as $fieldId => $addressFieldData) {
            try {
                $logger->debug("Processing address field", [
                    'field_id' => $fieldId,
                    'data_type' => gettype($addressFieldData),
                    'is_array' => is_array($addressFieldData),
                    'data_sample' => is_array($addressFieldData) ? array_keys($addressFieldData) : 'not_array'
                ]);

                if (is_array($addressFieldData) && !empty($addressFieldData)) {
                    // Log the structure
                    if (isset($addressFieldData['data_action'])) {
                        $logger->info("Address data structure detected", [
                            'field_id' => $fieldId,
                            'action_count' => count($addressFieldData['data_action']),
                            'actions' => $addressFieldData['data_action'],
                            'has_line_1' => isset($addressFieldData['line_1']),
                            'sample_keys' => array_keys($addressFieldData)
                        ]);
                    } else {
                        $logger->warning("No data action found in address data", [
                            'field_id' => $fieldId,
                            'keys_found' => array_keys($addressFieldData)
                        ]);
                    }

                    // Get or create contact for this patient
                    $contact = $contactService->getOrCreateForEntity('patient_data', $pid);

                    if ($contact) {
                        // Use the generic method that works with any entity
                        $savedRecords = $contactAddressService->saveAddressesForContact(
                            $contact->get_id(),
                            $addressFieldData
                        );

                        $logger->info("Addresses saved successfully", [
                            'pid' => $pid,
                            'contact_id' => $contact->get_id(),
                            'field_id' => $fieldId,
                            'saved_count' => count($savedRecords)
                        ]);
                    } else {
                        $logger->error("Failed to get/create contact for patient", [
                            'pid' => $pid,
                            'field_id' => $fieldId
                        ]);
                    }
                } else {
                    $logger->warning("Address field data invalid", [
                        'field_id' => $fieldId,
                        'is_array' => is_array($addressFieldData),
                        'is_empty' => empty($addressFieldData)
                    ]);
                }
            } catch (\Throwable $e) {
                $unsavedContactData[] = UnsavedContactData::Addresses;
                $logger->error("Exception processing address field", [
                    'field_id' => $fieldId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
                error_log("Exception in address processing: " . $e->getMessage());
            }
        }
    } catch (\Throwable $e) {
        $unsavedContactData[] = UnsavedContactData::Addresses;
        $logger->error("Fatal error in address processing", [
            'pid' => $pid,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
    }
}

// Handle telecom fields through ContactTelecomService
if (!empty($telecomFieldsToSave)) {
    try {
        $contactService = new ContactService();
        $telecomService = new ContactTelecomService();

        $logger->info("Starting telecom save process", [
            'pid' => $pid,
            'field_count' => count($telecomFieldsToSave)
        ]);

        foreach ($telecomFieldsToSave as $fieldId => $telecomFieldData) {
            try {
                $logger->debug("Processing telecom field", [
                    'field_id' => $fieldId,
                    'data_type' => gettype($telecomFieldData),
                    'is_array' => is_array($telecomFieldData),
                    'data_sample' => is_array($telecomFieldData) ? array_keys($telecomFieldData) : 'not_array'
                ]);

                if (is_array($telecomFieldData) && !empty($telecomFieldData)) {
                    // Log the structure
                    $firstKey = array_key_first($telecomFieldData);
                    if (is_numeric($firstKey)) {
                        $logger->info("Telecom data structure detected (array format)", [
                            'field_id' => $fieldId,
                            'record_count' => count($telecomFieldData),
                            'sample_keys' => array_keys($telecomFieldData),
                            'first_record_keys' => isset($telecomFieldData[$firstKey]) ? array_keys($telecomFieldData[$firstKey]) : []
                        ]);
                    } else {
                        $logger->warning("Unexpected telecom data structure", [
                            'field_id' => $fieldId,
                            'keys_found' => array_keys($telecomFieldData)
                        ]);
                    }

                    $contact = $contactService->getOrCreateForEntity('patient_data', $pid);

                    if ($contact) {
                        $savedRecords = $telecomService->saveTelecomsForContact(
                            $contact->get_id(),
                            $telecomFieldData
                        );

                        $logger->info("Telecoms saved successfully", [
                            'pid' => $pid,
                            'contact_id' => $contact->get_id(),
                            'field_id' => $fieldId,
                            'saved_count' => count($savedRecords)
                        ]);
                    } else {
                        $logger->error("Failed to get/create contact for patient", [
                            'pid' => $pid,
                            'field_id' => $fieldId
                        ]);
                    }
                } else {
                    $logger->warning("Telecom field data invalid", [
                        'field_id' => $fieldId,
                        'is_array' => is_array($telecomFieldData),
                        'is_empty' => empty($telecomFieldData)
                    ]);
                }
            } catch (\Throwable $e) {
                $unsavedContactData[] = UnsavedContactData::Telecoms;
                $logger->error("Exception processing telecom field", [
                    'field_id' => $fieldId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
                error_log("Exception in telecom processing: " . $e->getMessage());
            }
        }
    } catch (\Throwable $e) {
        $unsavedContactData[] = UnsavedContactData::Telecoms;
        $logger->error("Fatal error in telecom processing", [
            'pid' => $pid,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
        error_log("Fatal error in telecom processing: " . $e->getMessage());
    }
}

// Handle relation fields through ContactRelationService
if (!empty($relationFieldsToSave)) {
    try {
        $relationService = new ContactRelationService();

        $logger->info("Starting relation save process", [
            'pid' => $pid,
            'field_count' => count($relationFieldsToSave)
        ]);

        foreach ($relationFieldsToSave as $fieldId => $relationFieldData) {
            try {
                $logger->debug("Processing relation field", [
                    'field_id' => $fieldId,
                    'data_type' => gettype($relationFieldData),
                    'is_array' => is_array($relationFieldData),
                    'data_sample' => is_array($relationFieldData) ? array_keys($relationFieldData) : 'not_array'
                ]);

                if (is_array($relationFieldData) && !empty($relationFieldData)) {
                    // Log the structure
                    if (isset($relationFieldData['data_action'])) {
                        $logger->info("Relation data structure detected", [
                            'field_id' => $fieldId,
                            'action_count' => count($relationFieldData['data_action']),
                            'actions' => $relationFieldData['data_action'],
                            'has_contact_id' => isset($relationFieldData['contact_id']),
                            'sample_keys' => array_keys($relationFieldData)
                        ]);
                    } else {
                        $logger->warning("No data_action found in relation data", [
                            'field_id' => $fieldId,
                            'keys_found' => array_keys($relationFieldData)
                        ]);
                    }

                    $savedRecords = $relationService->saveRelatedPersons(
                        'patient_data',
                        $pid,
                        $relationFieldData
                    );

                    $logger->info("Relations saved successfully", [
                        'pid' => $pid,
                        'field_id' => $fieldId,
                        'saved_count' => count($savedRecords)
                    ]);
                } else {
                    $logger->warning("Relation field data invalid", [
                        'field_id' => $fieldId,
                        'is_array' => is_array($relationFieldData),
                        'is_empty' => empty($relationFieldData)
                    ]);
                }
            } catch (\Throwable $e) {
                $unsavedContactData[] = UnsavedContactData::RelatedPersons;
                $logger->error("Exception processing relation field", [
                    'field_id' => $fieldId,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
                error_log("Exception in relation processing: " . $e->getMessage());
            }
        }
    } catch (\Throwable $e) {
        $unsavedContactData[] = UnsavedContactData::RelatedPersons;
        $logger->error("Fatal error in relation processing", [
            'pid' => $pid,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString()
        ]);
        error_log("Fatal error in relation processing: " . $e->getMessage());
    }
}

$unsavedContactNotice = UnsavedContactData::notice(...$unsavedContactData);

/**
 * Trigger events for listeners
 */
try {
    OEGlobalsBag::getInstance()->getKernel()->getEventDispatcher()->dispatch(
        new PatientUpdatedEventAux($pid, $_POST, $unsavedContactNotice),
        PatientUpdatedEventAux::EVENT_HANDLE
    );
} catch (\Throwable $e) {
    $logger->error("Error dispatching event", [
        'error' => $e->getMessage()
    ]);
}

// The chart shows this when it loads.
OEGlobalsBag::getInstance()->set('unsaved_contact_notice', $unsavedContactNotice);

include_once("demographics.php");
