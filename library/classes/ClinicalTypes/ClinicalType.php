<?php

/**
 * Base class for the clinical data types that rules check patients against.
 *
 * This program is free software; you can redistribute it and/or
 * modify it under the terms of the GNU General Public License
 * as published by the Free Software Foundation; either version 2
 * of the License, or (at your option) any later version.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    Ken Chapple <ken@mi-squared.com>
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

require_once(__DIR__ . "/../../clinical_rules.php");
require_once(__DIR__ . "/../rulesets/library/RsPatient.php");
require_once('codes.php');

abstract class ClinicalType
{
    const ALLERGY = 'Allergy';
    const CARE_GOAL = 'CareGoal';
    const DIAGNOSIS = 'Diagnosis';
    const ENCOUNTER = 'Encounter';
    const MEDICATION = 'Medication';
    const COMMUNICATION = 'Communication';
    const CHARACTERISTIC = 'Characteristic';
    const PHYSICAL_EXAM = 'PhysicalExam';
    const LAB_RESULT = 'LabResult';
    private $_title;
    private $_notes;

    public function __construct(private $_optionId)
    {
        $result = $this->getListOptionById($this->_optionId);
        $this->_title = $result['title'] ?? '';
        $this->_notes = $result['notes'] ?? '';
    }

    /*
     * Check if this clinical type applies to this patient.
     *
     * @param (RsPatient) $patient
     * @param (date) $beginMeasurement
     * @param (date) $endMeasurement
     *
     * @return true if type applies, false ow
     */
    abstract public function doPatientCheck(RsPatient $patient, $beginDate = null, $endDate = null, $options = null): bool;
    abstract public function getListId();

    public function getOptionId()
    {
        return $this->_optionId;
    }

    public function getNotes()
    {
        return $this->_notes;
    }

    public function getListOptions()
    {
        return [];
    }

    private function getListOptionById($id)
    {
        $query = "SELECT * " .
                 "FROM `list_options` " .
                 "WHERE list_id = ? " .
                 "AND option_id = ? AND activity = 1";
        $results = sqlStatement($query, [ $this->getListId(), $id ]);
        $arr = sqlFetchArray($results);
        return $arr;
    }
}
