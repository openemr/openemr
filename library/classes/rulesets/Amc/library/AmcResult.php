<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ken Chapple <ken@mi-squared.com>
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

use OpenEMR\Core\OEGlobalsBag;

class AmcResult implements RsResultIF
{
    public $itemized_test_id;

    /**
     * @param mixed $rule
     * @param mixed $totalPatients
     * @param mixed $patientsInPopulation
     * @param mixed $patientsExcluded
     * @param mixed $patientsIncluded
     * @param mixed $percentage Calculated percentage
     */
    public function __construct(public $rule, public $totalPatients, public $patientsInPopulation, public $patientsExcluded, public $patientsIncluded, public $percentage)
    {
        // If itemization is turned on, then record the itemized_test_id
        if (OEGlobalsBag::getInstance()->get('report_itemizing_temp_flag_and_id')) {
            $this->itemized_test_id = ['itemized_test_id' => OEGlobalsBag::getInstance()->get('report_itemized_test_id_iterator')];
        }
    }

    public function format(): array
    {
        $rowFormat = [
            'is_main' => true, // TO DO: figure out way to do this when multiple groups.
//            'population_label' => $this->populationLabel,
//            'numerator_label' => $this->numeratorLabel,
            'total_patients' => $this->totalPatients,
            'excluded' => $this->patientsExcluded,
            'pass_filter' => $this->patientsInPopulation,
            'pass_target' => $this->patientsIncluded,
            'percentage' => $this->percentage ];
            $rowFormat = array_merge($rowFormat, $this->rule);

        // If itemization is turned on, then record the itemized_test_id
        if (OEGlobalsBag::getInstance()->get('report_itemizing_temp_flag_and_id')) {
            $rowFormat = array_merge($rowFormat, $this->itemized_test_id);
        }

        return $rowFormat;
    }
}
