<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

/************************************************************************
                        prescription.php - Copyright duhlman

/usr/share/apps/umbrello/headings/heading.php

This file was generated on %date% at %time%
The original location of this file is /home/duhlman/uml-generated-code/prescription.php
 **************************************************************************/

/**
 * class Provider
 */

use OpenEMR\Common\Database\QueryUtils;
use OpenEMR\Common\ORDataObject\ORDataObject;

class Provider extends ORDataObject
{
        public $lname;
        public $fname;
        public $federal_drug_id;
        public $insurance_numbers;
        public $specialty;
        public $npi;
        public $state_license_number;

        /**
         * Constructor sets all Prescription attributes to their default value
         */
    public function __construct(public $id = "")
    {
        $this->federal_drug_id = "";
        $this->_table = "users";
        $this-> npi = "";
        $this->insurance_numbers = [];
        $this->state_license_number = "";
        if ($this->id != "") {
            $this->populate();
        }
    }

    public function populate()
    {
        $res = sqlQuery("SELECT fname,lname,federaldrugid, specialty, npi, state_license_number FROM users where id ='" . add_escape_custom($this->id) . "'");

        if (is_array($res)) {
            $this->lname = $res['lname'];
            $this->fname = $res['fname'];
            $this->federal_drug_id = $res['federaldrugid'];
            $this->specialty = $res['specialty'];
            $this->npi = $res['npi'];
            $this->state_license_number = $res['state_license_number'];
        }

        $ins = new InsuranceNumbers();
        $this->insurance_numbers = $ins->insurance_numbers_factory($this->id);
    }

    /**
     * @return non-falsy-string[]
     */
    public function utility_provider_array(): array
    {
        $provider_array = [];
        $records = QueryUtils::fetchRecords("Select id,fname,lname  from users where authorized = 1");
        foreach ($records as $row) {
                    $provider_array[$row['id']] = $row['fname'] . " " . $row['lname'];
        }

        return $provider_array;
    }

    /**
     * @return Provider[]
     */
    public function providers_factory($sort = "ORDER BY lname,fname"): array
    {
        $psa = [];
        $sql = "SELECT id FROM "  . $this->_table . " where authorized = 1 " . $sort;
        $records = QueryUtils::fetchRecords($sql);

        foreach ($records as $row) {
                    $psa[] = new Provider($row['id']);
        }

        return $psa;
    }

    public function get_id()
    {
        return $this->id;
    }

    public function get_name_display(): string
    {
        return $this->fname . " " . $this->lname;
    }

    public function get_specialty()
    {
        return $this->specialty;
    }

    public function get_provider_number_default()
    {
        if (!empty($this->insurance_numbers)) {
            return $this->insurance_numbers[0]->get_provider_number();
        }
    }

    public function get_rendering_provider_number_default()
    {
        if (!empty($this->insurance_numbers)) {
            return $this->insurance_numbers[0]->get_rendering_provider_number();
        }
    }

    public function get_insurance_numbers()
    {
        return $this->insurance_numbers;
    }

    public function get_insurance_numbers_default()
    {
        return ($this->insurance_numbers[0] ?? null);
    }

    public function get_group_number_default()
    {
        if (!empty($this->insurance_numbers)) {
            return $this->insurance_numbers[0]->get_group_number();
        }
    }

    public function get_npi()
    {
        return $this->npi;
    }

    public function get_state_license_number()
    {
        return $this->state_license_number;
    }
} // end of Provider
