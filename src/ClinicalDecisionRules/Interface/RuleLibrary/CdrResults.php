<?php

/**
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @copyright Copyright (c) 2011 Ensoftek, Inc
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

namespace OpenEMR\ClinicalDecisionRules\Interface\RuleLibrary;

use OpenEMR\ClinicalDecisionRules\Interface\RuleTemplateExtension;

class CdrResults
{
    public $rule;

    public function __construct(public $id = "", public $active_flag = "", public $passive_flag = "", public $reminder_flag = "", public $access_control = "")
    {
        $this->rule = RuleTemplateExtension::getLabel($this->id, 'clinical_rules');
    }

    public function active_alert_flag()
    {
        return $this->active_flag;
    }

    public function passive_alert_flag()
    {
        return $this->passive_flag;
    }

    public function get_rule()
    {
        return $this->rule;
    }

    public function get_id()
    {
        return $this->id;
    }

    public function patient_reminder_flag()
    {
        return $this->reminder_flag;
    }

    public function access_control()
    {
        return $this->access_control;
    }

    public function update_table()
    {

        // Set the settings that only apply to the main rule (pid = 0)
        $query = "UPDATE clinical_rules SET active_alert_flag = ?" .
            ", passive_alert_flag = ?" .
            ", patient_reminder_flag = ?" .
            " WHERE id = ? AND pid = 0";

        sqlStatement($query, [$this->active_flag, $this->passive_flag, $this->reminder_flag, $this->id]);

        // Set the settings that apply to all rules including the patient custom rules (pid is > 0)
        $query = "UPDATE clinical_rules SET access_control = ?" .
            " WHERE id = ?";

        sqlStatement($query, [$this->access_control, $this->id]);
    }
}
