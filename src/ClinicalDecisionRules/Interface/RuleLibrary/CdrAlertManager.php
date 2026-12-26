<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ensoftek, Inc
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\CdrResults;
use OpenEMR\Core\OEGlobalsBag;

require_once(OEGlobalsBag::getInstance()->getKernel()->getProjectDir() . "/library/clinical_rules.php");

/**
 * class OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\CdrAlertManager
 */
class CdrAlertManager
{
    /**
     * Constructor
     */
    public function CdrActivationManager($id = "", $prefix = "")
    {
    }


    /**
     * @return CdrResults[]
     */
    public function populate(): array
    {
        $cdra = [];

        $rules = resolve_rules_sql('', 0, true);

        foreach ($rules as $rowRule) {
            $rule_id = $rowRule['id'];
            $cdra[] = new CdrResults($rule_id, $rowRule['active_alert_flag'], $rowRule['passive_alert_flag'], $rowRule['patient_reminder_flag'], $rowRule['access_control']);
        }

        return $cdra;
    }

    public function update($rule_ids, $active_alert_flags, $passive_alert_flags, $patient_reminder_flags, $access_controls)
    {

        for ($index = 0; $index < count($rule_ids); $index++) {
            $rule_id = $rule_ids[$index];
            $active_alert_flag = $active_alert_flags[$index];
            $passive_alert_flag = $passive_alert_flags[$index];
            $patient_reminder_flag = $patient_reminder_flags[$index];
            $access_control = $access_controls[$index];
            $cdra = new CdrResults($rule_id, $active_alert_flag, $passive_alert_flag, $patient_reminder_flag, $access_control);
            $cdra->update_table();
        }
    }
} // end of OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary\CdrAlertManager
