<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @author    tekknogenius
 * @author    Brady Miller <brady.g.miller@gmail.com>
 * @author    Stephen Waite <stephen.waite@cmsvt.com>
 * @copyright Copyright (c) 2005 tekknogenius
 * @copyright Copyright (c) 2016-2021 Brady Miller <brady.g.miller@gmail.com>
 * @copyright Copyright (c) 2019-2022 Stephen Waite <stephen.waite@cmsvt.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\Billing;

use OpenEMR\Common\ORDataObject\ORDataObject;

class InsuranceNumbers extends ORDataObject
{
        public $provider_id;
        public $insurance_company_name;
        public $insurance_company_id;
        public $provider_number;
        public $rendering_provider_number;
        public $group_number;
        public $provider_number_type;
        public $provider_number_type_array =
        [
            ""   => "Unspecified",
            "0B" => "State License Number",
            "1A" => "Blue Cross Provider Number",
            "1B" => "Blue Shield Provider Number",
            "1C" => "Medicare Provider Number",
            "1D" => "Medicaid Provider Number",
            "1G" => "Provider UPIN Number",
            "1H" => "Champus Identification Number",
            "1J" => "Facility ID Number",
            "B3" => "Preferred Provider Organization Number",
            "BQ" => "Health Maintenance Organization Code Number",
            "E1" => "Employer's Identification Number",
            "FH" => "Clinic Number",
            "G2" => "Provider Commercial Number",
            "G5" => "Provider Site Number",
            "LU" => "Location Number",
            "SY" => "Social Security Number",
            "U3" => "Unique Supplier Identification Number (USIN)",
            "X5" => "State Industrial Accident Provider Number",
            "ZZ" => "Mutually Defined/Taxonomy"
        ];
        public $rendering_provider_number_type;
        public $rendering_provider_number_type_array =
        [
            ""   => "Unspecified",
            "0B" => "State License Number",
            "1A" => "Blue Cross Provider Number",
            "1B" => "Blue Shield Provider Number",
            "1C" => "Medicare Provider Number",
            "1D" => "Medicaid Provider Number",
            "1G" => "Provider UPIN Number",
            "1H" => "Champus Identification Number",
            "G2" => "Provider Commercial Number",
            "LU" => "Location Number",
            "N5" => "Provider Plan Network Identification Number",
            "TJ" => "Federal Taxpayer's Identification Number",
            "X4" => "Clinical Laboratory Improvement Amendment Number",
            "X5" => "State Industrial Accident Provider Number",
            "ZZ" => "Mutually Defined/Taxonomy"
        ];

        /**
         * Constructor sets all Insurance attributes to their default value
         */

        public function __construct(public $id = "")
        {
            $this->_table = "insurance_numbers";
            if ($this->id != "") {
                $this->populate();
            }
        }

        public function populate()
        {
            parent::populate();
            $ic = new InsuranceCompany($this->insurance_company_id);
            $this->insurance_company_name = $ic->get_name();
            $ic = null;
        }

        /**
         * @return InsuranceNumbers[]
         */
        public function insurance_numbers_factory($provider_id): array
        {
            $ins = [];
            $sql = "SELECT id FROM "  . escape_table_name($this->_table) .
                " WHERE provider_id = ? ORDER BY insurance_company_id";
            $results = sqlStatementNoLog($sql, [$provider_id]);

            while ($row = sqlFetchArray($results)) {
                    $ins[] = new InsuranceNumbers($row['id']);
            }

            return $ins;
        }

        public function get_id()
        {
            return $this->id;
        }

        public function set_id($id)
        {
            if (is_numeric($id)) {
                $this->id = $id;
            }
        }

        public function get_provider_id()
        {
            return $this->provider_id;
        }

        public function set_provider_id($num)
        {
            $this->provider_id = $num;
        }

        public function get_insurance_company_id()
        {
            return $this->insurance_company_id;
        }

        public function set_insurance_company_id($num)
        {
            $this->insurance_company_id = $num;
        }

        public function get_insurance_company_name()
        {
            if (empty($this->insurance_company_name)) {
                return "Default";
            }

            return $this->insurance_company_name;
        }

        public function get_provider_number()
        {
            return $this->provider_number;
        }

        public function set_provider_number($num)
        {
            $this->provider_number = $num;
        }

        public function get_rendering_provider_number()
        {
            return $this->rendering_provider_number;
        }

        public function set_rendering_provider_number($num)
        {
            $this->rendering_provider_number = $num;
        }

        public function get_group_number()
        {
            return $this->group_number;
        }

        public function set_group_number($num)
        {
            $this->group_number = $num;
        }

        public function get_provider_number_type()
        {
            return $this->provider_number_type;
        }

        public function set_provider_number_type($string)
        {
            $this->provider_number_type = $string;
        }

        public function get_rendering_provider_number_type()
        {
            return $this->rendering_provider_number_type;
        }

        public function set_rendering_provider_number_type($string)
        {
            $this->rendering_provider_number_type = $string;
        }
}

// Keep the old name working for a release; see OpenEMR\BC\LegacyClassNames.
class_alias(InsuranceNumbers::class, 'InsuranceNumbers');
