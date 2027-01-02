<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    duhlman
 * @copyright Copyright (c) duhlman
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Rx;

use OpenEMR\Billing\Provider;
use OpenEMR\Common\ORDataObject\ORDataObject;

class PrescriptionPatient extends ORDataObject
{
    public $pubpid;
    public $lname;
    public $mname;
    public $fname;
    public $date_of_birth;
    public $dob;
    public $provider;

    /**
     * Constructor sets all Prescription attributes to their default value
     */
    public function __construct(public $id = "")
    {
        $this->_table = "patient_data";
        $this->pubpid = "";
        $this->lname = "";
        $this->mname = "";
        $this->fname = "";
        $this->dob   = "";
        $this->provider = new Provider();
        $this->populate();
    }
    public function populate()
    {
        if (!empty($this->id)) {
            $res = sqlQuery("SELECT providerID , fname , lname , mname, " .
                "DATE_FORMAT(DOB,'%m/%d/%Y') as date_of_birth, " .
                "pubpid " .
                "FROM " . escape_table_name($this->_table) . " " .
                "WHERE pid = ?", [$this->id]);
            if (is_array($res)) {
                $this->pubpid = $res['pubpid'];
                $this->lname = $res['lname'];
                $this->mname = $res['mname'];
                $this->fname = $res['fname'];
                $this->provider = new Provider($res['providerID']);
                $this->date_of_birth = $res['date_of_birth'];
            }
        }
    }
    public function get_id()
    {
        return $this->id;
    }
    public function get_pubpid()
    {
        return $this->pubpid;
    }
    public function get_lname()
    {
        return $this->lname;
    }
    public function get_name_display(): string
    {
        return $this->fname . " " . $this->lname;
    }
    public function get_provider_id()
    {
        return $this->provider->id;
    }
    public function get_provider()
    {
        return $this->provider;
    }
    public function get_dob()
    {
        return $this->date_of_birth;
    }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(PrescriptionPatient::class, 'PrescriptionPatient');
