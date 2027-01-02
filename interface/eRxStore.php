<?php

/**
 * interface/eRxStore.php Functions for interacting with Ensora eRx database.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Sam Likins <sam.likins@wsi-services.com>
 * @author    Ken Chapple <ken@mi-squared.com>
 * @author    Michael A. Smith <michael@opencoreemr.com>
 * @copyright Copyright (c) 2013-2015 Sam Likins <sam.likins@wsi-services.com>
 * @copyright Copyright (c) 2026-2027 OpenCoreEMR Inc <https://opencoreemr.com/>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Rx\Ensora\ErxIssueStore;
use OpenEMR\Rx\Ensora\ErxStoreInterface;
use OpenEMR\Rx\Ensora\SentAllergy;
use OpenEMR\Rx\Ensora\SentMedication;
use OpenEMR\Services\PatientIssuesService;

class ERxStore implements ErxStoreInterface
{
    public function __construct(private readonly ErxIssueStore $issues = new ErxIssueStore())
    {
    }

    /**
     * Strip away any non numerical characters
     *
     * @param  ?string $value Value to sanitize
     * @return ?string        Value sanitized of all non numerical characters, or null if the regular expression fails
     */
    public static function sanitizeNumber($value): ?string
    {
        if ($value !== null) {
            return preg_replace('/[^-0-9.]/', '', $value);
        }
        return '';
    }

    /**
     * Return the primary business entity
     *
     * @return array Primary business entity
     */
    public function getFacilityPrimary(): array
    {
        $return = QueryUtils::querySingleRow('SELECT `name`, `federal_ein`, `street`, `city`, `state`, `postal_code`, `country_code`, `phone`, `fax`
			FROM `facility`
			WHERE `primary_business_entity` = \'1\';');

        return is_array($return) ? $return : [];
    }

    /**
     * Return the Federal EIN established with the primary business entity
     *
     * @return string Federal EIN for the primary business entity
     */
    public function selectFederalEin()
    {
        $return = $this->getFacilityPrimary();

        return $return['federal_ein'];
    }

    /**
     * Return user information using user Id
     *
     * @param int $id Id of user to return
     * @return array       Specified user information: index [id, username, lname, fname, mname, title, license, federaldrugid, upin, state_license_number, npi, newcrop_user_role]
     */
    public function getUserById($id): array
    {
        $return = QueryUtils::querySingleRow(
            'SELECT id, username, lname, fname, mname, title, federaldrugid, upin, state_license_number, npi, newcrop_user_role
			FROM users
			WHERE id = ?;',
            [$id]
        );

        return is_array($return) ? $return : [];
    }

    /**
     * Return user facility business entity
     *
     * @param int $id Id of user to return
     * @return array       User facility business entity
     */
    public function getUserFacility($id): array
    {
        $return = QueryUtils::querySingleRow(
            'SELECT facility.id, facility.name, facility.street, facility.city, facility.state, facility.postal_code, facility.country_code, facility.phone, facility.fax
			FROM users
				LEFT JOIN facility ON facility.id = users.facility_id
			WHERE users.id = ?;',
            [$id]
        );

        return is_array($return) ? $return : [];
    }

    /**
     * @return list<array<mixed>>
     */
    public function getListOptions(string $listId): array
    {
        return QueryUtils::fetchRecords(
            'SELECT option_id, title FROM list_options WHERE list_id = ? AND activity = 1',
            [$listId]
        );
    }

    /**
     * Return patient information using patient Id
     *
     * @param int $patientId Id of patient
     * @return array              Specified patient information: index [pid, fname, mname, lname, street, city, state, postal_code, country_code, phone_home, phone_cell, date_of_birth, sex]
     */
    public function getPatientByPatientId($patientId): array
    {
        $return = QueryUtils::querySingleRow(
            'SELECT pid, fname, mname, lname, street, city, state, postal_code, country_code, phone_home, phone_cell, DATE_FORMAT(DOB,\'%Y%m%d\') AS date_of_birth, sex
			FROM patient_data
			WHERE pid = ?;',
            [$patientId]
        );

        return is_array($return) ? $return : [];
    }

    public function getPatientVitalsByPatientId($patientId): array
    {
        $result = sqlQuery(
            "SELECT FORM_VITALS.date, FORM_VITALS.id
            FROM form_vitals AS FORM_VITALS LEFT JOIN forms AS FORMS ON FORM_VITALS.id = FORMS.form_id
            WHERE FORM_VITALS.pid=? AND FORMS.deleted != '1'
            ORDER BY FORM_VITALS.date DESC",
            [$patientId]
        );

        $data = formFetch("form_vitals", $result['id']);

        $weight = number_format($data['weight'] * 0.45359237, 2);
        $height = number_format(round($data['height'] * 2.54, 1), 2);

        return [
            'height' => $height,
            'height_units' => 'cm',
            'weight' => $weight,
            'weight_units' => 'kg'
        ];
    }

    /**
     * @return list<array<mixed>>
     */
    public function getPatientHealthplansByPatientId(int $patientId): array
    {
        return QueryUtils::fetchRecords(
            'SELECT `ins`.`name`
			FROM (
				SELECT
					`id`.`type`,
					`ic`.`name`
				FROM `insurance_data` AS `id`
					LEFT JOIN `insurance_companies` AS `ic` ON `ic`.`id` = `id`.`provider`
				WHERE `id`.`pid` = ?
					AND `id`.`subscriber_relationship` = \'self\'
					AND `id`.`provider` > 0
				ORDER BY `id`.`date` DESC
			) AS `ins`
			GROUP BY `ins`.`type`;',
            [$patientId]
        );
    }

    /**
     * @return list<array<mixed>>
     */
    public function getPatientAllergiesByPatientId(int $patientId): array
    {
        return $this->issues->getPatientAllergiesByPatientId($patientId);
    }

    /**
     * @return list<array<mixed>>
     */
    public function getPatientDiagnosisByPatientId(int $patientId): array
    {
        // Newest onset first: PatientDiagnosisList keeps the first row per code.
        return QueryUtils::fetchRecords(
            <<<'SQL'
            SELECT
                diagnosis,
                begdate,
                enddate,
                title,
                date
            FROM lists
            WHERE
                `type` = 'medical_problem'
                AND pid = ?
            ORDER BY begdate DESC, id DESC
            SQL,
            [$patientId]
        );
    }

    /**
     * Return TTL timestamp for provided patient Id and process
     *
     * @param  string         $process   SOAP process to check
     * @param int $patientId Patient Id to check
     * @return string|boolean            TTL timestamp of last SOAP call for provided patient Id and process
     */
    public function getLastSOAP($process, $patientId)
    {
        $return = sqlQuery(
            'SELECT updated
			FROM erx_ttl_touch
			WHERE patient_id = ?
				AND process = ?;',
            [
                $patientId,
                $process
            ]
        );
        if ($return === false) {
            return false;
        }

        return $return['updated'];
    }

    /**
     * Set TTL timestamp for provided patient Id and process
     *
     * @param  string  $process   SOAP process to update
     * @param int $patientId Patient Id to update
     */
    public function setLastSOAP($process, $patientId)
    {
        sqlQuery(
            'REPLACE INTO erx_ttl_touch
			SET patient_id = ?,
				process = ?,
				updated = NOW();',
            [
                $patientId,
                $process
            ]
        );
    }

    /**
     * Update external sourced prescripts active status for provided patient Id
     *
     * @param int $patientId Patient Id to update
     * @param int $active Active status to set for provided patient
     */
    public function updatePrescriptionsActiveByPatientId($patientId, $active = 0)
    {
        sqlQuery(
            'UPDATE prescriptions
			SET active = ?
			WHERE patient_id = ?
				AND erx_source=\'1\'',
            [
                ($active == 1 ? 1 : 0),
                $patientId
            ]
        );
    }

    public function updatePrescriptionsUploadActiveByPatientIdPrescriptionId($upload, $active, $patientId, $prescriptionId): void
    {
        sqlQuery(
            'UPDATE prescriptions
			SET erx_uploaded = ?,
				active = ?
			WHERE patient_id = ?
				AND id = ?;',
            [
                $upload,
                $active,
                $patientId,
                $prescriptionId
            ]
        );
    }

    /**
     * Return the prescription when it belongs to the patient
     *
     * @return array<mixed> no columns when it is not the patient's
     */
    public function getPrescriptionById(int $prescriptionId, int $patientId): array
    {
        $return = QueryUtils::querySingleRow(
            <<<'SQL'
            SELECT
                p.note,
                p.dosage,
                p.substitute,
                p.per_refill,
                p.form,
                p.route,
                p.size,
                p.`interval`,
                p.drug,
                p.quantity,
                p.id AS prescid,
                l1.title AS title1,
                l2.title AS title2,
                l3.title AS title3,
                l4.title AS title4,
                DATE_FORMAT(p.date_added, '%Y%m%d') AS date_added,
                CONCAT_WS(' ', u.fname, u.mname, u.lname) AS docname
            FROM prescriptions AS p
            LEFT JOIN users AS u ON p.provider_id = u.id
            LEFT JOIN list_options AS l1
                ON
                    l1.list_id = 'drug_form'
                    AND l1.option_id = p.form
            LEFT JOIN list_options AS l2
                ON
                    l2.list_id = 'drug_route'
                    AND l2.option_id = p.route
            LEFT JOIN list_options AS l3
                ON
                    l3.list_id = 'drug_interval'
                    AND l3.option_id = p.`interval`
            LEFT JOIN list_options AS l4
                ON
                    l4.list_id = 'drug_units'
                    AND l4.option_id = p.unit
            WHERE
                p.drug <> ''
                AND p.id = ?
                AND p.patient_id = ?
            SQL,
            [$prescriptionId, $patientId]
        );

        return is_array($return) ? $return : [];
    }


    /**
     * @return list<array<mixed>>
     */
    public function selectMedicationsNotUploadedByPatientId(int $patientId, int $uploadActive, int $limit): array
    {
        return QueryUtils::fetchRecords(
            'SELECT id, begdate, title
			FROM lists
			WHERE type = \'medication\'
				AND pid = ?
				AND title <> \'\'
				AND erx_uploaded = \'0\'
				AND (? = 0
					OR (enddate IS NULL
						OR enddate = \'0000-00-00\'
						)
					)
			ORDER BY enddate
			LIMIT 0, ?;',
            [
                $patientId,
                $uploadActive,
                $limit
            ]
        );
    }

    /**
     * @return list<array<mixed>>
     */
    public function selectPrescriptionIdsNotUploadedByPatientId(int $patientId, int $uploadActive, int $limit): array
    {
        return QueryUtils::fetchRecords(
            'SELECT id
			FROM prescriptions
			WHERE patient_id = ?
				AND erx_source = \'0\'
				AND erx_uploaded = \'0\'
				AND (? = 0
					OR active = 1
				) LIMIT 0, ?;',
            [
                $patientId,
                $uploadActive,
                $limit,
            ]
        );
    }

    /**
     * Return option Id for title text of specified list
     *
     * @param  string $listId Id of list to reference
     * @param  string $title  Title text to find
     * @return string         Option Id of selected list item
     */
    public function selectOptionIdByTitle($listId, $title)
    {
        $return = sqlQuery(
            'SELECT option_id
			FROM list_options
			WHERE list_id = ? AND activity = 1
				AND title = ?;',
            [
                $listId,
                $title
            ]
        );

        if (is_array($return)) {
            $return = $return['option_id'];
        }

        return $return;
    }

    /**
     * Return highest option Id for provided list Id
     *
     * @param  string $listId  Id of list to reference
     * @return int Highest option Id for provided list Id
     */
    public function selectOptionIdsByListId($listId)
    {
        $return = sqlQuery(
            'SELECT option_id
			FROM list_options
			WHERE list_id = ? AND activity = 1
			ORDER BY ABS(option_id) DESC
			LIMIT 1;',
            [$listId]
        );

        if (is_array($return)) {
            $return = $return['option_id'];
        }

        return $return;
    }

    /**
     * Return user Id by user name
     *
     * @param  string  $name Name of user to reference
     * @return int Id of provided user name
     */
    public function selectUserIdByUserName($name)
    {
        $return = sqlQuery(
            'SELECT id
			FROM users
			WHERE username = ?;',
            [$name]
        );

        return $return['id'];
    }

    /**
     * Insert new option to specified list
     *
     * @param  string $listId   Id of list to add option to
     * @param  string $optionId Option Id to add to referenced list
     * @param  string $title    Title of option to add to new option
     */
    public function insertListOptions($listId, $optionId, $title)
    {
        sqlQuery(
            'INSERT INTO list_options
				(list_id, option_id, title, seq)
			VALUES
				(?, ?, ?, ?);',
            [
                $listId,
                $optionId,
                $title,
                $optionId
            ]
        );
    }

    /**
     * Return Id of prescription selected by GUID and patient Id
     *
     * @param  string   $prescriptionGuid GUID of prescription
     * @param int $patientId Id of patient
     * @return resource                   Prescription Id of specified GUID for selected patient, this resource comes from a call to mysql_query()
     */
    public function selectPrescriptionIdByGuidPatientId($prescriptionGuid, $patientId)
    {
        return sqlStatement(
            'SELECT id
			FROM prescriptions
			WHERE prescriptionguid = ?
				AND prescriptionguid IS NOT NULL
				AND patient_id = ?;',
            [
                $prescriptionGuid,
                $patientId
            ]
        );
    }

    /**
     * Insert new prescription as external sourced
     *
     * @param  array   $prescriptionData Information for creating prescription: [PrescriptionDate, DrugName, DrugID, DrugInfo, DosageNumberDescription, Strength, Refills, PrescriptionNotes, SiteID, rxcui, PrescriptionGuid, ExternalPatientID]
     * @param int $encounter Id of encounter for prescription
     * @param int $providerId Id of provider for prescription
     * @param  string  $authUserId       Id of user creating prescription
     * @param int $formOptionId Option Id for prescription form
     * @param int $routeOptionId Option Id for prescription route
     * @param int $unitsOptionId Option Id for prescription units
     * @param int $intervalOptionId Option Id for prescription interval
     * @return int Id of newly created prescription
     */
    public function insertPrescriptions($prescriptionData, $encounter, $providerId, $authUserId, $formOptionId, $routeOptionId, $unitsOptionId, $intervalOptionId)
    {
        return sqlInsert(
            'INSERT INTO `prescriptions`
				(
					`datetime`,
					`erx_source`,
					`encounter`,
					`date_added`,
					`user`,
					`provider_id`,
					`form`,
					`unit`,
					`route`,
					`interval`,
					`drug`,
					`drug_id`,
					`drug_info_erx`,
					`dosage`,
					`size`,
					`refills`,
					`note`,
					`site`,
					`rxnorm_drugcode`,
					`prescriptionguid`,
					`patient_id`
				)
			VALUES
				(
					NOW(), \'1\', ?, ?, ?,
					?, ?, ?, ?, ?, ?, ?, ?,
					?, ?, ?, ?, ?, ?, ?, ?
				);',
            [
                $encounter,
                substr((string) $prescriptionData['PrescriptionDate'], 0, 10),
                $authUserId,
                $providerId,
                $formOptionId,
                $unitsOptionId,
                $routeOptionId,
                $intervalOptionId,
                $prescriptionData['DrugName'],
                $prescriptionData['DrugID'],
                $prescriptionData['DrugInfo'],
                $prescriptionData['DosageNumberDescription'],
                self::sanitizeNumber($prescriptionData['Strength']),
                $prescriptionData['Refills'],
                $prescriptionData['PrescriptionNotes'],
                $prescriptionData['SiteID'],
                $prescriptionData['rxcui'],
                $prescriptionData['PrescriptionGuid'],
                $prescriptionData['ExternalPatientID']
            ]
        );
    }

    /**
     * Update prescription information as external sourced
     *
     * @param  array   $prescriptionData Information for creating prescription: [DrugName, DrugID, DrugInfo, DosageNumberDescription, Strength, Refills, PrescriptionNotes, SiteID, rxcui, PrescriptionGuid, ExternalPatientID]
     * @param int $providerId Id of provider for prescription
     * @param  string  $authUserId       Id of user creating prescription
     * @param int $formOptionId Option Id for prescription form
     * @param int $routeOptionId Option Id for prescription route
     * @param int $unitsOptionId Option Id for prescription units
     * @param int $intervalOptionId Option Id for prescription interval
     */
    public function updatePrescriptions($prescriptionData, $providerId, $authUserId, $formOptionId, $routeOptionId, $unitsOptionId, $intervalOptionId)
    {
        sqlQuery(
            'UPDATE prescriptions SET
				`datetime` = NOW(),
				`erx_source` = \'1\',
				`active` = \'1\',
				`user` = ?,
				`provider_id` = ?,
				`form` = ?,
				`unit` = ?,
				`route` = ?,
				`interval` = ?,
				`drug` = ?,
				`drug_id` = ?,
				`drug_info_erx` = ?,
				`dosage` = ?,
				`size` = ?,
				`refills` = ?,
				`note` = ?,
				`site` = ?,
				`rxnorm_drugcode` = ?
			WHERE prescriptionguid = ?
				AND patient_id = ?;',
            [
                $authUserId,
                $providerId,
                $formOptionId,
                $unitsOptionId,
                $routeOptionId,
                $intervalOptionId,
                $prescriptionData['DrugName'],
                $prescriptionData['DrugID'],
                $prescriptionData['DrugInfo'],
                $prescriptionData['DosageNumberDescription'],
                self::sanitizeNumber($prescriptionData['Strength']),
                $prescriptionData['Refills'],
                $prescriptionData['PrescriptionNotes'],
                $prescriptionData['SiteID'],
                $prescriptionData['rxcui'],
                $prescriptionData['PrescriptionGuid'],
                $prescriptionData['ExternalPatientID']
            ]
        );
    }

    /**
     * Return eRx source of specified active allergy for selected patient
     *
     * @param int $patientId Id of patient to select
     * @param  string  $name      Name of active allergy to return
     * @return int eRx source flag of specified allergy for selected patient: [0 = OpenEMR, 1 = External]
     */
    public function selectAllergyErxSourceByPatientIdName($patientId, $name)
    {
        $return = sqlQuery(
            'SELECT erx_source
			FROM lists
			WHERE pid = ?
				AND type = \'allergy\'
				AND title = ?
				AND (
					enddate IS NULL
					OR enddate = \'0000-00-00\'
				);',
            [
                $patientId,
                $name
            ]
        );

        if (is_array($return)) {
            $return = $return['erx_source'];
        }

        return $return;
    }

    /**
     * Insert new allergy as external sourced
     *
     * @param  string  $name       Allergy name to insert
     * @param int $allergyId External allergy Id
     * @param int $patientId Patient Id
     * @param int $authUserId User Id
     * @param int $outcome Allergy option Id
     */
    public function insertAllergy($name, $allergyId, $patientId, $authUserId, $outcome)
    {
        sqlQuery(
            'INSERT INTO lists
				(
					date, type, erx_source, begdate,
					title, external_allergyid, pid, user, outcome
				)
			VALUES
				(
					NOW(), \'allergy\', \'1\', NOW(),
					?, ?, ?, ?, ?
				);',
            [
                $name,
                $allergyId,
                $patientId,
                $authUserId,
                $outcome
            ]
        );

        PatientIssuesService::setListTouch($patientId, 'allergy');
    }

    /**
     * Update allergy outcome and external Id as external sourced using patient Id and allergy name
     *
     * @param int $outcome Allergy outcome Id to set
     * @param int $externalId External allergy Id to set
     * @param int $patientId Patient Id to select
     * @param  string  $name       Allergy name to select
     */
    public function updateAllergyOutcomeExternalIdByPatientIdName($outcome, $externalId, $patientId, $name)
    {
        sqlQuery(
            'UPDATE lists
			SET outcome = ?,
				erx_source = \'1\',
				external_allergyid = ?
			WHERE pid = ?
				AND title = ?;',
            [
                $outcome,
                $externalId,
                $patientId,
                $name
            ]
        );
    }

    /**
     * Update external sourced allergy outcome using patient Id, external Id, and allergy name
     *
     * @param int $outcome Allergy outcome Id to set
     * @param int $patientId Patient Id to select
     * @param int $externalId External allergy Id to select
     * @param  string  $name       Allergy name to select
     */
    public function updateAllergyOutcomeByPatientIdExternalIdName($outcome, $patientId, $externalId, $name)
    {
        sqlQuery(
            'UPDATE lists
			SET outcome = ?
			WHERE pid = ?
				AND erx_source = \'1\'
				AND external_allergyid = ?
				AND title = ?;',
            [
                $outcome,
                $patientId,
                $externalId,
                $name
            ]
        );
    }

    public function markAllergyUploaded(int $patientId, SentAllergy $allergy): void
    {
        $this->issues->markAllergyUploaded($patientId, $allergy);
    }

    /**
     * Return all external sourced active allergies for patient using patient Id
     *
     * @param int $patientId Patient Id to select
     * @return resource            Patients active allergies, this resource comes from a call to mysql_query()
     */
    public function selectActiveAllergiesByPatientId($patientId)
    {
        return sqlStatement(
            'SELECT id, title
			FROM lists
			WHERE pid = ?
				AND type = \'allergy\'
				AND erx_source = \'1\'
				AND (
					enddate IS NULL
						OR enddate = \'0000-00-00\'
				);',
            [$patientId]
        );
    }

    /**
     * Update allergy end date for specified patient Id and list Id
     *
     * @param int $patientId Id of patient to lookup
     * @param int $listId Id of allergy to update
     */
    public function updateAllergyEndDateByPatientIdListId($patientId, $listId)
    {
        sqlQuery(
            'UPDATE lists
			SET enddate = now()
			WHERE pid = ?
				AND id = ?
				AND type = \'allergy\';',
            [
                $patientId,
                $listId
            ]
        );
    }

    public function markMedicationUploaded(SentMedication $medication): void
    {
        $this->issues->markMedicationUploaded($medication);
    }

    /**
     * Update eRx uploaded status using list Id
     *
     * @param int $listId Id of list item
     * @param int $erx [optional - defaults to 0] Upload status to set: [0 = Pending NewCrop upload, 1 = Uploaded TO NewCrop]
     */
    public function updateErxUploadedByListId($listId, $erx = 0): void
    {
        sqlQuery(
            'UPDATE lists
			SET erx_uploaded = ?
			WHERE id = ?;',
            [
                $erx,
                $listId
            ]
        );
    }

    /**
     * Return patient import status using patient Id
     *
     * @param int $patientId Id of patient
     * @return int Import status for specified patient: [1 = Prescription Press, 2 = Prescription Import, 3 = Allergy Press, 4 = Allergy Import]
     */
    public function getPatientImportStatusByPatientId($patientId)
    {
        return QueryUtils::fetchSingleValue(
            'SELECT soap_import_status FROM patient_data WHERE pid = ?',
            'soap_import_status',
            [$patientId]
        );
    }

    /**
     * Update patient import status using patient Id
     *
     * @param int $patientId Id of patient to update
     * @param int $status Import status to update specified patient: [1 = Prescription Press, 2 = Prescription Import, 3 = Allergy Press, 4 = Allergy Import]
     */
    public function updatePatientImportStatusByPatientId($patientId, $status): void
    {
        sqlQuery(
            'UPDATE patient_data
			SET soap_import_status = ?
			WHERE pid = ?;',
            [
                $status,
                $patientId
            ]
        );
    }
}
